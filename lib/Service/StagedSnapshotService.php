<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Interchange\NativeMappingKey;
use OCA\LibreFinance\Import\Source\SourceSystem;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;
use stdClass;

/**
 * Internal capture store, not a posting API. Each run belongs to an explicit workspace
 * and actor. A source consumer delivers one consistent capture, followed by exact
 * declared counts and a chain receipt. Interrupted source transactions must start a
 * new run: a live cursor cannot reconstruct an expired MySQL MVCC snapshot.
 * The verification cursor, in contrast, is durable and resumes over immutable rows.
 *
 * This slice supports record-only captures; artifacts are refused, not dropped.
 * No endpoint, background worker or financial apply is granted by this service.
 */
final class StagedSnapshotService {
    private const MODULE = 'librefinance_import';
    private const PAGE = 100;
    private const VERIFIED_STATES = ['sealed', 'retained'];
    private const PAGE_BYTES = 1048576;
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;

    public function __construct(
        private IDBConnection $db,
        private FinanceApi $finance,
        private IUserSession $session,
        private AccessService $access,
        private BundleValidator $validator = new BundleValidator(),
    ) {}

    /** @param list<string> $resources All collections this capture will supply. */
    public function start(int $spaceId, string $system, string $instance, string $company, string $cutoff, array $resources, array $unavailable = []): array {
        $actor = $this->actor($spaceId, 'imports.apply');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $cutoff, new DateTimeZone('UTC'));
        if (!SourceSystem::valid($system) || !$this->identity($instance, 128) || !$this->identity($company, 64)
            || $date === false || $date->format('Y-m-d\TH:i:s\Z') !== $cutoff
            || !array_is_list($resources) || $resources === [] || count($resources) > 100) {
            throw new DomainException('invalid_capture_scope');
        }
        foreach ($resources as $resource) {
            if (!is_string($resource) || preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $resource) !== 1) {
                throw new DomainException('invalid_capture_scope');
            }
        }
        if (count(array_unique($resources)) !== count($resources)) {
            throw new DomainException('invalid_capture_scope');
        }
        if (!array_is_list($unavailable) || count($unavailable) > 100) {
            throw new DomainException('invalid_capture_scope');
        }
        foreach ($unavailable as $resource) {
            if (!is_string($resource) || preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $resource) !== 1
                || in_array($resource, $resources, true)) {
                throw new DomainException('invalid_capture_scope');
            }
        }
        if (count(array_unique($unavailable)) !== count($unavailable)) throw new DomainException('invalid_capture_scope');
        sort($resources, SORT_STRING);
        sort($unavailable, SORT_STRING);
        $id = bin2hex(random_bytes(16));
        $chain = hash('sha256', self::encode(['librefinance.capture', $system, $instance, $company, $cutoff, $resources, $unavailable]));
        $this->insert('lfm_stage_runs', [
            'id' => $id, 'space_id' => $spaceId, 'actor_uid' => $actor,
            'source_system' => $system, 'instance_id' => $instance, 'source_company_id' => $company,
            'cutoff' => $cutoff, 'resources_json' => self::encode($resources),
            'unavailable_json' => self::encode($unavailable), 'state' => 'capturing',
            'next_page' => 0, 'row_count' => 0, 'verified_through' => 0, 'chain_sha' => $chain,
            'created_at' => time(), 'key_version' => NativeMappingKey::VERSION,
        ]);
        return $this->status($spaceId, $id);
    }

    /** Exact page replay is harmless. A changed page, gap or duplicate identity is a conflict. */
    public function append(int $spaceId, string $id, int $sequence, array $descriptor, string $bytes): array {
        $actor = $this->actor($spaceId, 'imports.apply');
        $run = $this->load($spaceId, $actor, $id);
        if ($sequence < 0 || ($descriptor['workspaceId'] ?? null) !== $run['source_company_id']
            || !in_array($descriptor['resource'] ?? null, $this->resources($run), true)) {
            throw new DomainException('invalid_capture_scope');
        }
        $records = $this->validator->verifyChunk($bytes, $descriptor, $run['cutoff']);
        foreach ($records as $record) {
            if ($record->artifacts !== []) {
                throw new DomainException('capture_artifacts_unsupported');
            }
        }
        // Hash a fixed key order, not the caller's PHP array insertion order.
        $digest = hash('sha256', self::encode([$descriptor['id'], $descriptor['workspaceId'],
            $descriptor['resource'], $descriptor['count'], $descriptor['bytes'], $descriptor['sha256']]));
        $next = (int)$run['next_page'];
        if ($run['state'] === 'discarding') throw new DomainException('capture_state_conflict');
        if ($sequence < $next) {
            $q = $this->db->getQueryBuilder();
            $q->select('descriptor_sha')->from('lfm_stage_pages')
                ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
                ->andWhere($q->expr()->eq('sequence', $q->createNamedParameter($sequence, IQueryBuilder::PARAM_INT)));
            $page = $this->one($q);
            if ($page === null || !hash_equals($page['descriptor_sha'], $digest)) {
                throw new DomainException('capture_page_conflict');
            }
            return $this->summary($run) + ['replayed' => true];
        }
        if ($run['state'] !== 'capturing' || $sequence !== $next) {
            throw new DomainException('capture_page_conflict');
        }
        $chain = hash('sha256', self::encode([$run['chain_sha'], $sequence, $digest]));
        $ordinal = (int)$run['row_count'];
        if ($next === PHP_INT_MAX || $ordinal > PHP_INT_MAX - count($records)) {
            throw new DomainException('capture_integer_overflow');
        }
        $this->db->beginTransaction();
        try {
            // The update is the concurrent writer fence; rows and receipt commit together.
            $this->advance($run, ['next_page' => $next + 1, 'row_count' => $ordinal + count($records), 'chain_sha' => $chain]);
            $this->insert('lfm_stage_pages', ['run_id' => $id, 'sequence' => $sequence,
                'chunk_key' => hash('sha256', $descriptor['id']), 'descriptor_sha' => $digest]);
            foreach ($records as $record) {
                $body = self::encode($record);
                $this->insert('lfm_stage_rows', ['run_id' => $id, 'ordinal' => ++$ordinal,
                    'resource' => $descriptor['resource'], 'source_id' => $record->id,
                    'record_key' => $this->key($descriptor['resource'], $record->id),
                    'body_sha' => hash('sha256', $body), 'body_bytes' => strlen($body), 'body' => $body]
                    + NativeMappingKey::project($descriptor['resource'], $record, (int)$run['key_version']));
                foreach ($record->references as $index => $ref) {
                    $this->insert('lfm_stage_refs', ['run_id' => $id, 'from_ordinal' => $ordinal,
                        'ref_index' => $index, 'target_key' => $this->key($ref->resource, $ref->id),
                        'source_resource' => $descriptor['resource'], 'role' => $ref->role,
                        'relation_type' => $ref->type]);
                }
            }
            $this->db->commit();
        } catch (DbException $e) {
            $this->db->rollBack();
            if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('capture_duplicate_identity');
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->status($spaceId, $id) + ['replayed' => false];
    }

    /**
     * The capture producer supplies its final counts (including empty resources),
     * exact last sequence and chain. Nothing can append once verification starts.
     * This is declared-scope coverage only, not financial/source attestation.
     */
    public function finishCapture(int $spaceId, string $id, int $pages, string $chain, array $counts): array {
        $actor = $this->actor($spaceId, 'imports.apply');
        $run = $this->load($spaceId, $actor, $id);
        ksort($counts, SORT_STRING);
        if (array_keys($counts) !== $this->resources($run)
            || $pages !== (int)$run['next_page'] || !hash_equals($run['chain_sha'], $chain)) {
            throw new DomainException('capture_count_mismatch');
        }
        foreach ($counts as $count) {
            if (!is_int($count) || $count < 0) throw new DomainException('capture_count_mismatch');
        }
        if ($run['state'] !== 'capturing') {
            if (in_array($run['state'], ['verifying', ...self::VERIFIED_STATES], true)
                && $run['counts_json'] === self::encode($counts)) return $this->summary($run);
            throw new DomainException('capture_state_conflict');
        }
        $this->db->beginTransaction();
        try {
            $this->advance($run, ['state' => 'verifying', 'counts_json' => self::encode($counts)]);
            $q = $this->db->getQueryBuilder();
            $q->select('resource')->selectAlias($q->func()->count('*'), 'n')->from('lfm_stage_rows')
                ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))->groupBy('resource');
            $actual = array_fill_keys($this->resources($run), 0);
            foreach ($this->all($q) as $row) $actual[$row['resource']] = (int)$row['n'];
            ksort($actual, SORT_STRING);
            if ($actual !== $counts || array_sum($counts) !== (int)$run['row_count']) {
                throw new DomainException('capture_count_mismatch');
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->status($spaceId, $id);
    }

    /** Verify one page and all of its references by bounded indexed lookups. */
    public function verifyNext(int $spaceId, string $id): array {
        $actor = $this->actor($spaceId, 'imports.apply');
        $run = $this->load($spaceId, $actor, $id);
        if (in_array($run['state'], self::VERIFIED_STATES, true)) return $this->summary($run);
        if ($run['state'] !== 'verifying') throw new DomainException('capture_state_conflict');
        $cursor = (int)$run['verified_through'];
        $total = (int)$run['row_count'];
        $version = (int)$run['key_version'];
        // Once every row is verified, further calls only resume the tax sweep.
        $rows = $cursor < $total ? $this->rows($id, $cursor, self::PAGE)['rows'] : [];
        $refs = [];
        $checks = [];
        foreach ($rows as $row) {
            if ((int)$row['ordinal'] !== ++$cursor) throw new DomainException('capture_content_integrity');
            $record = $this->decodeRow($row);
            // v1/v2 projections of older captures stay verifiable (without a sweep column).
            if (in_array($version, [1, 2, NativeMappingKey::VERSION], true)) {
                foreach (NativeMappingKey::project($row['resource'], $record, $version) as $column => $value) {
                    if ($row[$column] !== $value) throw new DomainException('capture_content_integrity');
                }
            }
            foreach ($record->references as $ref) {
                $key = $this->key($ref->resource, $ref->id);
                $refs[$key] = [$ref->resource, $ref->id];
                $checks[] = [$key, $cursor, $ref->type];
            }
        }
        $found = [];
        foreach (array_chunk(array_keys($refs), self::PAGE) as $keys) {
            $q = $this->db->getQueryBuilder();
            $q->select('record_key', 'resource', 'source_id', 'ordinal')->from('lfm_stage_rows')
                ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
                ->andWhere($q->expr()->in('record_key', $q->createNamedParameter($keys, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($this->all($q) as $target) {
                if ($refs[$target['record_key']] !== [$target['resource'], $target['source_id']]) {
                    throw new DomainException('capture_content_integrity');
                }
                $found[$target['record_key']] = (int)$target['ordinal'];
            }
        }
        foreach ($checks as [$key, $ordinal, $type]) {
            if (!isset($found[$key])) throw new DomainException('interchange_missing_reference');
            if ($type === 'parent' && $found[$key] >= $ordinal) throw new DomainException('interchange_parent_order');
        }
        if ($cursor > $total || ($rows === [] && $cursor < $total)) {
            throw new DomainException('capture_content_integrity');
        }
        $values = ['verified_through' => $cursor];
        $marks = [];
        $complete = $cursor === $total;
        if ($complete && $version === NativeMappingKey::VERSION && in_array('tax_rules', $this->resources($run), true)) {
            // One bounded keyset step. The capture is not sealed until the sweep is exhausted.
            [$scan, $marks, $complete] = $this->sweepTaxPeriods($run, $id);
            $values += $scan + ['scan_steps' => (int)$run['scan_steps'] + 1];
        }
        $values['state'] = $complete ? 'sealed' : 'verifying';
        $this->db->beginTransaction();
        try {
            // The run CAS is the fence against concurrent verify/discard; markers commit with the cursor.
            $this->advance($run, $values);
            foreach (array_chunk(array_values($marks), self::PAGE) as $ordinals) {
                $q = $this->db->getQueryBuilder();
                $q->update('lfm_stage_rows')->set('native_conflict', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT))
                    ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
                    ->andWhere($q->expr()->eq('resource', $q->createNamedParameter('tax_rules')))
                    ->andWhere($q->expr()->in('ordinal', $q->createNamedParameter($ordinals, IQueryBuilder::PARAM_INT_ARRAY)))
                    ->executeStatement();
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->status($spaceId, $id);
    }

    /**
     * Resume the capture-wide tax revision overlap sweep by at most PAGE rows.
     * Rows are visited by an indexed keyset (native_key, native_order, ordinal)
     * after the persisted cursor, never by OFFSET. Valid periods sort by start,
     * malformed ones first via ORDER_MALFORMED. Per key group only the maximum
     * end and the ordinal that owns it are kept: a row starting at or before it
     * overlaps that representative, so both endpoints are marked. Every
     * overlapped row is marked this way (it overlaps either an earlier row, or
     * is the earlier row some later row overlaps through the representative).
     * In a group with a malformed period, any peer blocks every row.
     *
     * @return array{0:array,1:array<int,int>,2:bool} cursor columns, ordinals to mark, exhausted
     */
    private function sweepTaxPeriods(array $run, string $id): array {
        $key = (string)$run['scan_key'];
        $order = (string)$run['scan_order'];
        $ordinal = (int)$run['scan_ordinal'];
        $maxEnd = (string)$run['scan_max_end'];
        $rep = (int)$run['scan_rep'];
        $bad = (int)$run['scan_bad'];
        $q = $this->db->getQueryBuilder();
        $q->select('ordinal', 'native_key', 'native_order', 'native_through')->from('lfm_stage_rows')
            ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
            ->andWhere($q->expr()->eq('resource', $q->createNamedParameter('tax_rules')))
            ->andWhere($q->expr()->orX(
                $q->expr()->gt('native_key', $q->createNamedParameter($key)),
                $q->expr()->andX($q->expr()->eq('native_key', $q->createNamedParameter($key)),
                    $q->expr()->gt('native_order', $q->createNamedParameter($order))),
                $q->expr()->andX($q->expr()->eq('native_key', $q->createNamedParameter($key)),
                    $q->expr()->eq('native_order', $q->createNamedParameter($order)),
                    $q->expr()->gt('ordinal', $q->createNamedParameter($ordinal, IQueryBuilder::PARAM_INT)))))
            ->orderBy('native_key', 'ASC')->addOrderBy('native_order', 'ASC')->addOrderBy('ordinal', 'ASC')
            ->setMaxResults(self::PAGE + 1);
        $rows = $this->all($q);
        $exhausted = count($rows) <= self::PAGE;
        $marks = [];
        foreach (array_slice($rows, 0, self::PAGE) as $row) {
            $k = $row['native_key'];
            $o = $row['native_order'];
            $end = $row['native_through'];
            $n = (int)$row['ordinal'];
            if ($k === null || $o === null || $n < 1) throw new DomainException('capture_content_integrity');
            $malformed = $o === NativeMappingKey::ORDER_MALFORMED;
            if (!$malformed && ($end === null || $end < $o)) throw new DomainException('capture_content_integrity');
            if ($k !== $key) {
                [$rep, $bad, $maxEnd] = [$n, $malformed ? 1 : 0, $malformed ? '0' : $end];
            } else {
                if ($rep < 1 || ($malformed && $bad !== 1)) throw new DomainException('capture_content_integrity');
                if ($bad === 1) {
                    $marks[$n] = $n;
                    $marks[$rep] = $rep;
                } elseif ($o <= $maxEnd) {
                    $marks[$n] = $n;
                    $marks[$rep] = $rep;
                    if ($end > $maxEnd) [$rep, $maxEnd] = [$n, $end];
                } else {
                    [$rep, $maxEnd] = [$n, $end];
                }
            }
            [$key, $order, $ordinal] = [$k, $o, $n];
        }
        return [['scan_key' => $key, 'scan_order' => $order, 'scan_ordinal' => $ordinal,
            'scan_max_end' => $maxEnd, 'scan_rep' => $rep, 'scan_bad' => $bad], $marks, $exhausted];
    }

    /** Read only verified, immutable source records. No mapping or posting capability. */
    public function read(int $spaceId, string $id, string $resource, int $after = 0, int $limit = self::PAGE): array {
        $run = $this->load($spaceId, $this->actor($spaceId, 'imports.read'), $id);
        if (!in_array($run['state'], self::VERIFIED_STATES, true)) throw new DomainException('capture_state_conflict');
        $page = $this->readPage($run, $resource, $after, $limit);
        // A discard may have removed a whole page before the metadata query.
        // Never report that as an ordinary end of a sealed capture.
        $this->assertStillSealed($run);
        return $page;
    }

    /**
     * Promote the already verified capture, not a second copy of its records.
     * The same state CAS fences both retention and ordinary stage cleanup.
     * No ledger or native domain data is written by retention.
     */
    public function retain(int $spaceId, string $id, string $chain, bool $confirmed): array {
        $run = $this->load($spaceId, $this->actor($spaceId, 'imports.apply'), $id);
        if (!$confirmed) throw new DomainException('import_confirmation_required');
        if (!in_array($run['state'], self::VERIFIED_STATES, true)
            || (int)$run['verified_through'] !== (int)$run['row_count'] || $run['counts_json'] === null) {
            throw new DomainException('capture_state_conflict');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $chain) !== 1 || !hash_equals($run['chain_sha'], $chain)) {
            throw new DomainException('capture_retention_evidence_mismatch');
        }
        if ($run['state'] === 'retained') return $this->summary($run);
        $this->advance($run, ['state' => 'retained', 'retained_at' => time()]);
        return $this->status($spaceId, $id);
    }

    /** Discover retained historical captures without requiring the original actor or source app. */
    public function listRetained(int $spaceId, string $after = '', int $limit = 50): array {
        $this->access->requireFinancialCapability($spaceId, 'audit.read');
        if ($limit < 1 || $limit > self::PAGE || ($after !== '' && preg_match('/^[a-f0-9]{32}$/D', $after) !== 1)) {
            throw new DomainException('invalid_capture_scope');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfm_stage_runs')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('state', $q->createNamedParameter('retained')));
        if ($after !== '') $q->andWhere($q->expr()->gt('id', $q->createNamedParameter($after)));
        $q->orderBy('id', 'ASC')->setMaxResults($limit + 1);
        $rows = $this->all($q);
        $more = count($rows) > $limit;
        if ($more) array_pop($rows);
        $this->access->requireFinancialCapability($spaceId, 'audit.read');
        return ['captures' => array_map(fn(array $row): array => $this->summary($row), $rows),
            'nextAfter' => $more ? end($rows)['id'] : null, 'applyAuthorized' => false];
    }

    /** Audit all original record states with their verified bodies, IDs and hashes. */
    public function readRetained(int $spaceId, string $id, string $resource, int $after = 0, int $limit = self::PAGE): array {
        $run = $this->loadRetained($spaceId, $id);
        $page = $this->readPage($run, $resource, $after, $limit);
        $current = $this->loadRetained($spaceId, $id);
        if (!hash_equals($run['chain_sha'], $current['chain_sha'])) throw new DomainException('capture_content_integrity');
        return $page;
    }

    /**
     * One bounded, read-only currency/scale inventory page over a verified capture.
     *
     * Owner path: imports.read of the capturing actor on a sealed or retained run (same
     * authorization as read()). Retained path: audit.read on a retained run (same as
     * readRetained()). Neither widens the other. The page is exactly one readPage()
     * (at most PAGE records and PAGE_BYTES of bodies) of ONE declared resource; the
     * response is never an aggregate of the capture. Clients reconcile the sum of
     * `returned` over a cursor walk against the verified `resourceCount`. Optional
     * `$chain` pins the immutable capture chain across pages. Nothing is written and
     * nothing is converted, revalued or posted; cross-page scale conflicts of one
     * resource are left to the client (per-page counts expose every pair).
     */
    public function currencyInventory(int $spaceId, string $id, string $resource, int $after = 0,
        string $chain = '', bool $retained = false): array {
        if ($chain !== '' && preg_match('/^[a-f0-9]{64}$/D', $chain) !== 1) {
            throw new DomainException('invalid_capture_scope');
        }
        if ($retained) {
            $run = $this->loadRetained($spaceId, $id);
        } else {
            $run = $this->load($spaceId, $this->actor($spaceId, 'imports.read'), $id);
            if (!in_array($run['state'], self::VERIFIED_STATES, true)) throw new DomainException('capture_state_conflict');
        }
        if ($chain !== '' && !hash_equals($run['chain_sha'], $chain)) {
            throw new DomainException('capture_retention_evidence_mismatch');
        }
        if ($run['counts_json'] === null || (int)$run['verified_through'] !== (int)$run['row_count']) {
            throw new DomainException('capture_content_integrity');
        }
        $page = $this->readPage($run, $resource, $after, self::PAGE);
        if ($retained) {
            $current = $this->loadRetained($spaceId, $id);
            if (!hash_equals($run['chain_sha'], $current['chain_sha'])) throw new DomainException('capture_content_integrity');
        } else {
            // A discard may have removed a page before the metadata query: never an ordinary end.
            $this->assertStillSealed($run);
        }
        return $this->inventoryPage($run, $resource, $after, $page, $retained);
    }

    /** Pure classification of one page of already verified records. */
    private function inventoryPage(array $run, string $resource, int $after, array $page, bool $retained): array {
        $summary = $this->summary($run);
        $valid = static fn(mixed $c, mixed $s): bool => is_string($c) && preg_match('/^[A-Z]{3}$/D', $c) === 1
            && is_int($s) && $s >= 0 && $s <= 9;
        $classes = array_fill_keys(['supported_creatable', 'supported_rate_only', 'unsupported_currency',
            'scale_mismatch', 'inconsistent', 'unresolved', 'no_money'], 0);
        $counts = [];
        $rows = [];
        $entries = 0;
        foreach ($page['records'] as $entry) {
            $record = $entry['record'];
            $pairs = [];
            foreach (is_array($record->money ?? null) ? $record->money : [] as $money) {
                $pairs[] = is_object($money) ? [$money->currency ?? null, $money->scale ?? null] : [null, null];
            }
            $currencies = [];
            $scales = [];
            foreach ($pairs as [$c, $s]) {
                $currencies[self::encode($c)] = true;
                $scales[self::encode($s)] = true;
            }
            $detail = null;
            $class = 'no_money';
            if ($pairs !== []) {
                [$c0, $s0] = $pairs[0];
                $class = CurrencyMetadata::classify($c0, $s0);
                if ($class === 'unresolved' && $valid($c0, $s0)) {
                    // Verified transport scale above the registry bound: never "malformed".
                    $class = CurrencyMetadata::classify($c0, 0) === 'unsupported_currency'
                        ? 'unsupported_currency' : 'scale_mismatch';
                }
                if (count($currencies) > 1) {
                    $class = 'inconsistent';
                    $detail = 'multiple_currencies';
                } elseif (count($scales) > 1) {
                    $class = 'inconsistent';
                    $detail = 'multiple_scales';
                } elseif ($class === 'unresolved') {
                    $detail = is_string($c0) && preg_match('/^[A-Z]{3}$/D', $c0) === 1
                        ? 'scale_missing_or_malformed' : 'currency_missing_or_malformed';
                }
            }
            $seen = [];
            foreach ($pairs as [$c, $s]) {
                $nc = is_string($c) && preg_match('/^[A-Z]{3}$/D', $c) === 1 ? $c : null;
                $ns = is_int($s) && $s >= 0 && $s <= 9 ? $s : null;
                $key = implode("\0", [$resource, (string)$nc, $ns === null ? '' : (string)$ns, $class]);
                $counts[$key] ??= ['resource' => $resource, 'currency' => $nc, 'scale' => $ns,
                    'classification' => $class, 'records' => 0, 'entries' => 0];
                ++$counts[$key]['entries'];
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    ++$counts[$key]['records'];
                }
                ++$entries;
            }
            ++$classes[$class];
            $single = $pairs !== [] && $class !== 'inconsistent';
            $rows[] = ['ordinal' => $entry['ordinal'], 'recordId' => (string)$record->id,
                'sha256' => $entry['sha256'], 'state' => (string)($record->state ?? ''),
                'currency' => $single && is_string($pairs[0][0]) && preg_match('/^[A-Z]{3}$/D', $pairs[0][0]) === 1
                    ? $pairs[0][0] : null,
                'scale' => $single && $valid('AAA', $pairs[0][1]) ? $pairs[0][1] : null,
                'classification' => $class, 'entries' => count($pairs), 'detail' => $detail];
        }
        ksort($counts, SORT_STRING);
        $counts = array_values($counts);
        $totals = ['records' => count($rows), 'entries' => $entries];
        $first = $rows === [] ? null : $rows[0]['ordinal'];
        $last = $rows === [] ? null : $rows[count($rows) - 1]['ordinal'];
        $authority = $retained ? 'retained_audit_read' : 'owner_imports_read';
        $hash = hash('sha256', self::encode(['librefinance.staged-currency-inventory.v1', CurrencyMetadata::VERSION,
            $run['id'], $run['chain_sha'], $authority, $resource, $after, $page['nextAfter'], $totals, $classes,
            $counts, $rows]));
        return [
            'format' => 'librefinance.staged-currency-inventory.v1',
            'scope' => 'page',
            'authority' => $authority,
            'capture' => ['id' => $summary['id'], 'state' => $summary['state'],
                'chainSha256' => $summary['chainSha256'], 'cutoff' => $summary['cutoff'],
                'source' => $summary['source']],
            'registryVersion' => CurrencyMetadata::VERSION,
            'resource' => $resource,
            'resourceCount' => (int)($summary['counts'][$resource] ?? 0),
            'resourceCounts' => $summary['counts'],
            'unavailableResources' => $summary['unavailable'],
            'after' => $after,
            'returned' => count($rows),
            'firstOrdinal' => $first,
            'lastOrdinal' => $last,
            'nextAfter' => $page['nextAfter'],
            'resourceExhausted' => $page['nextAfter'] === null,
            'aggregateComplete' => false,
            'totals' => $totals,
            'classes' => $classes,
            'counts' => $counts,
            'rows' => $rows,
            'inventoryHash' => $hash,
            'sourceAttested' => false,
            'applyAuthorized' => false,
            'writes' => false,
        ];
    }

    private function loadRetained(int $spaceId, string $id): array {
        $this->access->requireFinancialCapability($spaceId, 'audit.read');
        if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) throw new DomainException('capture_not_found');
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfm_stage_runs')
            ->where($q->expr()->eq('id', $q->createNamedParameter($id)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('state', $q->createNamedParameter('retained')));
        $run = $this->one($q);
        if ($run === null) throw new DomainException('capture_not_found');
        if ($run['retained_at'] === null || $run['counts_json'] === null
            || (int)$run['verified_through'] !== (int)$run['row_count']) {
            throw new DomainException('capture_content_integrity');
        }
        return $run;
    }

    private function readPage(array $run, string $resource, int $after, int $limit): array {
        if ($after < 0 || $limit < 1 || $limit > self::PAGE || !in_array($resource, $this->resources($run), true)) {
            throw new DomainException('invalid_capture_scope');
        }
        $page = $this->rows($run['id'], $after, $limit, $resource);
        $rows = $page['rows'];
        $records = array_map(fn(array $row): array => ['ordinal' => (int)$row['ordinal'],
            'sha256' => $row['body_sha'], 'record' => $this->decodeRow($row)], $rows);
        return ['records' => $records, 'nextAfter' => $page['more'] ? (int)end($rows)['ordinal'] : null,
            'applyAuthorized' => false];
    }

    /** Exact indexed lookup from the immutable, verified capture. */
    public function lookup(int $spaceId, string $id, string $resource, array $sourceIds): array {
        $run = $this->load($spaceId, $this->actor($spaceId, 'imports.read'), $id);
        if (!in_array($run['state'], self::VERIFIED_STATES, true)) throw new DomainException('capture_state_conflict');
        if (!in_array($resource, $this->resources($run), true) || !array_is_list($sourceIds)
            || count($sourceIds) > self::PAGE) throw new DomainException('invalid_capture_scope');
        foreach ($sourceIds as $sourceId) {
            if (!is_string($sourceId) || !$this->identity($sourceId, 128)) throw new DomainException('invalid_capture_scope');
        }
        if ($sourceIds === []) {
            $this->assertStillSealed($run);
            return [];
        }
        $keys = array_values(array_unique(array_map(fn(string $sourceId): string => $this->key($resource, $sourceId), $sourceIds)));
        // Assess exact indexed matches using metadata before buffering any bodies.
        // An oversized exact lookup is an explicit retryable error, never a partial result.
        $q = $this->db->getQueryBuilder();
        $q->select('ordinal', 'resource', 'source_id', 'record_key', 'body_sha', 'body_bytes')->from('lfm_stage_rows')
            ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
            ->andWhere($q->expr()->in('record_key', $q->createNamedParameter($keys, IQueryBuilder::PARAM_STR_ARRAY)));
        $metadata = [];
        $size = 0;
        foreach ($this->all($q) as $row) {
            $bytes = (int)$row['body_bytes'];
            if ($row['resource'] !== $resource || !in_array($row['source_id'], $sourceIds, true)
                || $row['record_key'] !== $this->key($resource, $row['source_id'])
                || isset($metadata[$row['record_key']]) || $bytes < 1 || $bytes > self::PAGE_BYTES) {
                throw new DomainException('capture_content_integrity');
            }
            if ($size + $bytes > self::PAGE_BYTES) throw new DomainException('capture_lookup_byte_limit');
            $size += $bytes;
            $metadata[$row['record_key']] = [(int)$row['ordinal'], $row['source_id'], $row['body_sha'], $bytes];
        }
        if ($metadata === []) {
            $this->assertStillSealed($run);
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('ordinal', 'resource', 'source_id', 'record_key', 'body_sha', 'body_bytes', 'body')->from('lfm_stage_rows')
            ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
            ->andWhere($q->expr()->in('record_key', $q->createNamedParameter(array_keys($metadata), IQueryBuilder::PARAM_STR_ARRAY)));
        $out = [];
        foreach ($this->all($q) as $row) {
            if ($row['resource'] !== $resource || ($metadata[$row['record_key']] ?? null) !==
                [(int)$row['ordinal'], $row['source_id'], $row['body_sha'], (int)$row['body_bytes']]) {
                throw new DomainException('capture_content_integrity');
            }
            $out[$row['source_id']] = ['ordinal' => (int)$row['ordinal'], 'sha256' => $row['body_sha'],
                'record' => $this->decodeRow($row)];
        }
        $this->assertStillSealed($run);
        if (count($out) !== count($metadata)) throw new DomainException('capture_content_integrity');
        return $out;
    }

    /**
     * All children of an exact parent identity, irrespective of the declared
     * role. A mapper must see unqualified children as well as canonical ones.
     */
    public function children(int $spaceId, string $id, string $resource, string $parentResource,
        string $parentId, int $after = 0, int $limit = self::PAGE): array {
        $run = $this->load($spaceId, $this->actor($spaceId, 'imports.read'), $id);
        if (!in_array($run['state'], self::VERIFIED_STATES, true)) throw new DomainException('capture_state_conflict');
        if ($after < 0 || $limit < 1 || $limit > self::PAGE || !$this->identity($parentId, 128)
            || !in_array($resource, $this->resources($run), true)
            || !in_array($parentResource, $this->resources($run), true)) {
            throw new DomainException('invalid_capture_scope');
        }
        $page = $this->rows($id, $after, $limit, $resource, $this->key($parentResource, $parentId));
        $records = [];
        foreach ($page['rows'] as $row) {
            $record = $this->decodeRow($row);
            $found = false;
            foreach ($record->references as $ref) {
                $found = $found || ($ref->resource === $parentResource && $ref->id === $parentId);
            }
            if (!$found || $row['resource'] !== $resource) throw new DomainException('capture_content_integrity');
            $records[] = ['ordinal' => (int)$row['ordinal'], 'sha256' => $row['body_sha'], 'record' => $record];
        }
        $this->assertStillSealed($run);
        return ['records' => $records, 'nextAfter' => $page['more'] ? end($records)['ordinal'] : null];
    }

    /**
     * Check potential destination collisions across the entire sealed capture.
     * A malformed conflicting record is not a reason to pick another record
     * automatically. Unknown tax periods conflict with every same-code revision.
     *
     * @param list<array> $entries bounded verified page or dependency group
     * @return list<string> source identities that must be withheld
     */
    public function mappingConflicts(int $spaceId, string $id, string $resource, array $entries): array {
        $run = $this->load($spaceId, $this->actor($spaceId, 'imports.read'), $id);
        if (!in_array($run['state'], self::VERIFIED_STATES, true)) throw new DomainException('capture_state_conflict');
        if ((int)$run['key_version'] !== NativeMappingKey::VERSION) {
            throw new DomainException('capture_mapping_index_required');
        }
        if (!array_is_list($entries) || count($entries) > 250 || !in_array($resource, $this->resources($run), true)) {
            throw new DomainException('invalid_capture_scope');
        }
        $keys = [];
        $projections = [];
        foreach ($entries as $entry) {
            $projection = NativeMappingKey::project($resource, $entry['record']);
            if ($projection['native_key'] === null) continue;
            $source = (string)$entry['record']->id;
            $keys[$projection['native_key']] = true;
            $projections[$source] = $projection;
        }
        if ($resource === 'tax_rules') {
            // Overlaps were computed once for the whole capture by the resumable
            // sweep that sealed it. Review, plan and apply only read bounded markers.
            $conflicts = $this->taxConflicts($id, $resource, $projections);
            $this->assertStillSealed($run);
            return $conflicts;
        }
        $counts = [];
        if ($keys !== []) {
            $q = $this->db->getQueryBuilder();
            $q->select('native_key')->selectAlias($q->func()->count('*'), 'n')->from('lfm_stage_rows')
                ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
                ->andWhere($q->expr()->eq('resource', $q->createNamedParameter($resource)))
                ->andWhere($q->expr()->in('native_key', $q->createNamedParameter(array_keys($keys), IQueryBuilder::PARAM_STR_ARRAY)))
                ->groupBy('native_key');
            foreach ($this->all($q) as $row) $counts[$row['native_key']] = (int)$row['n'];
        }
        $conflicts = [];
        foreach ($projections as $source => $projection) {
            $count = $counts[$projection['native_key']] ?? 0;
            if ($count < 1) throw new DomainException('capture_content_integrity');
            if ($count > 1) $conflicts[] = (string)$source;
        }
        $this->assertStillSealed($run);
        return $conflicts;
    }

    /**
     * Archived history (bills or invoices deleted in the source) whose number a live document of the same
     * sealed capture also uses. Archived rows carry no native key, so mappingConflicts() cannot see them; the
     * live document must always win whatever the page order, so such history is withheld.
     *
     * @param list<array> $entries bounded verified page or dependency group
     * @return list<string> source identities of shadowed archived documents
     */
    public function archivedShadowed(int $spaceId, string $id, string $resource, array $entries): array {
        if (!in_array($resource, ['bills', 'invoices'], true)) return [];
        $run = $this->load($spaceId, $this->actor($spaceId, 'imports.read'), $id);
        if (!in_array($run['state'], self::VERIFIED_STATES, true)) throw new DomainException('capture_state_conflict');
        if (!array_is_list($entries) || count($entries) > 250 || !in_array($resource, $this->resources($run), true)) {
            throw new DomainException('invalid_capture_scope');
        }
        $keys = [];
        foreach ($entries as $entry) {
            if (($entry['record']->state ?? null) !== 'archived') continue;
            $live = clone $entry['record'];
            $live->state = 'active';
            $key = NativeMappingKey::project($resource, $live)['native_key'];
            if ($key !== null) $keys[(string)$entry['record']->id] = $key;
        }
        if ($keys === []) return [];
        $q = $this->db->getQueryBuilder();
        $q->selectDistinct('native_key')->from('lfm_stage_rows')
            ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
            ->andWhere($q->expr()->eq('resource', $q->createNamedParameter($resource)))
            ->andWhere($q->expr()->in('native_key', $q->createNamedParameter(array_values(array_unique($keys)),
                IQueryBuilder::PARAM_STR_ARRAY)));
        $used = [];
        foreach ($this->all($q) as $row) $used[$row['native_key']] = true;
        $this->assertStillSealed($run);
        return array_values(array_map('strval', array_keys(array_filter($keys,
            static fn(string $key): bool => isset($used[$key])))));
    }

    /**
     * Read the sweep's persisted markers of at most one bounded entry list by
     * exact record_key. Never counts or scans a key's revision history.
     *
     * @param array<string|int,array> $projections source id => candidate projection
     * @return list<string>
     */
    private function taxConflicts(string $id, string $resource, array $projections): array {
        $rows = [];
        foreach (array_chunk(array_map('strval', array_keys($projections)), self::PAGE) as $sources) {
            $byKey = [];
            foreach ($sources as $source) $byKey[$this->key($resource, $source)] = $source;
            $q = $this->db->getQueryBuilder();
            $q->select('record_key', 'native_key', 'native_order', 'native_conflict')->from('lfm_stage_rows')
                ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
                ->andWhere($q->expr()->in('record_key', $q->createNamedParameter(array_keys($byKey), IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($this->all($q) as $row) {
                if (!isset($byKey[$row['record_key']])) throw new DomainException('capture_content_integrity');
                $rows[$byKey[$row['record_key']]] = $row;
            }
        }
        $conflicts = [];
        foreach ($projections as $source => $projection) {
            $row = $rows[(string)$source] ?? null;
            if ($row === null || $row['native_key'] !== $projection['native_key']
                || $row['native_order'] !== $projection['native_order']) {
                throw new DomainException('capture_content_integrity');
            }
            if ((int)$row['native_conflict'] === 1) $conflicts[] = (string)$source;
        }
        return $conflicts;
    }

    /**
     * Mark an interrupted capture unusable before removing its private rows
     * in bounded operations. Does not touch origin mappings or financial data.
     * Once a mapping/apply stage is added, its lifecycle must own retention.
     */
    public function discardNext(int $spaceId, string $id): array {
        $run = $this->load($spaceId, $this->actor($spaceId, 'imports.apply'), $id);
        if ($run['state'] === 'retained') throw new DomainException('capture_retained');
        if (!in_array($run['state'], ['capturing', 'verifying', 'sealed', 'discarding'], true)) {
            throw new DomainException('capture_state_conflict');
        }
        if ($run['state'] !== 'discarding') $this->advance($run, ['state' => 'discarding']);
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->select('ordinal')->from('lfm_stage_rows')
                ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
                ->orderBy('ordinal', 'ASC')->setMaxResults(self::PAGE);
            $ordinals = array_map('intval', array_column($this->all($q), 'ordinal'));
            if ($ordinals !== []) {
                foreach (['lfm_stage_refs' => 'from_ordinal', 'lfm_stage_rows' => 'ordinal'] as $table => $column) {
                    $q = $this->db->getQueryBuilder();
                    $q->delete($table)->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
                        ->andWhere($q->expr()->in($column, $q->createNamedParameter($ordinals, IQueryBuilder::PARAM_INT_ARRAY)))
                        ->executeStatement();
                }
                $this->db->commit();
                return ['id' => $id, 'state' => 'discarding', 'applyAuthorized' => false];
            }
            $q = $this->db->getQueryBuilder();
            $q->select('sequence')->from('lfm_stage_pages')
                ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
                ->orderBy('sequence', 'ASC')->setMaxResults(self::PAGE);
            $pages = array_map('intval', array_column($this->all($q), 'sequence'));
            if ($pages !== []) {
                $q = $this->db->getQueryBuilder();
                $q->delete('lfm_stage_pages')->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
                    ->andWhere($q->expr()->in('sequence', $q->createNamedParameter($pages, IQueryBuilder::PARAM_INT_ARRAY)))
                    ->executeStatement();
                $this->db->commit();
                return ['id' => $id, 'state' => 'discarding', 'applyAuthorized' => false];
            }
            $q = $this->db->getQueryBuilder();
            $q->delete('lfm_stage_runs')->where($q->expr()->eq('id', $q->createNamedParameter($id)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('actor_uid', $q->createNamedParameter($run['actor_uid'])))
                ->andWhere($q->expr()->eq('state', $q->createNamedParameter('discarding')))->executeStatement();
            $this->db->commit();
            return ['id' => $id, 'state' => 'discarded', 'applyAuthorized' => false];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** The final state observation is the read's linearization point.
     * A capture can never return from discarding to sealed.
     */
    private function assertStillSealed(array $run): void {
        $space = (int)$run['space_id'];
        $current = $this->load($space, $this->actor($space, 'imports.read'), $run['id']);
        if (!in_array($current['state'], self::VERIFIED_STATES, true)
            || !hash_equals($run['chain_sha'], $current['chain_sha'])) {
            throw new DomainException('capture_state_conflict');
        }
    }

    public function status(int $spaceId, string $id): array {
        return $this->summary($this->load($spaceId, $this->actor($spaceId, 'imports.read'), $id));
    }

    private function actor(int $spaceId, string $capability): string {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, $capability);
        if ($capability !== 'imports.read') {
            $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        }
        $actor = $this->session->getUser()?->getUID();
        if ($actor === null || $actor === '') throw new DomainException('authentication_required');
        return $actor;
    }

    private function load(int $spaceId, string $actor, string $id): array {
        if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) throw new DomainException('capture_not_found');
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfm_stage_runs')->where($q->expr()->eq('id', $q->createNamedParameter($id)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('actor_uid', $q->createNamedParameter($actor)));
        $row = $this->one($q);
        if ($row === null || $row['actor_uid'] !== $actor) throw new DomainException('capture_not_found');
        return $row;
    }

    private function advance(array $run, array $values): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfm_stage_runs');
        foreach ($values as $column => $value) $q->set($column, $this->param($q, $value));
        foreach (['id', 'space_id', 'actor_uid', 'state', 'next_page', 'verified_through', 'chain_sha', 'scan_steps'] as $column) {
            $value = in_array($column, ['space_id', 'next_page', 'verified_through', 'scan_steps'], true)
                ? (int)$run[$column] : $run[$column];
            $q->andWhere($q->expr()->eq($column, $this->param($q, $value)));
        }
        if ($q->executeStatement() !== 1) throw new DomainException('capture_state_conflict');
    }

    /**
     * First page only the small indexed metadata, then fetch the selected bodies.
     * A row-count-only query could buffer 100 very large records in the driver.
     */
    private function rows(string $id, int $after, int $limit, ?string $resource = null,
        ?string $parentKey = null): array {
        $q = $this->db->getQueryBuilder();
        if ($parentKey !== null) {
            // Bounded distinct child ordinals straight from the ordered reference
            // index (run, target, source resource, from ordinal), irrespective of the
            // declared relation type; duplicate refs of one child collapse to one.
            $q->select('from_ordinal')->from('lfm_stage_refs')
                ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
                ->andWhere($q->expr()->eq('target_key', $q->createNamedParameter($parentKey)))
                ->andWhere($q->expr()->eq('source_resource', $q->createNamedParameter((string)$resource)))
                ->andWhere($q->expr()->gt('from_ordinal', $q->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
                ->groupBy('from_ordinal')->orderBy('from_ordinal', 'ASC')->setMaxResults($limit + 1);
            $candidates = array_map(static fn(array $row): int => (int)$row['from_ordinal'], $this->all($q));
            if ($candidates === []) return ['rows' => [], 'more' => false];
            $q = $this->db->getQueryBuilder();
            $q->select('ordinal', 'resource', 'body_bytes')->from('lfm_stage_rows')
                ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
                ->andWhere($q->expr()->in('ordinal', $q->createNamedParameter($candidates, IQueryBuilder::PARAM_INT_ARRAY)))
                ->orderBy('ordinal', 'ASC');
            $metadata = $this->all($q);
            if (array_map(static fn(array $row): int => (int)$row['ordinal'], $metadata) !== $candidates) {
                throw new DomainException('capture_content_integrity');
            }
            foreach ($metadata as $row) {
                if ($row['resource'] !== $resource) throw new DomainException('capture_content_integrity');
            }
        } else {
            $q->select('r.ordinal', 'r.body_bytes')->from('lfm_stage_rows', 'r')
                ->where($q->expr()->eq('r.run_id', $q->createNamedParameter($id)))
                ->andWhere($q->expr()->gt('r.ordinal', $q->createNamedParameter($after, IQueryBuilder::PARAM_INT)));
            if ($resource !== null) $q->andWhere($q->expr()->eq('r.resource', $q->createNamedParameter($resource)));
            $q->orderBy('r.ordinal', 'ASC')->setMaxResults($limit + 1);
            $metadata = $this->all($q);
        }
        $ordinals = [];
        $size = 0;
        foreach ($metadata as $row) {
            $bytes = (int)$row['body_bytes'];
            if ($bytes < 1 || $bytes > self::PAGE_BYTES) throw new DomainException('capture_content_integrity');
            if (count($ordinals) === $limit || $size + $bytes > self::PAGE_BYTES) break;
            $ordinals[] = (int)$row['ordinal'];
            $size += $bytes;
        }
        if ($ordinals === []) return ['rows' => [], 'more' => false];
        $q = $this->db->getQueryBuilder();
        $q->select('ordinal', 'resource', 'source_id', 'record_key', 'body_sha', 'body_bytes', 'body',
            'native_key', 'native_from', 'native_through', 'native_order')->from('lfm_stage_rows')
            ->where($q->expr()->eq('run_id', $q->createNamedParameter($id)))
            ->andWhere($q->expr()->in('ordinal', $q->createNamedParameter($ordinals, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('ordinal', 'ASC');
        $rows = $this->all($q);
        if (array_map(static fn(array $row): int => (int)$row['ordinal'], $rows) !== $ordinals
            || array_sum(array_column($rows, 'body_bytes')) !== $size) {
            throw new DomainException('capture_content_integrity');
        }
        return ['rows' => $rows, 'more' => count($metadata) > count($ordinals)];
    }

    private function decodeRow(array $row): stdClass {
        if ((int)$row['body_bytes'] !== strlen($row['body'])
            || !hash_equals($row['body_sha'], hash('sha256', $row['body']))) {
            throw new DomainException('capture_content_integrity');
        }
        $record = json_decode($row['body'], false, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!$record instanceof stdClass || $record->id !== $row['source_id']
            || $this->key($row['resource'], $record->id) !== $row['record_key']) {
            throw new DomainException('capture_content_integrity');
        }
        return $record;
    }

    private function summary(array $run): array {
        return ['id' => $run['id'], 'state' => $run['state'], 'nextPage' => (int)$run['next_page'],
            'rowCount' => (int)$run['row_count'], 'verifiedThrough' => (int)$run['verified_through'],
            'chainSha256' => $run['chain_sha'], 'cutoff' => $run['cutoff'],
            'capturedAt' => (int)$run['created_at'],
            'retainedAt' => $run['retained_at'] === null ? null : (int)$run['retained_at'],
            'source' => ['system' => $run['source_system'], 'instanceId' => $run['instance_id'],
                'workspaceId' => $run['source_company_id']],
            'counts' => $run['counts_json'] === null ? null : json_decode($run['counts_json'], true, 8, JSON_THROW_ON_ERROR),
            'unavailable' => json_decode($run['unavailable_json'], true, 8, JSON_THROW_ON_ERROR),
            'keyVersion' => (int)$run['key_version'], 'sourceAttested' => false, 'applyAuthorized' => false];
    }

    private function resources(array $run): array {
        return json_decode($run['resources_json'], true, 8, JSON_THROW_ON_ERROR);
    }

    private function insert(string $table, array $values): void {
        $q = $this->db->getQueryBuilder();
        $q->insert($table)->values(array_map(fn($value) => $this->param($q, $value), $values))->executeStatement();
    }

    private function param(IQueryBuilder $q, mixed $value): mixed {
        return $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
    }

    private function one(IQueryBuilder $q): ?array {
        $result = $q->executeQuery();
        try {
            $row = $result->fetchAssociative();
            return $row === false ? null : $row;
        } finally {
            $result->closeCursor();
        }
    }

    private function all(IQueryBuilder $q): array {
        $result = $q->executeQuery();
        try {
            $rows = [];
            while (($row = $result->fetchAssociative()) !== false) $rows[] = $row;
            return $rows;
        } finally {
            $result->closeCursor();
        }
    }

    private function identity(string $value, int $length): bool {
        return strlen($value) <= $length && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/D', $value) === 1;
    }

    private function key(string $resource, string $id): string {
        return hash('sha256', $resource . "\0" . $id);
    }

    private static function encode(mixed $value): string {
        return json_encode($value, self::FLAGS);
    }
}
