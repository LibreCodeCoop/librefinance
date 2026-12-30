<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Domain\Evidence\EvidenceReference;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCA\LibreFinance\Service\EvidenceService;
use OCA\LibreFinance\Service\ListExclusions;
use OCA\LibreFinance\Service\SaasPolicyRuntimeGate;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

class BankingService {
    private const MODULE = 'librefinance_banking';
    private const MAX_MINOR = 9000000000000;
    /** Evidence subject type binding preserved statement bytes to their source. */
    public const SOURCE_SUBJECT = 'bank_statement_source';
    private const MAX_CHAIN = 50;
    /** Formats sent as the file's exact bytes and imported only after a preview. */
    private const FILE_FORMATS = ['camt053', 'mt940'];
    private const SOURCE_TOKEN = '/\A[A-Za-z0-9][A-Za-z0-9_.:]{0,63}\z/D';

    public function __construct(
        private FinanceApi $finance,
        private IDBConnection $db,
        private IUserSession $session,
        private SaasPolicyRuntimeGate $policies,
        private StatementIdentifierEquivalence $identifiers,
        private AccountReferenceGuard $accountGuard,
        private EvidenceService $evidence,
        private StatementOriginalStore $originals,
    ) {}

    /** @return array<string,mixed> */
    public function list(int $spaceId, int $bankAccountId = 0, string $status = 'all',
        int $afterId = 0, string $from = '', string $through = '', string $search = '',
        string $direction = 'all', int $amountMin = 0, int $amountMax = 0, string $exclude = ''): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        if (!in_array($status, ['all', 'pending', 'matched'], true)) {
            throw new DomainException('invalid_status');
        }
        foreach ([$from, $through] as $date) {
            if ($date === '') {
                continue;
            }
            if (preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) !== 1) {
                throw new DomainException('invalid_date');
            }
            self::date($date);
        }
        if ($from !== '' && $through !== '' && $from > $through) {
            throw new DomainException('invalid_period');
        }
        $term = trim($search);
        if (mb_strlen($term) > 120 || !in_array($direction, ['all', 'in', 'out'], true)
            || $amountMin < 0 || $amountMax < 0 || ($amountMin > 0 && $amountMax > 0 && $amountMin > $amountMax)) {
            throw new DomainException('invalid_transaction_filter');
        }
        $excludeAmount = ListExclusions::parse($exclude, ['amount'], 'invalid_transaction_filter') !== [];
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'bank_account_id', 'external_id', 'booking_date', 'amount_minor',
            'description', 'counterparty', 'status', 'matched_journal_id', 'source_id')
            ->from('lfb_transactions')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            // Newest first: a statement is read from the last movement back.
            ->orderBy('booking_date', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults(51);
        if ($afterId > 0) {
            // The last line already shown; the page goes on from its date.
            $last = $this->db->getQueryBuilder();
            $last->select('booking_date')->from('lfb_transactions')
                ->where($last->expr()->eq('space_id', $last->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($last->expr()->eq('id', $last->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)));
            $date = $last->executeQuery()->fetchOne();
            if ($date === false) {
                throw new DomainException('invalid_cursor');
            }
            $q->andWhere($q->expr()->orX(
                $q->expr()->lt('booking_date', $q->createNamedParameter((string)$date)),
                $q->expr()->andX($q->expr()->eq('booking_date', $q->createNamedParameter((string)$date)),
                    $q->expr()->lt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT))),
            ));
        }
        if ($bankAccountId > 0) {
            $q->andWhere($q->expr()->eq('bank_account_id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)));
        }
        if ($status !== 'all') {
            $q->andWhere($q->expr()->eq('status', $q->createNamedParameter($status)));
        }
        if ($from !== '') {
            $q->andWhere($q->expr()->gte('booking_date', $q->createNamedParameter($from)));
        }
        if ($through !== '') {
            $q->andWhere($q->expr()->lte('booking_date', $q->createNamedParameter($through)));
        }
        if ($term !== '') {
            $like = $q->createNamedParameter('%' . $this->db->escapeLikeParameter($term) . '%');
            $q->andWhere($q->expr()->orX($q->expr()->iLike('description', $like), $q->expr()->iLike('counterparty', $like)));
        }
        if ($direction !== 'all') {
            $q->andWhere($direction === 'in'
                ? $q->expr()->gt('amount_minor', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT))
                : $q->expr()->lt('amount_minor', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
        }
        // Amount bounds compare magnitudes, so they apply to credits and debits alike.
        if ($excludeAmount) {
            $range = ListExclusions::amountRange($q, 'ABS(amount_minor)', $amountMin, $amountMax, true);
            if ($range !== null) {
                $q->andWhere($range);
            }
        } elseif ($amountMin > 0) {
            $q->andWhere($q->expr()->orX(
                $q->expr()->gte('amount_minor', $q->createNamedParameter($amountMin, IQueryBuilder::PARAM_INT)),
                $q->expr()->lte('amount_minor', $q->createNamedParameter(-$amountMin, IQueryBuilder::PARAM_INT)),
            ));
        }
        if ($amountMax > 0 && !$excludeAmount) {
            $q->andWhere($q->expr()->gte('amount_minor', $q->createNamedParameter(-$amountMax, IQueryBuilder::PARAM_INT)));
            $q->andWhere($q->expr()->lte('amount_minor', $q->createNamedParameter($amountMax, IQueryBuilder::PARAM_INT)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        $sourceIds = [];
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['bank_account_id'] = (int)$row['bank_account_id'];
            $row['amount_minor'] = (int)$row['amount_minor'];
            $row['matched_journal_id'] = $row['matched_journal_id'] === null ? null : (int)$row['matched_journal_id'];
            // Rows imported before preservation existed keep NULL: never "verified".
            $row['source_id'] = $row['source_id'] === null ? null : (string)$row['source_id'];
            $row['source_status'] = $row['source_id'] === null ? 'source_unpreserved' : 'preserved';
            if ($row['source_id'] !== null) {
                $sourceIds[$row['source_id']] = true;
            }
        }
        unset($row);
        $pix = $this->pixByTransactions($spaceId, array_column($rows, 'id'));
        foreach ($rows as &$row) {
            $row['pix'] = $pix[$row['id']] ?? null;
        }
        unset($row);
        $sources = [];
        foreach (array_keys($sourceIds) as $sourceId) {
            $source = $this->findSource($spaceId, (string)$sourceId);
            if ($source !== null) {
                // A revoked or mismatching evidence link no longer discloses the digest.
                $available = $this->evidenceVerified($spaceId, $source);
                $sources[] = [
                    'sourceId' => $source['source_id'], 'kind' => $source['kind'],
                    'sha256' => $available ? $source['sha256'] : null,
                    'evidenceStatus' => $available ? 'available' : 'unavailable',
                    'format' => $source['format'],
                    'rowCount' => (int)$source['row_count'],
                    'supersedesSourceId' => $source['supersedes_source_id'],
                    'createdAt' => (int)$source['created_at'],
                ];
            }
        }
        return ['transactions' => $rows, 'sources' => $sources,
            'nextAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    /**
     * Received Pix tied to statement lines (see PixLiveService): who paid and the end-to-end id.
     *
     * @param list<int> $ids
     * @return array<int,array{endToEndId:string,payerName:?string,txid:?string}>
     */
    private function pixByTransactions(int $spaceId, array $ids): array {
        if ($ids === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('transaction_id', 'end_to_end_id', 'payer_name', 'txid')->from('lfb_pix_received')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('transaction_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $out[(int)$r['transaction_id']] = ['endToEndId' => (string)$r['end_to_end_id'],
                'payerName' => $r['payer_name'] === null ? null : (string)$r['payer_name'],
                'txid' => $r['txid'] === null ? null : (string)$r['txid']];
        }
        return $out;
    }

    /** @return ?array<string,mixed> */
    private function findSource(int $spaceId, string $sourceId, ?int $bankAccountId = null,
        bool $locked = false): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_statement_sources')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_id', $q->createNamedParameter($sourceId)));
        if ($bankAccountId !== null) {
            $q->andWhere($q->expr()->eq('bank_account_id',
                $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)));
        }
        if ($locked && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /**
     * The chain from a source up to its original (first element is the source).
     *
     * @return non-empty-list<array<string,mixed>>
     */
    private function sourceChain(int $spaceId, int $bankAccountId, string $sourceId, bool $locked = false): array {
        $chain = [];
        $next = $sourceId;
        for ($depth = 0; $depth < self::MAX_CHAIN && $next !== null; ++$depth) {
            $row = $this->findSource($spaceId, $next, $bankAccountId, $locked);
            if ($row === null) {
                throw new DomainException('source_not_found');
            }
            $chain[] = $row;
            if ($row['kind'] === 'original') {
                return $chain;
            }
            $next = $row['supersedes_source_id'] === null ? null : (string)$row['supersedes_source_id'];
        }
        throw new DomainException('source_not_found');
    }

    /**
     * Authorize before processing even malformed or unsupported input. Return
     * the current effective policy projection for the preview fingerprint.
     *
     * @return array<string,mixed>
     */
    private function importContext(int $spaceId, int $bankAccountId, string $format): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.import_statement');
        $enabled = $this->policies->workspace($spaceId, 'imports.enabled');
        $formats = $this->policies->workspace($spaceId, 'banking.allowedImportFormats');
        if ($enabled['effectiveValue'] !== true
            || (in_array($format, ['csv', 'ofx', ...self::FILE_FORMATS], true)
                && !in_array($format, $formats['effectiveValue'], true))) {
            throw new DomainException('module_disabled');
        }
        return [
            'currency' => $this->finance->requireBankAccount($spaceId, self::MODULE, $bankAccountId),
            'importsPolicy' => $enabled,
            'formatsPolicy' => $formats,
        ];
    }

    /** @return array<string,mixed> */
    private static function parseStatement(string $csv, string $format, string $ofx, string $currency,
        string $file = ''): array {
        // The account currency's stored precision is authoritative; an
        // unsupported currency is rejected rather than assumed to be base-100.
        $precision = in_array($format, ['csv', 'ofx', ...self::FILE_FORMATS], true)
            ? CurrencyMetadata::precision($currency) : 2;
        if ($format === 'csv') {
            if (strlen($csv) < 1 || strlen($csv) > 262144 || !mb_check_encoding($csv, 'UTF-8')
                || $ofx !== '') {
                throw new DomainException('invalid_csv');
            }
            $statement = ['rows' => self::parse($csv, $precision)];
        } elseif ($format === 'ofx') {
            if ($csv !== '') {
                throw new DomainException('invalid_ofx');
            }
            $statement = OfxStatementParser::parse($ofx, $precision, $currency);
            if ($statement['currency'] !== null && $statement['currency'] !== $currency) {
                throw new DomainException('bank_import_currency_mismatch');
            }
        } elseif (in_array($format, self::FILE_FORMATS, true)) {
            if ($csv !== '' || $ofx !== '' || $file === '') {
                throw new DomainException('invalid_statement_file');
            }
            $statement = $format === 'camt053' ? CamtStatementParser::parse($file, $currency, $precision)
                : Mt940StatementParser::parse($file, $currency, $precision);
        } else {
            throw new DomainException('unsupported_bank_import_format');
        }
        if ($statement['rows'] === []) {
            throw new DomainException('empty_import');
        }
        return $statement;
    }

    /**
     * Match using the database's actual equality rule, including a legacy
     * case-insensitive collation. Do not normalize opaque bank identifiers.
     * Bounded batches keep both lookup work and the number of SQL parameters
     * independent of the size of the existing statement.
     *
     * @return array<string,array<string,mixed>>
     */
    private function existingStatementRows(int $spaceId, int $bankAccountId, array $rows, bool $locked): array {
        $existing = [];
        foreach (array_chunk(array_column($rows, 'id'), 100) as $ids) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'amount_minor', 'booking_date', 'description')
                ->from('lfb_transactions')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('bank_account_id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('external_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)));
            // Use the column's own collation for each requested spelling.
            // One stored row may match several requested IDs.
            foreach ($ids as $index => $id) {
                $parameter = $q->createNamedParameter($id);
                $q->selectAlias($q->createFunction('CASE WHEN external_id = ' . $parameter
                    . ' THEN 1 ELSE 0 END'), 'matches_' . $index);
            }
            // Confirmation must observe current rows under MariaDB
            // repeatable-read while the account reservation serializes writers.
            if ($locked && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
                $q->forUpdate();
            }
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $current = [
                    'id' => (int)$row['id'],
                    'amount_minor' => (int)$row['amount_minor'],
                    'booking_date' => (string)$row['booking_date'],
                    'description' => (string)$row['description'],
                ];
                foreach ($ids as $index => $id) {
                    if ((int)$row['matches_' . $index] === 1) {
                        $existing[$id] = $current;
                    }
                }
            }
        }
        return $existing;
    }

    /**
     * The bytes of a CAMT.053 or MT940 file and the format its content has. Runs after the import capability
     * was checked; the format policy is applied to the detected format, never to 'auto'.
     *
     * @return array{0:string,1:string} format and bytes
     */
    private static function statementFile(string $format, string $base64): array {
        if ($format !== 'auto' && !in_array($format, self::FILE_FORMATS, true)) {
            if ($base64 !== '') {
                throw new DomainException('invalid_statement_file');
            }
            return [$format, ''];
        }
        if (strlen($base64) > intdiv(CamtStatementParser::MAX_BYTES * 4, 3) + 4) {
            throw new DomainException('statement_too_large');
        }
        $bytes = base64_decode($base64, true);
        if ($bytes === false || $bytes === '') {
            throw new DomainException('invalid_statement_file');
        }
        $detected = StatementPages::detect($bytes);
        if ($detected === null || ($format !== 'auto' && $detected !== $format)) {
            throw new DomainException('unsupported_bank_import_format');
        }
        return [$detected, $bytes];
    }

    /** Whether the file is of this bank account: false refuses it, null means there is nothing to compare. */
    private function statementAccount(int $spaceId, int $bankAccountId, string $declared): ?bool {
        $q = $this->db->getQueryBuilder();
        $q->select('iban', 'branch_number', 'account_number')->from('lf_accounts')
            ->where($q->expr()->eq('id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative() ?: [];
        return StatementPages::sameAccount($declared, $row['iban'] ?? null, $row['branch_number'] ?? null,
            $row['account_number'] ?? null);
    }

    /** Where an identifier comes from: the formats that derive their own, or the bank's (and CSV's) spelling. */
    private static function identifierFamily(string $id): string {
        return preg_match('/^(camt|mt940)-[0-9a-f]{64}$/D', $id, $m) === 1 ? $m[1] : 'given';
    }

    /**
     * The same movement read from two formats has two identifiers. Pair each still unknown row with one stored
     * row of another format, on the same day (or value date) and amount. Pairs are one to one, so two equal
     * payments of a day stay two. Rows of the same kind of identifier are never paired here.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<string,array<string,mixed>> $existing by identifier
     * @return array<int,array<string,mixed>> row index => stored row
     */
    private function sameMovements(int $spaceId, int $bankAccountId, array $rows, array $existing, bool $locked): array {
        $unknown = array_filter($rows, static fn(array $row): bool => !isset($existing[$row['id']]));
        if ($unknown === []) {
            return [];
        }
        $dates = array_filter([...array_column($unknown, 'date'), ...array_column($unknown, 'value_date')]);
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'external_id', 'amount_minor', 'booking_date', 'description')->from('lfb_transactions')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('bank_account_id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gte('booking_date', $q->createNamedParameter(min($dates))))
            ->andWhere($q->expr()->lte('booking_date', $q->createNamedParameter(max($dates))))
            ->orderBy('id');
        if ($locked && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        $taken = array_flip(array_column($existing, 'id'));
        $free = [];
        $result = $q->executeQuery();
        while (($row = $result->fetchAssociative()) !== false) {
            if (!isset($taken[(int)$row['id']])) {
                $free[$row['booking_date'] . '|' . (int)$row['amount_minor']][] = [
                    'id' => (int)$row['id'], 'family' => self::identifierFamily((string)$row['external_id']),
                    'amount_minor' => (int)$row['amount_minor'], 'booking_date' => (string)$row['booking_date'],
                    'description' => (string)$row['description']];
            }
        }
        $result->closeCursor();
        $pairs = [];
        foreach (['date', 'value_date'] as $field) {
            foreach ($unknown as $index => $row) {
                if (isset($pairs[$index]) || !isset($row[$field])) {
                    continue;
                }
                foreach ($free[$row[$field] . '|' . $row['amount_minor']] ?? [] as $key => $candidate) {
                    if ($candidate['family'] !== self::identifierFamily((string)$row['id'])) {
                        $pairs[$index] = $candidate;
                        unset($free[$row[$field] . '|' . $row['amount_minor']][$key]);
                        break;
                    }
                }
            }
        }
        return $pairs;
    }

    /** @return array<string,mixed> */
    private function inspectStatement(int $spaceId, int $bankAccountId, string $format,
        array $context, array $statement, string $fileHash, bool $locked = false): array {
        $rows = $statement['rows'];
        $existing = $this->existingStatementRows($spaceId, $bankAccountId, $rows, $locked);
        $pairs = $this->sameMovements($spaceId, $bankAccountId, $rows, $existing, $locked);
        $groups = $this->identifiers->representatives(array_column($rows, 'id'));
        $newByGroup = [];
        $counts = ['new' => 0, 'replayed' => 0, 'conflicting' => 0];
        $diagnostics = [];
        $state = [];
        foreach ($rows as $index => $row) {
            $group = $groups[$index];
            $current = $existing[$row['id']] ?? $pairs[$index] ?? $newByGroup[$group] ?? null;
            if ($current === null) {
                // A later equivalent ID must replay or conflict with this
                // prospective insert, including across lookup batch boundaries.
                $newByGroup[$group] = [
                    'id' => null, 'amount_minor' => $row['amount_minor'],
                    'booking_date' => $row['date'], 'description' => $row['description'],
                ];
            }
            $classification = $current === null ? 'new' : (isset($pairs[$index])
                || $current['amount_minor'] === $row['amount_minor']
                && $current['booking_date'] === $row['date']
                && $current['description'] === $row['description'] ? 'replayed' : 'conflicting');
            ++$counts[$classification];
            $diagnostics[] = [
                'row' => $index + 1,
                'externalId' => $row['id'],
                'date' => $row['date'],
                'amountMinor' => $row['amount_minor'],
                'description' => $row['description'],
                'classification' => $classification,
            ];
            $state[] = $current;
        }
        $ready = $counts['conflicting'] === 0;
        $declared = [];
        if (isset($statement['openingMinor'])) {
            $declared['statement'] = ['openingMinor' => $statement['openingMinor'],
                'closingMinor' => $statement['closingMinor'], 'from' => $statement['from'],
                'through' => $statement['through'], 'accountChecked' => $context['accountChecked'] ?? false];
        }
        return [
            'contractVersion' => 1,
            'bankAccountId' => $bankAccountId,
            'format' => $format,
            'currency' => $context['currency'],
            'currencyPrecision' => CurrencyMetadata::precision($context['currency']),
            'counts' => $counts,
            'rows' => $diagnostics,
            'fileError' => null,
            'ready' => $ready,
            'previewHash' => $ready ? hash('sha256', json_encode([
                'version' => 1, 'actor' => $this->uid(), 'spaceId' => $spaceId,
                'bankAccountId' => $bankAccountId, 'format' => $format,
                'context' => $context, 'statement' => $statement,
                'fileHash' => $fileHash, 'existing' => $state,
            ], JSON_THROW_ON_ERROR)) : null,
            'postingCreated' => false,
        ] + $declared;
    }

    /** Strict all-or-nothing parser; invalid files never produce partial rows. */
    public function previewImport(int $spaceId, int $bankAccountId, string $csv,
        string $format = 'csv', string $ofx = '', string $statementBase64 = ''): array {
        $context = $this->importContext($spaceId, $bankAccountId, $format);
        $file = '';
        try {
            [$detected, $file] = self::statementFile($format, $statementBase64);
            if ($detected !== $format) {
                $format = $detected;
                $context = $this->importContext($spaceId, $bankAccountId, $format);
            }
            [$statement, $context] = $this->readStatement($spaceId, $bankAccountId, $csv, $format, $ofx, $file, $context);
        } catch (DomainException $e) {
            // A failed strict parser has no reliable complete row count.
            $reason = $e->getMessage();
            if (in_array($reason, ['module_disabled', 'permission_denied', 'space_not_found', 'bank_account_not_found'], true)) {
                throw $e; // The detected format is not allowed, or access was lost: not a problem of the file.
            }
            return [
                'contractVersion' => 1, 'bankAccountId' => $bankAccountId,
                'format' => $format, 'currency' => $context['currency'],
                'currencyPrecision' => CurrencyMetadata::supported()[$context['currency']] ?? null,
                'counts' => null, 'rows' => [], 'ready' => false, 'previewHash' => null,
                'fileError' => ['classification' => in_array($reason, [
                    'unsupported_bank_import_format', 'bank_import_currency_mismatch', 'invalid_ofx_currency',
                    'bank_import_account_mismatch',
                    'unsupported_currency',
                ], true) ? 'unsupported' : 'malformed', 'code' => $reason,
                    'row' => $e instanceof StatementParseException ? $e->row : null],
                'postingCreated' => false,
            ];
        }
        return $this->inspectStatement($spaceId, $bankAccountId, $format, $context, $statement,
            hash('sha256', self::submitted($format, $csv, $ofx, $file)));
    }

    private static function submitted(string $format, string $csv, string $ofx, string $file): string {
        return in_array($format, self::FILE_FORMATS, true) ? $file : ($format === 'ofx' ? $ofx : $csv);
    }

    /**
     * Parse the statement and check that it is of this account.
     *
     * @param array<string,mixed> $context
     * @return array{0:array<string,mixed>,1:array<string,mixed>} statement and context
     */
    private function readStatement(int $spaceId, int $bankAccountId, string $csv, string $format, string $ofx,
        string $file, array $context): array {
        $statement = self::parseStatement($csv, $format, $ofx, $context['currency'], $file);
        return [$statement, $this->accountContext($spaceId, $bankAccountId, $statement, $context)];
    }

    /**
     * Refuse a statement of another account. The answer joins the context, so the preview fingerprint covers it.
     *
     * @param array<string,mixed> $statement
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private function accountContext(int $spaceId, int $bankAccountId, array $statement, array $context): array {
        if (isset($statement['account'])) {
            $same = $this->statementAccount($spaceId, $bankAccountId, $statement['account']);
            if ($same === false) {
                throw new DomainException('bank_import_account_mismatch');
            }
            $context['accountChecked'] = $same === true;
        }
        return $context;
    }

    /** @return array<string,mixed> */
    public function import(int $spaceId, int $bankAccountId, string $csv,
        string $format = 'csv', string $ofx = '', ?string $previewHash = null,
        ?int $sourceFileId = null, ?string $supersedesSourceId = null, string $statementBase64 = ''): array {
        // Preserve the legacy immediate API while requiring a supplied
        // fingerprint to match the current authoritative preview.
        $initialContext = $this->importContext($spaceId, $bankAccountId, $format);
        [$detected, $file] = self::statementFile($format, $statementBase64);
        if ($detected !== $format) {
            $format = $detected;
            $initialContext = $this->importContext($spaceId, $bankAccountId, $format);
        }
        if ($file !== '' && $previewHash === null) {
            throw new DomainException('bank_import_preview_required');
        }
        if ($previewHash !== null && !preg_match('/^[0-9a-f]{64}$/D', $previewHash)) {
            throw new DomainException('bank_import_preview_changed');
        }
        // Preservation is opt-in; without a Files ID nothing is claimed.
        if ($sourceFileId !== null && ($sourceFileId < 1 || $previewHash === null
            || !in_array($format, ['csv', 'ofx', ...self::FILE_FORMATS], true))) {
            throw new DomainException($previewHash === null && $sourceFileId !== null && $sourceFileId >= 1
                ? 'bank_import_preview_required' : 'invalid_source_file');
        }
        if ($supersedesSourceId !== null && ($sourceFileId === null
            || preg_match(self::SOURCE_TOKEN, $supersedesSourceId) !== 1)) {
            throw new DomainException('invalid_source_file');
        }
        // Pure file validation needs no write reservation. Recheck authority
        // and currency under the reservation before inspecting or writing rows.
        [$statement] = $this->readStatement($spaceId, $bankAccountId, $csv, $format, $ofx, $file, $initialContext);
        $sha256 = hash('sha256', self::submitted($format, $csv, $ofx, $file));
        $created = 0;
        $skipped = 0;
        // The original of these formats is always kept: a file the person already has in Files, or a copy written
        // there now. Written before the reservation, so no storage is touched while it is held.
        $stored = null;
        if ($file !== '' && $sourceFileId === null && !$this->alreadyKept($spaceId, $bankAccountId, $format, $sha256)) {
            $stored = $this->originals->write($bankAccountId, $format, $statement['through'], $sha256, $file);
            $sourceFileId = $stored->getId();
        }
        $this->db->beginTransaction();
        try {
            // importContext already authorized this exact space and account
            // before the transaction. Reserve it BEFORE any consistent read:
            // a capability check here could establish an old InnoDB snapshot
            // while we wait for a concurrent account writer. The guard uses
            // a scoped UPDATE and a current locking read. Reauthorize only
            // after the reservation, before inspecting evidence or writing.
            $reservedCurrency = $this->accountGuard->reserve($spaceId, $bankAccountId, true);
            $context = $this->importContext($spaceId, $bankAccountId, $format);
            $currency = $context['currency'];
            if ($reservedCurrency !== $currency || $initialContext['currency'] !== $currency) {
                throw new DomainException('bank_import_preview_changed');
            }
            // The saved bank details may have changed since: compare again under the reservation.
            $context = $this->accountContext($spaceId, $bankAccountId, $statement, $context);
            $review = $this->inspectStatement($spaceId, $bankAccountId, $format, $context, $statement, $sha256, true);
            if ($previewHash !== null && (!$review['ready']
                || !hash_equals($review['previewHash'], $previewHash))) {
                throw new DomainException('bank_import_preview_changed');
            }
            if (!$review['ready']) {
                throw new DomainException('bank_import_conflict');
            }
            $source = null;
            if ($sourceFileId !== null) {
                // Same reservation and transaction as the rows: any failure,
                // permission loss or hash mismatch rolls everything back.
                $source = $this->preserveSource($spaceId, $bankAccountId, $format,
                    $sha256, count($statement['rows']),
                    $sourceFileId, $supersedesSourceId);
            }
            foreach ($statement['rows'] as $index => $row) {
                if ($review['rows'][$index]['classification'] === 'replayed') {
                    ++$skipped;
                    continue;
                }
                $values = [
                    'space_id' => $spaceId, 'bank_account_id' => $bankAccountId,
                    'external_id' => $row['id'], 'booking_date' => $row['date'],
                    'amount_minor' => $row['amount_minor'], 'description' => $row['description'],
                    'status' => 'pending', 'matched_journal_id' => null,
                    'created_by' => $this->uid(), 'created_at' => time(),
                ];
                if ($source !== null) {
                    $values['source_id'] = $source['sourceId'];
                }
                $this->insert('lfb_transactions', $values);
                $id = (int)$this->db->lastInsertId('*PREFIX*lfb_transactions');
                $this->audit($spaceId, $id, 'bank_transaction.imported');
                ++$created;
            }
            $this->db->commit();
            $result = ['imported' => $created, 'skipped' => $skipped, 'currency' => $currency];
            if ($source !== null) {
                $result += ['sourceId' => $source['sourceId'], 'sourceSha256' => $source['sha256'],
                    'sourceKind' => $source['kind']];
            }
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($stored !== null) {
                $this->originals->discard($stored);
            }
            if ($e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('bank_import_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Build a complete derived OFX 2.x statement for one account and period.
     * It is read-only: posting and reconciliation status are never touched.
     * Unknown bank identifiers and balances are omitted, never invented.
     *
     * Preserved originals are reported through their recorded hash and correction
     * version. A row without a preserved source is reported as source_unpreserved,
     * never as verified; $requireVerified rejects such a scope.
     *
     * @return array{filename:string,content:string,sha256:string,rows:int,sourceStatus:string}
     */
    public function exportStatement(int $spaceId, int $bankAccountId, string $from, string $through,
        ?string $correctionSourceId = null, bool $requireVerified = false): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        if ($bankAccountId < 1 || $from === '' || $through === '') {
            // A complete export needs an explicit account and closed period.
            throw new DomainException('export_scope_required');
        }
        if ($correctionSourceId !== null && preg_match(self::SOURCE_TOKEN, $correctionSourceId) !== 1) {
            throw new DomainException('source_not_found');
        }
        foreach ([$from, $through] as $date) {
            if (preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) !== 1) {
                throw new DomainException('invalid_date');
            }
            self::date($date);
        }
        if ($from > $through) {
            throw new DomainException('invalid_period');
        }
        // Reading evidence needs bank.read only (checked above); the account must
        // still belong to this exact workspace and be a bank account.
        $account = $this->db->getQueryBuilder();
        $account->select('currency', 'is_bank')->from('lf_accounts')
            ->where($account->expr()->eq('id', $account->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($account->expr()->eq('space_id', $account->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $found = $account->executeQuery()->fetchAssociative();
        if ($found === false || !(bool)$found['is_bank']) {
            throw new DomainException('bank_account_not_found');
        }
        $currency = (string)$found['currency'];
        $precision = CurrencyMetadata::precision($currency);
        $q = $this->db->getQueryBuilder();
        $q->select('external_id', 'booking_date', 'amount_minor', 'description', 'source_id')
            ->from('lfb_transactions')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('bank_account_id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gte('booking_date', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('booking_date', $q->createNamedParameter($through)))
            ->orderBy('booking_date', 'ASC')->addOrderBy('id', 'ASC')
            ->setMaxResults(501);
        $rows = $q->executeQuery()->fetchAllAssociative();
        if ($rows === []) {
            throw new DomainException('empty_export');
        }
        if (count($rows) > 500) {
            // Never silently truncate a statement presented as complete.
            throw new DomainException('export_scope_incomplete');
        }
        foreach ($rows as $index => $row) {
            // Some connections return integers as numeric strings.
            $rows[$index]['amount_minor'] = (int)$row['amount_minor'];
        }
        $unpreserved = false;
        $sourceIds = [];
        foreach ($rows as $row) {
            if ($row['source_id'] === null) {
                $unpreserved = true;
            } else {
                $sourceIds[(string)$row['source_id']] = true;
            }
        }
        if ($unpreserved && $requireVerified) {
            throw new DomainException('source_unpreserved');
        }
        // A selected source must own at least one exported row; otherwise its
        // hash and version would read as evidence for rows it never supplied.
        if ($correctionSourceId !== null) {
            // Unknown or foreign sources stay 404 source_not_found.
            $this->sourceChain($spaceId, $bankAccountId, $correctionSourceId);
            if (!isset($sourceIds[$correctionSourceId])) {
                throw new DomainException('source_not_in_scope');
            }
        }
        $sources = [];
        foreach (array_keys($sourceIds) as $sourceId) {
            $chain = $this->sourceChain($spaceId, $bankAccountId, (string)$sourceId);
            // Every preserved source must still be an active evidence link whose
            // recorded hash equals the immutable one; otherwise it is unverified.
            foreach ($chain as $link) {
                if (!$this->evidenceVerified($spaceId, $link)) {
                    throw new DomainException('source_unverified');
                }
            }
            $sources[] = [
                'sourceId' => (string)$sourceId,
                'originalSha256' => (string)$chain[array_key_last($chain)]['sha256'],
                'version' => count($chain) - 1,
            ];
        }
        $content = OfxStatementExporter::export($rows, $currency, $precision, $from, $through,
            gmdate('YmdHis'), $sources, $unpreserved);
        return [
            'filename' => 'derived-' . $bankAccountId . '-' . $from . '-' . $through . '.ofx',
            'content' => $content,
            'sha256' => hash('sha256', $content),
            'rows' => count($rows),
            'sourceStatus' => $unpreserved || $sources === [] ? 'source_unpreserved' : 'preserved',
        ];
    }

    /** An earlier import already keeps this exact file for the account. */
    private function alreadyKept(int $spaceId, int $bankAccountId, string $format, string $sha256): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_statement_sources')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('bank_account_id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('format', $q->createNamedParameter($format)))
            ->andWhere($q->expr()->eq('sha256', $q->createNamedParameter($sha256)));
        foreach ($q->executeQuery()->fetchAllAssociative() as $source) {
            if ($this->evidenceVerified($spaceId, $source)) {
                return true;
            }
        }
        return false;
    }

    /** Read-only consistency of a source row with its evidence link (no write). */
    private function evidenceVerified(int $spaceId, array $source): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('sha256', 'state', 'subject_type')->from('lf_evidence')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('evidence_id', $q->createNamedParameter((string)$source['evidence_id'])));
        $row = $q->executeQuery()->fetchAssociative();
        return $row !== false && $row['state'] === 'active'
            && $row['subject_type'] === self::SOURCE_SUBJECT
            && hash_equals((string)$source['sha256'], (string)$row['sha256']);
    }

    /**
     * Link the submitted bytes' Nextcloud file as immutable evidence and record
     * the source. Runs inside the caller's reservation and transaction. A
     * correction is a new source whose evidence is a derivative of the original
     * and never rewrites an earlier source or any posted fact.
     *
     * @return array{sourceId:string,sha256:string,kind:string}
     */
    private function preserveSource(int $spaceId, int $bankAccountId, string $format, string $sha256,
        int $rowCount, int $fileId, ?string $supersedesSourceId): array {
        $kind = 'original';
        $subject = 'src' . bin2hex(random_bytes(16));
        $sourceId = $subject;
        $derivativeId = null;
        if ($supersedesSourceId !== null) {
            $chain = $this->sourceChain($spaceId, $bankAccountId, $supersedesSourceId, true);
            // Same eligibility as export: every existing link must still be active.
            foreach ($chain as $existing) {
                if (!$this->evidenceVerified($spaceId, $existing)) {
                    throw new DomainException('source_unverified');
                }
            }
            // The new source must stay readable by sourceChain() (at most 50).
            if (count($chain) >= self::MAX_CHAIN) {
                throw new DomainException('source_chain_too_long');
            }
            $original = $chain[array_key_last($chain)];
            $kind = 'correction';
            // Evidence derivatives share the original's subject binding.
            $subject = (string)$original['source_id'];
            $derivativeId = (string)$original['evidence_id'];
        }
        $link = $this->evidence->link($spaceId, $fileId, self::SOURCE_SUBJECT, $subject,
            $kind === 'correction' ? EvidenceReference::DERIVATIVE : EvidenceReference::ORIGINAL,
            $derivativeId);
        // A redacted answer (access lost meanwhile) carries no hash: unverified.
        if (!isset($link['sha256'], $link['evidenceId']) || !is_string($link['sha256'])
            || !hash_equals($sha256, $link['sha256'])) {
            throw new DomainException('source_hash_mismatch');
        }
        $this->insert('lfb_statement_sources', [
            'space_id' => $spaceId, 'bank_account_id' => $bankAccountId,
            'source_id' => $sourceId, 'evidence_id' => (string)$link['evidenceId'],
            'sha256' => $sha256, 'format' => $format, 'row_count' => $rowCount,
            'kind' => $kind, 'supersedes_source_id' => $supersedesSourceId,
            'created_by' => $this->uid(), 'created_at' => time(),
        ]);
        return ['sourceId' => $sourceId, 'sha256' => $sha256, 'kind' => $kind];
    }

    /**
     * Read-only comparison of explicit statement balance evidence with the
     * authorized ledger of ONE bank account at a common cutoff. Nothing is
     * written, posted, adjusted or certified. Missing or incomplete statement
     * coverage stays unknown. The statement is identified by its SHA-256 only.
     *
     * @return array<string,mixed>
     */
    public function statementBalanceDiagnostic(int $spaceId, int $bankAccountId, string $cutoff,
        string $ofx = '', ?int $statementBalanceMinor = null, ?string $statementDate = null,
        ?string $periodFrom = null, ?string $periodThrough = null): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        if (preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $cutoff) !== 1) {
            throw new DomainException('invalid_date');
        }
        self::date($cutoff);
        $aq = $this->db->getQueryBuilder();
        $aq->select('currency', 'is_bank')->from('lf_accounts')
            ->where($aq->expr()->eq('id', $aq->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($aq->expr()->eq('space_id', $aq->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $account = $aq->executeQuery()->fetchAssociative();
        if ($account === false || !(bool)$account['is_bank']) {
            throw new DomainException('bank_account_not_found');
        }
        $currency = (string)$account['currency'];
        $precision = CurrencyMetadata::precision($currency);

        // Statement evidence: either parsed OFX or an explicit balance; never both.
        $periodFrom = $periodFrom === '' ? null : $periodFrom;
        $periodThrough = $periodThrough === '' ? null : $periodThrough;
        $statementDate = $statementDate === '' ? null : $statementDate;
        $explicit = $statementBalanceMinor !== null || $statementDate !== null
            || $periodFrom !== null || $periodThrough !== null;
        if ($ofx !== '' && $explicit) {
            throw new DomainException('invalid_statement_evidence');
        }
        $kind = 'none';
        $ofxRows = null;
        $evidenceHash = null;
        $evidence = ['statementPeriod' => null, 'ledgerBalance' => null, 'availableBalance' => null];
        if ($ofx !== '') {
            $parsed = OfxStatementParser::parse($ofx, $precision, $currency, true);
            if ($parsed['currency'] !== null && $parsed['currency'] !== $currency) {
                throw new DomainException('bank_import_currency_mismatch');
            }
            $evidence = $parsed;
            $ofxRows = $parsed['rows'];
            $kind = 'ofx';
            $evidenceHash = hash('sha256', $ofx);
        } elseif ($explicit) {
            if (($statementBalanceMinor === null) !== ($statementDate === null)) {
                throw new DomainException('invalid_statement_evidence');
            }
            foreach ([$statementDate, $periodFrom, $periodThrough] as $date) {
                if ($date !== null) {
                    if (preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) !== 1) {
                        throw new DomainException('invalid_statement_date');
                    }
                    self::date($date);
                }
            }
            $evidence['ledgerBalance'] = $statementBalanceMinor === null ? null
                : ['date' => $statementDate, 'amount_minor' => $statementBalanceMinor, 'currency' => $currency];
            $evidence['statementPeriod'] = $periodFrom === null && $periodThrough === null ? null
                : ['from' => $periodFrom, 'through' => $periodThrough];
            $kind = 'explicit';
            $evidenceHash = hash('sha256', json_encode([
                'account' => $bankAccountId, 'currency' => $currency, 'balanceMinor' => $statementBalanceMinor,
                'date' => $statementDate, 'from' => $periodFrom, 'through' => $periodThrough,
            ], JSON_THROW_ON_ERROR));
        }

        if ($periodFrom === null && isset($evidence['statementPeriod']['from'])) {
            $periodFrom = $evidence['statementPeriod']['from'];
        }
        $state = null;
        for ($attempt = 0; $attempt < 3 && $state === null; ++$attempt) {
            $this->db->beginTransaction();
            try {
                $before = $this->statementReadFingerprint($spaceId, $bankAccountId);
                $candidate = $this->statementLedgerState($spaceId, $bankAccountId, $cutoff, $currency, $periodFrom, $ofxRows);
                $after = $this->statementReadFingerprint($spaceId, $bankAccountId, false);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
            if ($before === $after) {
                $state = $candidate;
            }
        }
        if ($state === null) {
            throw new DomainException('statement_state_changed');
        }
        $bookMinor = $state['bookMinor'];
        $pending = $state['pending'];
        $detail = $state['detail'];
        $matchedCount = $state['matchedCount'];
        $matchedMinor = $state['matchedMinor'];
        $sourceIds = $state['sourceIds'];

        // A cumulative balance is not a single entry: outside the exact range it
        // is unknown with its own reason, never an amount error.
        $bookOutOfRange = $bookMinor !== null && abs($bookMinor) > self::MAX_MINOR;
        $bookForCompare = $bookOutOfRange ? null : $bookMinor;
        $ledgerOnlyTotal = $state['ledgerOnlyMinor'];
        $totalsOutOfRange = abs($state['statementOnlyMinor']) > self::MAX_MINOR
            || ($ledgerOnlyTotal !== null && abs($ledgerOnlyTotal) > self::MAX_MINOR);
        $bounded = $state['truncated'] || $totalsOutOfRange;
        $statementIn = [
            'account_id' => (string)$bankAccountId, 'currency' => $currency, 'precision' => $precision,
            'cutoff' => $cutoff, 'statementPeriod' => $evidence['statementPeriod'],
            'ledgerBalance' => $evidence['ledgerBalance'],
            'availableBalance' => $evidence['availableBalance'] ?? null,
        ];
        $bookIn = static fn (?int $balance): array => [
            'account_id' => (string)$bankAccountId, 'currency' => $currency, 'precision' => $precision,
            'cutoff' => $cutoff, 'balance_minor' => $balance,
        ];
        $differenceOverflow = false;
        try {
            $result = StatementBalanceDiagnostic::compare($statementIn, $bookIn($bookForCompare), $bounded ? [] : $pending);
        } catch (DomainException $e) {
            // An invalid statement amount itself is invalid input.
            foreach (['ledgerBalance', 'availableBalance'] as $key) {
                $given = $evidence[$key]['amount_minor'] ?? null;
                if (!is_int($given) && $given !== null || is_int($given) && abs($given) > self::MAX_MINOR) {
                    throw $e;
                }
            }
            if ($e->getMessage() !== 'invalid_statement_amount') {
                throw $e;
            }
            // Individually valid amounts whose difference or pending arithmetic
            // leaves the exact range (with or without a checkpoint): bounded
            // unknown, never a 422. No difference arithmetic is retried.
            $statementMinor = $evidence['ledgerBalance']['amount_minor'] ?? null;
            $differenceOverflow = true;
            $result = StatementBalanceDiagnostic::compare($statementIn,
                $bookIn($bookForCompare !== null && is_int($statementMinor) ? $statementMinor : $bookForCompare), []);
            $result['ledger_balance_minor'] = $bookForCompare;
            $result['difference_minor'] = null;
        }
        if ($bookOutOfRange) {
            $result['unknown_reasons'][] = 'book_balance_out_of_range';
        } elseif ($bookMinor === null) {
            $result['unknown_reasons'][] = 'mixed_currency_postings';
        }
        if ($periodFrom === null) {
            // The ledger-only total was never evaluated without a period start.
            $result['pending_ledger_only_minor'] = null;
        }
        if ($bounded || $differenceOverflow) {
            // Never present a complete difference computed from a bounded list:
            // the capped detail is not summed; SQL totals are exposed only when
            // they are within the safe exact bound, otherwise they are unknown.
            $result['status'] = StatementBalanceDiagnostic::STATUS_UNKNOWN;
            $result['unresolved_difference_minor'] = null;
            $safe = static fn (?int $v): ?int => $v !== null && abs($v) <= self::MAX_MINOR ? $v : null;
            $result['pending_statement_only_minor'] = $safe($state['statementOnlyMinor']);
            $result['pending_ledger_only_minor'] = $safe($ledgerOnlyTotal);
            if ($state['truncated']) {
                $result['unknown_reasons'][] = 'pending_evidence_truncated';
            }
            if ($totalsOutOfRange) {
                $result['unknown_reasons'][] = 'pending_totals_out_of_range';
            }
            if ($differenceOverflow && !$bounded) {
                $result['unknown_reasons'][] = 'difference_out_of_range';
            }
        }
        $itemSource = $bounded || $differenceOverflow ? $pending : $result['pending'];

        $sources = [];
        foreach (array_keys($sourceIds) as $sourceId) {
            $source = $this->findSource($spaceId, (string)$sourceId, $bankAccountId);
            if ($source !== null) {
                $available = $this->evidenceVerified($spaceId, $source);
                $sources[] = ['sourceId' => (string)$source['source_id'],
                    'sha256' => $available ? (string)$source['sha256'] : null,
                    'evidenceStatus' => $available ? 'available' : 'unavailable'];
            }
        }
        $items = [];
        foreach ($itemSource as $item) {
            $meta = $detail[$item['id']];
            $items[] = ['id' => $item['id'], 'amountMinor' => $item['amount_minor'], 'side' => $item['side'],
                'transferId' => $item['transfer_id'] ?? null, 'kind' => $meta['kind'], 'date' => $meta['date'],
                'bankTransactionId' => $meta['bankTransactionId'], 'journalId' => $meta['journalId'],
                'status' => 'pending'];
        }
        return [
            'accountId' => $bankAccountId,
            'currency' => $result['currency'],
            'currencyPrecision' => $result['precision'],
            'cutoff' => $result['cutoff'],
            'status' => $result['status'],
            'unknownReasons' => $result['unknown_reasons'],
            'statementBalanceMinor' => $result['statement_balance_minor'],
            'statementBalanceDate' => $result['statement_balance_date'],
            'statementPeriod' => $result['statement_period'],
            'ledgerBalanceMinor' => $result['ledger_balance_minor'],
            'ledgerEffectiveDate' => $result['ledger_effective_date'],
            'differenceMinor' => $result['difference_minor'],
            'pendingStatementOnlyMinor' => $result['pending_statement_only_minor'],
            'pendingLedgerOnlyMinor' => $result['pending_ledger_only_minor'],
            'unresolvedDifferenceMinor' => $result['unresolved_difference_minor'],
            'pending' => $items,
            'matched' => ['count' => $matchedCount, 'amountMinor' => $matchedMinor],
            'sources' => $sources,
            'statementEvidence' => ['kind' => $kind, 'sha256' => $evidenceHash],
            'certified' => false,
            'periodClosed' => false,
            'adjustment' => null,
            'readOnly' => true,
        ];
    }

    /** Cheap change detector for the rows the statement diagnostic reads. */
    private function statementReadFingerprint(int $spaceId, int $bankAccountId, bool $historyFirst = true): string {
        // The append-only release history brackets the diagnostic's reads: it is read
        // FIRST in the initial fingerprint and LAST in the final one. A release (and
        // any rematch) that commits between the two history reads is therefore
        // always visible as a changed history count, so mixed reads force a retry.
        // A release followed by a rematch can leave every other aggregate unchanged
        // (the same journal reused), so the history is part of the fingerprint.
        $released = $historyFirst ? $this->releaseHistoryRow($spaceId, $bankAccountId) : null;
        $b = $this->db->getQueryBuilder();
        $b->selectAlias($b->createFunction('COUNT(*)'), 'n')
            ->selectAlias($b->createFunction('SUM(id)'), 'ids')
            ->selectAlias($b->createFunction('SUM(matched_journal_id)'), 'mj')
            ->from('lfb_transactions')
            ->where($b->expr()->eq('space_id', $b->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($b->expr()->eq('bank_account_id', $b->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)));
        $bank = $b->executeQuery()->fetchAssociative();
        $p = $this->db->getQueryBuilder();
        $p->selectAlias($p->createFunction('COUNT(*)'), 'n')
            ->selectAlias($p->createFunction('MAX(id)'), 'last')
            ->from('lf_postings')
            ->where($p->expr()->eq('space_id', $p->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($p->expr()->eq('account_id', $p->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)));
        $post = $p->executeQuery()->fetchAssociative();
        if ($released === null) {
            $released = $this->releaseHistoryRow($spaceId, $bankAccountId);
        }
        return implode('|', [(int)$bank['n'], (int)$bank['ids'], (int)$bank['mj'], (int)$post['n'], (int)$post['last'],
            (int)$released['n'], (int)$released['last']]);
    }

    /** @return array<string,mixed> */
    private function releaseHistoryRow(int $spaceId, int $bankAccountId): array {
        $r = $this->db->getQueryBuilder();
        $r->selectAlias($r->createFunction('COUNT(*)'), 'n')
            ->selectAlias($r->createFunction('MAX(r.id)'), 'last')
            ->from('lfb_match_releases', 'r')
            ->innerJoin('r', 'lfb_transactions', 't', 't.id = r.transaction_id AND t.space_id = r.space_id')
            ->where($r->expr()->eq('r.space_id', $r->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($r->expr()->eq('t.bank_account_id', $r->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)));
        return $r->executeQuery()->fetchAssociative();
    }

    /**
     * Read-only ledger balance and pending evidence of one bank account.
     * Totals come from SQL aggregates over the full set; only bounded detail
     * rows are materialized. A bank row counts as matched only when its journal
     * is posted and effective on or before the cutoff; a journal counts as
     * matched only when its bank row is booked on or before the cutoff.
     *
     * @return array<string,mixed>
     */
    private function statementLedgerState(int $spaceId, int $bankAccountId, string $cutoff,
        string $currency, ?string $periodFrom, ?array $ofxRows = null): array {
        $cap = 500;
        $int = IQueryBuilder::PARAM_INT;
        $q = $this->db->getQueryBuilder();
        $q->selectAlias($q->createFunction('SUM(p.amount_minor)'), 'balance_minor')
            ->selectAlias($q->createFunction('COUNT(*)'), 'rows_total')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, $int)))
            ->andWhere($q->expr()->eq('j.space_id', $q->createNamedParameter($spaceId, $int)))
            ->andWhere($q->expr()->eq('p.account_id', $q->createNamedParameter($bankAccountId, $int)))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($cutoff)));
        $total = $q->executeQuery()->fetchAssociative();
        $q->andWhere($q->expr()->eq('p.currency', $q->createNamedParameter($currency)));
        $same = $q->executeQuery()->fetchAssociative();
        $bookMinor = (int)$total['rows_total'] === (int)$same['rows_total'] ? (int)($same['balance_minor'] ?? 0) : null;

        $bankBase = function () use ($spaceId, $bankAccountId, $cutoff, $periodFrom, $int): IQueryBuilder {
            $t = $this->db->getQueryBuilder();
            $t->from('lfb_transactions', 't')
                ->leftJoin('t', 'lf_journals', 'mj', 'mj.id = t.matched_journal_id AND mj.space_id = t.space_id')
                ->where($t->expr()->eq('t.space_id', $t->createNamedParameter($spaceId, $int)))
                ->andWhere($t->expr()->eq('t.bank_account_id', $t->createNamedParameter($bankAccountId, $int)))
                ->andWhere($t->expr()->lte('t.booking_date', $t->createNamedParameter($cutoff)));
            // One coverage window for both sides: with a known period start,
            // stored bank evidence before it is excluded like ledger-only
            // journals, so pre-period items cannot offset in-period differences.
            if ($periodFrom !== null) {
                $t->andWhere($t->expr()->gte('t.booking_date', $t->createNamedParameter($periodFrom)));
            }
            return $t;
        };
        // Matched: status matched AND journal posted AND effective by the cutoff.
        $matched = $bankBase();
        $matched->selectAlias($matched->createFunction('COUNT(*)'), 'n')
            ->selectAlias($matched->createFunction('SUM(t.amount_minor)'), 'sum_minor')
            ->andWhere($matched->expr()->eq('t.status', $matched->createNamedParameter('matched')))
            ->andWhere($matched->expr()->eq('mj.status', $matched->createNamedParameter('posted')))
            ->andWhere($matched->expr()->lte('mj.effective_on', $matched->createNamedParameter($cutoff)));
        $notMatched = static function (IQueryBuilder $t) use ($cutoff): void {
            $t->andWhere($t->expr()->orX(
                $t->expr()->neq('t.status', $t->createNamedParameter('matched')),
                $t->expr()->isNull('mj.id'),
                $t->expr()->neq('mj.status', $t->createNamedParameter('posted')),
                $t->expr()->gt('mj.effective_on', $t->createNamedParameter($cutoff)),
            ));
        };
        $ofxIds = $ofxRows === null ? null : array_map(static fn (array $r): string => (string)$r['id'], $ofxRows);
        $pending = [];
        $detail = [];
        $statementOnlyCount = 0;
        $statementOnlyMinor = 0;
        $rowList = [];
        // OFX mode: stored matched rows that the submitted file itself covers.
        $eligibleIds = [];
        if ($ofxRows !== null) {
            // Submitted OFX evidence: the statement side is the file's own
            // movements in [period start, cutoff], deduplicated against stored
            // rows by external id AND amount. Stored rows absent from the file
            // are not statement evidence. Nothing is written.
            $stored = [];
            $claimed = [];
            foreach (array_chunk($ofxIds, 100) as $chunk) {
                $sq = $this->db->getQueryBuilder();
                $sq->select('t.id', 't.external_id', 't.amount_minor', 't.booking_date', 't.status',
                    'mj.status AS mj_status', 'mj.effective_on AS mj_effective', 't.matched_journal_id')
                    ->from('lfb_transactions', 't')
                    ->leftJoin('t', 'lf_journals', 'mj', 'mj.id = t.matched_journal_id AND mj.space_id = t.space_id')
                    ->where($sq->expr()->eq('t.space_id', $sq->createNamedParameter($spaceId, $int)))
                    ->andWhere($sq->expr()->eq('t.bank_account_id', $sq->createNamedParameter($bankAccountId, $int)))
                    ->andWhere($sq->expr()->in('t.external_id', $sq->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
                // The database's own equality rule per requested spelling (as
                // existingStatementRows does): key by the requested id.
                foreach ($chunk as $index => $requested) {
                    $sq->selectAlias($sq->createFunction('CASE WHEN t.external_id = '
                        . $sq->createNamedParameter($requested) . ' THEN 1 ELSE 0 END'), 'matches_' . $index);
                }
                foreach ($sq->executeQuery()->fetchAllAssociative() as $row) {
                    foreach ($chunk as $index => $requested) {
                        if ((int)$row['matches_' . $index] === 1) {
                            $stored[$requested] = $row;
                        }
                    }
                }
            }
            foreach ($ofxRows as $o) {
                if ($o['date'] > $cutoff || ($periodFrom !== null && $o['date'] < $periodFrom)) {
                    continue;
                }
                $s = $stored[$o['id']] ?? null;
                // A stored row can be linked to only one submitted movement:
                // case-variant ids resolving to the same row on a
                // case-insensitive database must not claim it twice.
                if ($s !== null && isset($claimed[(int)$s['id']])) {
                    $s = null;
                }
                $same = $s !== null && (int)$s['amount_minor'] === (int)$o['amount_minor'];
                if ($same) {
                    $claimed[(int)$s['id']] = true;
                }
                // Same cutoff rule as the matched query and the ledger join.
                if ($same && $s['status'] === 'matched' && $s['mj_status'] === 'posted'
                    && (string)$s['mj_effective'] <= $cutoff && (string)$s['booking_date'] <= $cutoff
                    && ($periodFrom === null || (string)$s['booking_date'] >= $periodFrom)) {
                    $eligibleIds[] = (int)$s['id'];
                    continue;
                }
                $statementOnlyCount++;
                $statementOnlyMinor += (int)$o['amount_minor'];
                $id = $same ? 'bank:' . (int)$s['id'] : 'ofx:' . $o['id'];
                $linked = $same && $s['status'] === 'matched' && $s['matched_journal_id'] !== null;
                if (count($rowList) <= $cap) {
                    $rowList[] = ['id' => $id, 'amount_minor' => (int)$o['amount_minor'],
                        'kind' => $linked ? 'bank_transaction_date_mismatch'
                            : ($same ? 'bank_transaction' : 'statement_movement'),
                        'date' => (string)$o['date'], 'bank' => $same ? (int)$s['id'] : null,
                        'journal' => $linked ? (int)$s['matched_journal_id'] : null];
                }
            }
            foreach ($rowList as $r) {
                $pending[] = ['id' => $r['id'], 'account_id' => (string)$bankAccountId,
                    'amount_minor' => $r['amount_minor'], 'side' => StatementBalanceDiagnostic::SIDE_STATEMENT_ONLY];
                $detail[$r['id']] = ['kind' => $r['kind'], 'date' => $r['date'],
                    'bankTransactionId' => $r['bank'], 'journalId' => $r['journal']];
            }
        }
        if ($ofxRows !== null) {
            $matched->andWhere($matched->expr()->in('t.id',
                $matched->createNamedParameter($eligibleIds === [] ? [0] : $eligibleIds, IQueryBuilder::PARAM_INT_ARRAY)));
        }
        $m = $matched->executeQuery()->fetchAssociative();
        $agg = $bankBase();
        $agg->selectAlias($agg->createFunction('COUNT(*)'), 'n')
            ->selectAlias($agg->createFunction('SUM(t.amount_minor)'), 'sum_minor');
        $notMatched($agg);
        $rows = $bankBase();
        $rows->select('t.id', 't.booking_date', 't.amount_minor', 't.status', 't.matched_journal_id')
            ->orderBy('t.id', 'ASC')->setMaxResults($cap + 1);
        $notMatched($rows);
        $sqlRows = [];
        if ($ofxRows === null) {
            $bankAgg = $agg->executeQuery()->fetchAssociative();
            $statementOnlyCount = (int)$bankAgg['n'];
            $statementOnlyMinor = (int)($bankAgg['sum_minor'] ?? 0);
            $sqlRows = $rows->executeQuery()->fetchAllAssociative();
        }
        foreach ($sqlRows as $row) {
            $id = 'bank:' . (int)$row['id'];
            $mismatch = $row['status'] === 'matched';
            $pending[] = ['id' => $id, 'account_id' => (string)$bankAccountId,
                'amount_minor' => (int)$row['amount_minor'], 'side' => StatementBalanceDiagnostic::SIDE_STATEMENT_ONLY];
            $detail[$id] = ['kind' => $mismatch ? 'bank_transaction_date_mismatch' : 'bank_transaction',
                'date' => (string)$row['booking_date'], 'bankTransactionId' => (int)$row['id'],
                'journalId' => $mismatch && $row['matched_journal_id'] !== null ? (int)$row['matched_journal_id'] : null];
        }

        $src = $bankBase();
        $src->selectDistinct('t.source_id')->andWhere($src->expr()->isNotNull('t.source_id'))
            ->orderBy('t.source_id', 'ASC')->setMaxResults(20);
        $sourceIds = [];
        foreach ($src->executeQuery()->fetchAllAssociative() as $row) {
            $sourceIds[(string)$row['source_id']] = true;
        }

        // Ledger-only: journals in the period whose bank row is absent or booked
        // after the cutoff. Legs of one journal on this account net together.
        $ledgerOnlyCount = 0;
        // Without a statement period start the ledger-only total is not
        // evaluated at all: it stays null (unknown), never zero.
        $ledgerOnlyMinor = null;
        if ($periodFrom !== null) {
            $ledgerOnlyMinor = 0;
            // Per journal: net on this account minus the amount covered by its
            // matched bank row (at most one row per account claims a journal), so uncovered
            // legs of a partly matched journal remain ledger-only evidence.
            $coveredExpr = 'SUM(p.amount_minor) - COALESCE(MAX(t.amount_minor), 0)';
            $ledgerBase = function () use ($spaceId, $bankAccountId, $cutoff, $currency, $periodFrom, $int,
                $coveredExpr, $ofxRows, $eligibleIds): IQueryBuilder {
                $lq = $this->db->getQueryBuilder();
                // OFX mode: only matches the submitted file covers reduce ledger-only.
                $ofxJoin = $ofxRows === null ? '' : ' AND ' . $lq->expr()->in('t.id', $lq->createNamedParameter(
                    $eligibleIds === [] ? [0] : $eligibleIds, IQueryBuilder::PARAM_INT_ARRAY));
                $lq->select('p.journal_id', 'j.effective_on')
                    ->selectAlias($lq->createFunction($coveredExpr), 'net_minor')
                    ->selectAlias($lq->createFunction('COUNT(*)'), 'legs')
                    ->from('lf_postings', 'p')
                    ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id')
                    ->leftJoin('p', 'lfb_transactions', 't', 't.matched_journal_id = p.journal_id'
                        . ' AND t.space_id = p.space_id AND t.bank_account_id = p.account_id'
                        . ' AND t.booking_date <= ' . $lq->createNamedParameter($cutoff)
                        . ' AND t.booking_date >= ' . $lq->createNamedParameter($periodFrom) . $ofxJoin)
                    ->where($lq->expr()->eq('p.space_id', $lq->createNamedParameter($spaceId, $int)))
                    ->andWhere($lq->expr()->eq('j.space_id', $lq->createNamedParameter($spaceId, $int)))
                    ->andWhere($lq->expr()->eq('p.account_id', $lq->createNamedParameter($bankAccountId, $int)))
                    ->andWhere($lq->expr()->eq('p.currency', $lq->createNamedParameter($currency)))
                    ->andWhere($lq->expr()->gte('j.effective_on', $lq->createNamedParameter($periodFrom)))
                    ->andWhere($lq->expr()->eq('j.status', $lq->createNamedParameter('posted')))
                    ->andWhere($lq->expr()->lte('j.effective_on', $lq->createNamedParameter($cutoff)))
                    ->groupBy('p.journal_id', 'j.effective_on')
                    ->having($lq->expr()->neq($lq->createFunction($coveredExpr),
                        $lq->createNamedParameter(0, $int)));
                return $lq;
            };
            $sub = $ledgerBase();
            $outer = $this->db->getQueryBuilder();
            $outer->selectAlias($outer->createFunction('COUNT(*)'), 'n')
                ->selectAlias($outer->createFunction('SUM(s.net_minor)'), 'sum_minor')
                ->from($outer->createFunction('(' . $sub->getSQL() . ')'), 's')
                ->setParameters($sub->getParameters(), $sub->getParameterTypes());
            $ledgerAgg = $outer->executeQuery()->fetchAssociative();
            $ledgerOnlyCount = (int)$ledgerAgg['n'];
            $ledgerOnlyMinor = (int)($ledgerAgg['sum_minor'] ?? 0);

            $lq = $ledgerBase();
            $lq->orderBy('p.journal_id', 'ASC')->setMaxResults($cap + 1);
            foreach ($lq->executeQuery()->fetchAllAssociative() as $row) {
                $id = 'journal:' . (int)$row['journal_id'];
                $pending[] = ['id' => $id, 'account_id' => (string)$bankAccountId,
                    'amount_minor' => (int)$row['net_minor'],
                    'side' => StatementBalanceDiagnostic::SIDE_LEDGER_ONLY,
                    'transfer_id' => (int)$row['legs'] > 1 ? $id : null];
                $detail[$id] = ['kind' => 'journal', 'date' => (string)$row['effective_on'],
                    'bankTransactionId' => null, 'journalId' => (int)$row['journal_id']];
            }
        }

        $truncated = $statementOnlyCount + $ledgerOnlyCount > $cap;
        if ($truncated) {
            $pending = array_slice($pending, 0, $cap);
        }
        return [
            'bookMinor' => $bookMinor, 'pending' => $pending, 'detail' => $detail,
            'matchedCount' => (int)$m['n'], 'matchedMinor' => (int)($m['sum_minor'] ?? 0),
            'sourceIds' => $sourceIds, 'truncated' => $truncated,
            'statementOnlyMinor' => $statementOnlyMinor, 'ledgerOnlyMinor' => $ledgerOnlyMinor,
        ];
    }

    /** @return array<string,mixed> */
    /**
     * $historicalInactive (import only): the movement's bank account may be inactive (archived at the
     * source) when it is matched to its own imported historical cash journal.
     */
    public function match(int $spaceId, int $transactionId, int $journalId, bool $idempotent = false,
        bool $historicalInactive = false): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.reconcile');
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'bank_account_id', 'amount_minor', 'status', 'matched_journal_id')
                ->from('lfb_transactions')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)));
            $transaction = $q->executeQuery()->fetchAssociative();
            if (!$transaction) {
                throw new DomainException('bank_transaction_not_found');
            }
            if ($idempotent && $transaction['status'] === 'matched'
                && (int)$transaction['matched_journal_id'] === $journalId) {
                // Exact replay (reconciliation origin): the original match, no second claim or audit.
                $this->db->commit();
                return ['id' => $transactionId, 'status' => 'matched', 'journalId' => $journalId,
                    'replayed' => true];
            }
            if ($idempotent && $journalId > 0) {
                // Still pending, or already rematched to ANOTHER journal: the release history of
                // this exact transaction and journal decides whether this is a replayed release.
                $rq = $this->db->getQueryBuilder();
                $rq->select('id')->from('lfb_match_releases')
                    ->where($rq->expr()->eq('space_id', $rq->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($rq->expr()->eq('transaction_id', $rq->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($rq->expr()->eq('journal_id', $rq->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                    ->setMaxResults(1);
                if ($rq->executeQuery()->fetchOne() !== false) {
                    // The operator released this exact match: a replay must not reverse that decision
                    // nor touch a newer match of the same movement.
                    $this->db->commit();
                    return ['id' => $transactionId, 'status' => (string)$transaction['status'], 'journalId' => $journalId,
                        'replayed' => true, 'released' => true];
                }
            }
            if ($transaction['status'] !== 'pending') {
                throw new DomainException('bank_transaction_matched');
            }
            if ($journalId < 1) {
                throw new DomainException('journal_posting_not_found');
            }
            $this->finance->journalContainsBankPosting(
                $spaceId, self::MODULE, (int)$transaction['bank_account_id'],
                $journalId, (int)$transaction['amount_minor'], $historicalInactive,
            );
            $this->finance->claimJournal($spaceId, self::MODULE, $journalId,
                'bank:' . $transactionId, (int)$transaction['bank_account_id']);
            $q = $this->db->getQueryBuilder();
            $count = $q->update('lfb_transactions')
                ->set('status', $q->createNamedParameter('matched'))
                ->set('matched_journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('pending')))
                ->executeStatement();
            if ($count !== 1) {
                throw new DomainException('bank_transaction_matched');
            }
            $this->audit($spaceId, $transactionId, 'bank_transaction.matched');
            $this->db->commit();
            return ['id' => $transactionId, 'status' => 'matched', 'journalId' => $journalId];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('journal_already_matched', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Undo an incorrect match: release only this transaction's journal claim.
     *
     * @return array<string,mixed>
     */
    public function releaseMatch(int $spaceId, int $transactionId, string $reason, ?int $expectedJournalId = null): array {
        return (new BankMatchReleaseService($this->finance, $this->db, $this->session))
            ->release($spaceId, $transactionId, $reason, $expectedJournalId);
    }

    /** @return array<int,array{id:string,date:string,amount_minor:int,description:string}> */
    private static function parse(string $csv, int $precision = 2): array {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new DomainException('invalid_csv');
        }
        try {
            fwrite($stream, $csv);
            rewind($stream);
            $header = fgetcsv($stream, 0, ',', '"', '\\');
            if (!is_array($header)) {
                throw new DomainException('invalid_csv_header');
            }
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0] ?? '');
            $rawHeader = preg_replace('/^\xEF\xBB\xBF/', '', substr($csv, 0, (int)ftell($stream)));
            if ($header !== ['id', 'date', 'amount', 'description'] || self::malformedQuotedField($rawHeader)) {
                throw new DomainException('invalid_csv_header');
            }
            $rows = [];
            $ids = [];
            $start = ftell($stream);
            while (($record = fgetcsv($stream, 0, ',', '"', '\\')) !== false) {
                $end = ftell($stream);
                $raw = substr($csv, (int)$start, (int)$end - (int)$start);
                $start = $end;
                if ($record === [null]) {
                    continue;
                }
                try {
                    if (self::malformedQuotedField($raw)) {
                        throw new DomainException('invalid_csv_row');
                    }
                    if (count($rows) >= 500 || count($record) !== 4) {
                        throw new DomainException('invalid_csv_row');
                    }
                    [$id, $date, $amount, $description] = $record;
                    $id = trim($id);
                    $description = trim($description);
                    self::date($date);
                    if (!preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $id)
                        || $description === '' || mb_strlen($description) > 255
                        || str_contains($description, "\0")
                        || isset($ids[$id])) {
                        throw new DomainException('invalid_csv_row');
                    }
                    $minor = self::minor($amount, $precision);
                    $ids[$id] = true;
                    $rows[] = ['id' => $id, 'date' => $date, 'amount_minor' => $minor, 'description' => $description];
                } catch (DomainException $e) {
                    throw new StatementParseException($e, count($rows) + 1);
                }
            }
            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Reject unterminated quoted fields and non-whitespace after a closing
     * quote. Preserve the doubled quotes, escapes and multiline fields
     * supported by fgetcsv.
     */
    private static function malformedQuotedField(string $raw): bool {
        $inQuote = false;
        $afterQuote = false;
        $fieldStart = true;
        $length = strlen($raw);
        for ($i = 0; $i < $length; ++$i) {
            $char = $raw[$i];
            if ($inQuote) {
                if ($char === '\\' && $i + 1 < $length) {
                    ++$i;
                } elseif ($char === '"') {
                    if ($i + 1 < $length && $raw[$i + 1] === '"') {
                        ++$i;
                    } else {
                        $inQuote = false;
                        $afterQuote = true;
                    }
                }
                continue;
            }
            $whitespace = str_contains(" \t\n\v\f\r", $char);
            if ($afterQuote) {
                if ($char === ',') {
                    $afterQuote = false;
                    $fieldStart = true;
                } elseif (!$whitespace) {
                    return true;
                }
                continue;
            }
            if ($char === '"' && $fieldStart) {
                $inQuote = true;
                $fieldStart = false;
            } elseif ($char === ',') {
                $fieldStart = true;
            } elseif (!$whitespace) {
                // fgetcsv skips isspace() bytes before an opening quote.
                $fieldStart = false;
            }
        }
        return $inQuote;
    }

    private static function minor(string $amount, int $precision = 2): int {
        $fraction = $precision > 0 ? '(?:\.(\d{1,' . $precision . '}))?' : '';
        if (!preg_match('/^(-?)(\d{1,13})' . $fraction . '$/', trim($amount), $match)) {
            throw new DomainException('invalid_csv_amount');
        }
        $minor = (int)$match[2] * (10 ** $precision)
            + (int)str_pad($match[3] ?? '', $precision, '0');
        if ($match[1] === '-') {
            $minor = -$minor;
        }
        if ($minor === 0 || abs($minor) > self::MAX_MINOR) {
            throw new DomainException('invalid_csv_amount');
        }
        return $minor;
    }

    private static function date(string $value): void {
        if (str_contains($value, "\0")) {
            throw new DomainException('invalid_date');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
    }

    /** @param array<string,string|int|null> $values */
    private function insert(string $table, array $values): void {
        $q = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $name => $value) {
            $params[$name] = $q->createNamedParameter($value,
                is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
        }
        $q->insert($table)->values($params)->executeStatement();
    }

    private function audit(int $spaceId, int $transactionId, string $action): void {
        $this->insert('lfb_audit', [
            'space_id' => $spaceId, 'transaction_id' => $transactionId,
            'actor_uid' => $this->uid(), 'action' => $action, 'occurred_at' => time(),
        ]);
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
