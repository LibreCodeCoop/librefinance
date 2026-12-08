<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Dimensions\DimensionHierarchy;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Organizational financial dimensions (project, cost center, department,
 * funding source, purpose, ...). Distinct from the chart of accounts and from
 * categories. Definitions grant no access: every operation reuses the existing
 * categories.read / categories.use / categories.manage workspace capabilities.
 *
 * Values are never deleted; archiving keeps them resolvable so facts that
 * already reference a stable value ID stay valid. Labels are display text only.
 * Allocations of immutable postings to dimension values are persisted by
 * LedgerService inside the posting transaction (lf_posting_allocations); this
 * service validates a value for allocation and serves the authorized read and
 * drill-down views. Allocation grants no access and no balance: reads reuse
 * the ledger.read capability and never depend on dimension membership.
 */
final class DimensionService {
    public function __construct(private IDBConnection $db, private AccessService $access,
        private WriteService $write) {}

    public function createDefinition(int $spaceId, string $code, string $label): array {
        $this->access->requireFinancialCapability($spaceId, 'categories.manage');
        self::rejectNul($code, $label);
        $code = trim($code);
        $label = trim($label);
        // Validate with the pure contract (code syntax, label bounds).
        $this->candidate(DimensionHierarchy::fromValues((string)$spaceId, 'definition', []),
            $code, $label, null, null, null);
        $now = time();
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->insert('lf_dim_defs')->values([
                'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'code' => $q->createNamedParameter($code),
                'code_key' => $q->createNamedParameter(strtolower($code)),
                'label' => $q->createNamedParameter($label),
                'status' => $q->createNamedParameter(DimensionHierarchy::STATUS_ACTIVE),
                'revision' => $q->createNamedParameter(1, IQueryBuilder::PARAM_INT),
                'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            $id = (int)$this->db->lastInsertId('*PREFIX*lf_dim_defs');
            // Recheck after the write: a revoked grant rolls the insert back.
            $this->access->requireFinancialCapability($spaceId, 'categories.manage');
            $this->audit($spaceId, 'dimension.definition.created', 'dimension_definition', $id);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            // A revoked caller must get the access error, not a state-dependent conflict.
            $this->access->requireFinancialCapability($spaceId, 'categories.manage');
            if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('dimension_code_conflict', previous: $e);
            }
            throw $e;
        }
        return ['id' => (string)$id, 'code' => $code, 'label' => $label, 'status' => 'active', 'revision' => 1];
    }

    /** Bounded, keyset-paginated definition lookup (max 50). */
    public function listDefinitions(int $spaceId, int $afterId = 0): array {
        if ($afterId < 0) { throw new DomainException('invalid_cursor'); }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'label', 'status', 'revision')->from('lf_dim_defs')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(51);
        // Inside a transaction Nextcloud reads from the primary, so a client rereading the definition
        // revision after archiving values never receives a stale replica revision.
        $this->db->beginTransaction();
        try {
            // Recheck on the primary so a membership revoked meanwhile cannot read via a lagging replica.
            $this->access->requireFinancialCapability($spaceId, 'categories.read');
            $rows = $q->executeQuery()->fetchAllAssociative();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->requireFreshReadCapability($spaceId, 'categories.read');
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['id' => (string)$row['id'], 'code' => $row['code'], 'label' => $row['label'],
                'status' => $row['status'], 'revision' => (int)$row['revision']];
        }
        return ['definitions' => $out, 'nextAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    public function createValue(int $spaceId, int $definitionId, string $code, string $label,
        ?int $parentId = null, ?string $effectiveFrom = null, ?string $effectiveTo = null): array {
        $this->access->requireFinancialCapability($spaceId, 'categories.manage');
        self::rejectNul($code, $label);
        $this->db->beginTransaction();
        try {
            // The write comes first so no read snapshot is opened before it (SQLite BUSY_SNAPSHOT);
            // the recheck then rolls the write back if the grant was revoked meanwhile.
            $this->lockDefinition($spaceId, $definitionId, true);
            $this->access->requireFinancialCapability($spaceId, 'categories.manage');
            $tree = $this->loadTree($spaceId, $definitionId);
            $parent = $parentId === null ? null : (string)$parentId;
            if ($parent !== null && $tree->has($parent) && !$tree->isSelectable($parent)) {
                throw new DomainException('dimension_parent_archived');
            }
            $code = trim($code);
            $label = trim($label);
            $this->candidate($tree, $code, $label, $parent, $effectiveFrom, $effectiveTo);
            $now = time();
            $q = $this->db->getQueryBuilder();
            $q->insert('lf_dim_values')->values([
                'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'definition_id' => $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT),
                'parent_id' => $q->createNamedParameter($parentId, IQueryBuilder::PARAM_INT),
                'code' => $q->createNamedParameter($code),
                'code_key' => $q->createNamedParameter(strtolower($code)),
                'label' => $q->createNamedParameter($label),
                'status' => $q->createNamedParameter(DimensionHierarchy::STATUS_ACTIVE),
                'revision' => $q->createNamedParameter(1, IQueryBuilder::PARAM_INT),
                'effective_from' => $q->createNamedParameter($effectiveFrom),
                'effective_to' => $q->createNamedParameter($effectiveTo),
                'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            $id = (int)$this->db->lastInsertId('*PREFIX*lf_dim_values');
            $this->audit($spaceId, 'dimension.value.created', 'dimension_value', $id);
            $this->db->commit();
            return ['id' => (string)$id, 'definitionId' => (string)$definitionId, 'code' => $code, 'label' => $label,
                'parentId' => $parent, 'status' => 'active', 'revision' => 1,
                'effectiveFrom' => $effectiveFrom, 'effectiveTo' => $effectiveTo];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->access->requireFinancialCapability($spaceId, 'categories.manage');
            if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('dimension_code_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /** Relabel and/or reparent a value; stable ID and code never change. */
    public function reviseValue(int $spaceId, int $valueId, string $label, ?int $parentId,
        int $expectedRevision, bool $keepParent = false): array {
        $this->access->requireFinancialCapability($spaceId, 'categories.manage');
        return $this->mutateValue($spaceId, $valueId, $expectedRevision, 'dimension.value.revised',
            static function (DimensionHierarchy $tree, string $id) use ($label, $parentId, $keepParent): DimensionHierarchy {
                // An omitted parentId keeps the current parent; only an explicit null moves to the top level.
                $parent = $keepParent ? $tree->get($id)['parentId']
                    : ($parentId === null ? null : (string)$parentId);
                if ($parent !== null && $tree->has($parent) && $tree->get($id)['parentId'] !== $parent
                    && !$tree->isSelectable($parent)) {
                    throw new DomainException('dimension_parent_archived');
                }
                self::rejectNul($label);
                return $tree->withRevision($id, trim($label), $parent);
            });
    }

    /** Archive or restore; the value is never deleted, so referenced facts stay resolvable. */
    public function setValueArchived(int $spaceId, int $valueId, bool $archived, int $expectedRevision): array {
        $this->access->requireFinancialCapability($spaceId, 'categories.manage');
        return $this->mutateValue($spaceId, $valueId, $expectedRevision,
            $archived ? 'dimension.value.archived' : 'dimension.value.restored',
            static fn(DimensionHierarchy $tree, string $id): DimensionHierarchy => $tree->withArchived($id, $archived));
    }

    /**
     * Archive or restore a definition. It is never deleted: its values stay resolvable for
     * referenced facts, but no value can be added or changed and new facts are rejected until
     * it is restored. The definition revision also advances on every value-tree write.
     */
    public function setDefinitionArchived(int $spaceId, int $definitionId, bool $archived,
        int $expectedRevision): array {
        $this->access->requireFinancialCapability($spaceId, 'categories.manage');
        // The column is a 32-bit integer: a larger expected revision can never match, so answer
        // like any other stale revision instead of letting the database reject the comparison.
        if ($expectedRevision < 0 || $expectedRevision > 2147483647) {
            throw new DomainException('dimension_stale_revision');
        }
        $status = $archived ? DimensionHierarchy::STATUS_ARCHIVED : DimensionHierarchy::STATUS_ACTIVE;
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->update('lf_dim_defs')
                ->set('status', $q->createNamedParameter($status))
                ->set('revision', $q->createFunction('revision + 1'))
                ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('revision', $q->createNamedParameter($expectedRevision, IQueryBuilder::PARAM_INT)));
            if ($q->executeStatement() !== 1) {
                throw new DomainException($this->definitionStatus($spaceId, $definitionId) === null
                    ? 'dimension_definition_not_found' : 'dimension_stale_revision');
            }
            // Recheck after the write: a revoked grant rolls the update back.
            $this->access->requireFinancialCapability($spaceId, 'categories.manage');
            $this->audit($spaceId, $archived ? 'dimension.definition.archived' : 'dimension.definition.restored',
                'dimension_definition', $definitionId);
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'code', 'label', 'status', 'revision')->from('lf_dim_defs')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)));
            $row = $q->executeQuery()->fetchAssociative();
            $this->db->commit();
            return ['id' => (string)$row['id'], 'code' => $row['code'], 'label' => $row['label'],
                'status' => $row['status'], 'revision' => (int)$row['revision']];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->access->requireFinancialCapability($spaceId, 'categories.manage');
            throw $e;
        }
    }

    /** Bounded keyset lookup of one definition's values; archived values included only on request. */
    public function listValues(int $spaceId, int $definitionId, int $afterId = 0,
        bool $includeArchived = false): array {
        if ($afterId < 0) { throw new DomainException('invalid_cursor'); }
        // A transaction routes every read to the primary, so the page and the ancestors used for
        // `selectable` come from the same committed state and never from a lagging replica.
        $this->db->beginTransaction();
        try {
            $this->access->requireFinancialCapability($spaceId, 'categories.read');
            $result = $this->readValuePage($spaceId, $definitionId, $afterId, $includeArchived);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->requireFreshReadCapability($spaceId, 'categories.read');
            throw $e;
        }
        $this->requireFreshReadCapability($spaceId, 'categories.read');
        return $result;
    }

    /**
     * Recheck on the primary after releasing the data snapshot. A repeated
     * read within the original SQLite WAL or repeatable-read transaction
     * cannot observe a grant revoked after that snapshot was established.
     */
    private function requireFreshReadCapability(int $spaceId, string $capability): void {
        $this->db->beginTransaction();
        try {
            $this->access->requireFinancialCapability($spaceId, $capability);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Cursor page (max 50) plus only the ancestors needed for `selectable`; the definition state
     * is compared around the reads, so work is bounded by the page and its ancestor chains.
     */
    private function readValuePage(int $spaceId, int $definitionId, int $afterId, bool $includeArchived): array {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $before = $this->definitionState($spaceId, $definitionId);
            if ($before === null) { throw new DomainException('dimension_definition_not_found'); }
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'code', 'label', 'parent_id', 'status', 'revision', 'effective_from', 'effective_to')
                ->from('lf_dim_values')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('definition_id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)));
            if (!$includeArchived) {
                $q->andWhere($q->expr()->neq('status', $q->createNamedParameter(DimensionHierarchy::STATUS_ARCHIVED)));
            }
            $q->orderBy('id', 'ASC')->setMaxResults(51);
            $rows = $q->executeQuery()->fetchAllAssociative();
            $more = count($rows) > 50;
            $rows = array_slice($rows, 0, 50);
            // Resolve ancestor chains level by level: [id => [parent_id, status]].
            $known = [];
            foreach ($rows as $r) { $known[(int)$r['id']] = [$r['parent_id'] === null ? null : (int)$r['parent_id'], $r['status']]; }
            $pending = [];
            foreach ($known as [$parent]) {
                if ($parent !== null && !isset($known[$parent])) { $pending[$parent] = true; }
            }
            for ($depth = 0; $pending !== [] && $depth <= DimensionHierarchy::MAX_VALUES; $depth++) {
                $next = [];
                foreach (array_chunk(array_keys($pending), 500) as $chunk) {
                    $a = $this->db->getQueryBuilder();
                    $a->select('id', 'parent_id', 'status')->from('lf_dim_values')
                        ->where($a->expr()->eq('space_id', $a->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                        ->andWhere($a->expr()->eq('definition_id', $a->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)))
                        ->andWhere($a->expr()->in('id', $a->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
                    foreach ($a->executeQuery()->fetchAllAssociative() as $r) {
                        $p = $r['parent_id'] === null ? null : (int)$r['parent_id'];
                        $known[(int)$r['id']] = [$p, $r['status']];
                        if ($p !== null && !isset($known[$p])) { $next[$p] = true; }
                    }
                }
                $pending = $next;
            }
            if ($this->definitionState($spaceId, $definitionId) !== $before) { continue; }
            $definitionActive = $before['status'] !== DimensionHierarchy::STATUS_ARCHIVED;
            $out = [];
            foreach ($rows as $r) {
                $selectable = $definitionActive;
                $cursor = (int)$r['id'];
                $guard = 0;
                while ($selectable && $cursor !== null && $guard++ <= DimensionHierarchy::MAX_VALUES) {
                    if (!isset($known[$cursor]) || $known[$cursor][1] === DimensionHierarchy::STATUS_ARCHIVED) {
                        $selectable = false;
                        break;
                    }
                    $cursor = $known[$cursor][0];
                }
                $out[] = ['id' => (string)$r['id'], 'code' => $r['code'], 'label' => $r['label'],
                    'parentId' => $r['parent_id'] === null ? null : (string)$r['parent_id'], 'status' => $r['status'],
                    'revision' => (int)$r['revision'], 'effectiveFrom' => $r['effective_from'],
                    'effectiveTo' => $r['effective_to'], 'selectable' => $selectable];
            }
            return ['values' => $out, 'nextAfterId' => $more ? (int)end($rows)['id'] : null];
        }
        throw new DomainException('dimension_stale_revision');
    }

    /**
     * Typed validation contract for postings, reports and migration. With
     * $forNewFact, an archived definition and an archived value or ancestor are rejected;
     * effectiveness is checked only when $onDate is supplied, so callers needing the
     * effective-date guarantee must pass the fact date. Without $forNewFact any
     * existing value in this scope resolves so historical facts stay valid.
     * Persists nothing; see resolveForAllocation() for the posting allocation contract.
     */
    public function resolveValue(int $spaceId, int $definitionId, int $valueId,
        bool $forNewFact = false, ?string $onDate = null): array {
        $capability = $forNewFact ? 'categories.use' : 'categories.read';
        // Always a primary read (also for historical lookups) so a value committed moments ago is
        // never missed on a lagging replica; archived values still resolve when not for a new fact.
        // The capability is enforced inside readTarget() before any dimension row is read, and
        // before the date is validated, so an unauthorized caller never sees a validation error.
        [$definitionStatus, $value, $chainSelectable] = $this->readTarget($spaceId, $definitionId, $valueId, $capability);
        if ($onDate !== null) {
            $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $onDate) === 1
                ? \DateTimeImmutable::createFromFormat('!Y-m-d', $onDate) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $onDate) {
                throw new DomainException('dimension_invalid_effective_date');
            }
        }
        if ($value === null) { throw new DomainException('dimension_value_not_found'); }
        if ($forNewFact) {
            if ($definitionStatus === DimensionHierarchy::STATUS_ARCHIVED) {
                throw new DomainException('dimension_definition_archived');
            }
            if (!$chainSelectable) { throw new DomainException('dimension_value_archived'); }
            if ($onDate !== null
                && (($value['effectiveFrom'] !== null && $onDate < $value['effectiveFrom'])
                    || ($value['effectiveTo'] !== null && $onDate > $value['effectiveTo']))) {
                throw new DomainException('dimension_value_not_effective');
            }
        }
        return $value + ['definitionId' => (string)$definitionId, 'selectable' => $definitionStatus !== DimensionHierarchy::STATUS_ARCHIVED
            && $chainSelectable];
    }

    /**
     * Validation contract used by LedgerService inside the posting transaction. The value is
     * resolved as a new fact on the posting date (categories.use, archived and effective-date
     * checks), then the immutable snapshot (definition code, value code, label, revision) and the
     * ancestor IDs (to reject a parent and its descendant in one split) are returned.
     *
     * @return array{definitionCode:string,valueCode:string,valueLabel:string,valueRevision:int,ancestorIds:list<int>}
     */
    public function resolveForAllocation(int $spaceId, int $definitionId, int $valueId, string $onDate): array {
        $value = $this->resolveValue($spaceId, $definitionId, $valueId, true, $onDate);
        $q = $this->db->getQueryBuilder();
        $q->select('code')->from('lf_dim_defs')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)));
        $definitionCode = $q->executeQuery()->fetchOne();
        if ($definitionCode === false) { throw new DomainException('dimension_definition_not_found'); }
        $ancestors = [];
        $cursor = $value['parentId'] === null ? null : (int)$value['parentId'];
        for ($depth = 0; $cursor !== null && $depth <= DimensionHierarchy::MAX_VALUES; $depth++) {
            if (isset($ancestors[$cursor])) { break; }
            $ancestors[$cursor] = true;
            $a = $this->db->getQueryBuilder();
            $a->select('parent_id')->from('lf_dim_values')
                ->where($a->expr()->eq('space_id', $a->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($a->expr()->eq('definition_id', $a->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($a->expr()->eq('id', $a->createNamedParameter($cursor, IQueryBuilder::PARAM_INT)));
            $parent = $a->executeQuery()->fetchOne();
            $cursor = ($parent === false || $parent === null) ? null : (int)$parent;
        }
        return ['definitionCode' => (string)$definitionCode, 'valueCode' => (string)$value['code'],
            'valueLabel' => (string)$value['label'], 'valueRevision' => (int)$value['revision'],
            'ancestorIds' => array_map('intval', array_keys($ancestors))];
    }

    /** Allocations of one posting (keyset page, max 50). Reuses ledger.read; no dimension-based access. */
    public function allocationsForPosting(int $spaceId, int $postingId, int $afterId = 0): array {
        return $this->readAllocations($spaceId, 'posting_id', $postingId, null, $afterId);
    }

    /** Allocations of every posting of one journal (keyset page, max 50). */
    public function allocationsForJournal(int $spaceId, int $journalId, int $afterId = 0): array {
        return $this->readAllocations($spaceId, 'journal_id', $journalId, null, $afterId);
    }

    /** Drill-down of the allocations of one dimension value (keyset page, max 50). */
    public function allocationsForValue(int $spaceId, int $definitionId, int $valueId, int $afterId = 0): array {
        return $this->readAllocations($spaceId, 'value_id', $valueId, $definitionId, $afterId);
    }

    /**
     * Snapshot rows are returned exactly as stored: later relabelling or archiving never alters them.
     * The capability is rechecked on the primary around the read so a revoked grant never reads.
     */
    private function readAllocations(int $spaceId, string $column, int $id, ?int $definitionId, int $afterId): array {
        if ($afterId < 0) { throw new DomainException('invalid_cursor'); }
        $this->db->beginTransaction();
        try {
            $this->access->requireFinancialCapability($spaceId, 'ledger.read');
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'journal_id', 'posting_id', 'definition_id', 'definition_code', 'value_id', 'value_code',
                'value_label', 'value_revision', 'amount_minor', 'reversal_of_id', 'created_at')
                ->from('lf_posting_allocations')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq($column, $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
                ->orderBy('id', 'ASC')->setMaxResults(51);
            if ($definitionId !== null) {
                $q->andWhere($q->expr()->eq('definition_id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)));
            }
            $rows = $q->executeQuery()->fetchAllAssociative();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->requireFreshReadCapability($spaceId, 'ledger.read');
            throw $e;
        }
        $this->requireFreshReadCapability($spaceId, 'ledger.read');
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int)$r['id'], 'journalId' => (int)$r['journal_id'], 'postingId' => (int)$r['posting_id'],
                'definitionId' => (string)$r['definition_id'], 'definitionCode' => (string)$r['definition_code'],
                'valueId' => (string)$r['value_id'], 'valueCode' => (string)$r['value_code'],
                'valueLabel' => (string)$r['value_label'], 'valueRevision' => (int)$r['value_revision'],
                'amountMinor' => (int)$r['amount_minor'],
                'reversalOfId' => $r['reversal_of_id'] === null ? null : (int)$r['reversal_of_id'],
                'createdAt' => (int)$r['created_at']];
        }
        return ['allocations' => $out, 'nextAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    /**
     * Reads only the target value and its ancestor chain (bounded by MAX_VALUES) on the primary,
     * guarded by the definition revision so an archive or reparent cannot yield a mixed result.
     * Whole-tree validation stays on the write and listing paths (loadTree).
     *
     * @return array{0:string,1:?array<string,mixed>,2:bool}
     */
    private function readTarget(int $spaceId, int $definitionId, int $valueId, string $capability): array {
        $this->db->beginTransaction();
        try {
            // Recheck on the primary before any dimension data is read.
            $this->access->requireFinancialCapability($spaceId, $capability);
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $before = $this->definitionState($spaceId, $definitionId);
                if ($before === null) { throw new DomainException('dimension_definition_not_found'); }
                $value = null;
                $selectable = true;
                $cursor = $valueId;
                $seen = [];
                for ($depth = 0; $cursor !== null; $depth++) {
                    if ($depth > DimensionHierarchy::MAX_VALUES || isset($seen[$cursor])) {
                        $selectable = false; // corrupt or cyclic chain: never selectable
                        break;
                    }
                    $seen[$cursor] = true;
                    $q = $this->db->getQueryBuilder();
                    $q->select('id', 'code', 'label', 'parent_id', 'status', 'revision', 'effective_from', 'effective_to')
                        ->from('lf_dim_values')
                        ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                        ->andWhere($q->expr()->eq('definition_id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)))
                        ->andWhere($q->expr()->eq('id', $q->createNamedParameter($cursor, IQueryBuilder::PARAM_INT)));
                    $r = $q->executeQuery()->fetchAssociative();
                    if ($r === false) {
                        if ($depth === 0) { break; }
                        $selectable = false; // missing ancestor
                        break;
                    }
                    if ($depth === 0) {
                        $value = ['id' => (string)$r['id'], 'code' => $r['code'], 'label' => $r['label'],
                            'parentId' => $r['parent_id'] === null ? null : (string)$r['parent_id'],
                            'status' => $r['status'], 'revision' => (int)$r['revision'],
                            'effectiveFrom' => $r['effective_from'], 'effectiveTo' => $r['effective_to']];
                    }
                    if ($r['status'] === DimensionHierarchy::STATUS_ARCHIVED) { $selectable = false; }
                    $cursor = $r['parent_id'] === null ? null : (int)$r['parent_id'];
                }
                if ($this->definitionState($spaceId, $definitionId) === $before) {
                    $result = [$before['status'], $value, $value !== null && $selectable];
                    break;
                }
            }
            if (!isset($result)) {
                throw new DomainException('dimension_stale_revision');
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->requireFreshReadCapability($spaceId, $capability);
            throw $e;
        }
        $this->requireFreshReadCapability($spaceId, $capability);
        return $result;
    }

    private function mutateValue(int $spaceId, int $valueId, int $expectedRevision, string $action,
        callable $change): array {
        // definition_id is immutable: read it before the write transaction so no read snapshot needs upgrading.
        $q = $this->db->getQueryBuilder();
        $q->select('definition_id')->from('lf_dim_values')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($valueId, IQueryBuilder::PARAM_INT)));
        // A transaction routes the read to the primary, so a value just committed is never missed on a
        // lagging replica. It completes before the write transaction starts (SQLite ordering).
        $this->db->beginTransaction();
        try {
            $definitionId = $q->executeQuery()->fetchOne();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        if ($definitionId === false) { throw new DomainException('dimension_value_not_found'); }
        $definitionId = (int)$definitionId;
        $this->db->beginTransaction();
        try {
            // Write first (no earlier read snapshot), then recheck so a grant revoked meanwhile rolls it back.
            $this->lockDefinition($spaceId, $definitionId, true);
            $this->access->requireFinancialCapability($spaceId, 'categories.manage');
            $tree = $this->loadTree($spaceId, $definitionId);
            $id = (string)$valueId;
            try {
                if (!$tree->has($id)) { throw new DomainException('unknown_value'); }
                if ($tree->get($id)['revision'] !== $expectedRevision) { throw new DomainException('stale_revision'); }
                $next = $change($tree, $id)->get($id);
            } catch (DomainException $e) {
                throw str_starts_with($e->getMessage(), 'dimension_') ? $e
                    : new DomainException('dimension_' . $e->getMessage(), previous: $e);
            }
            $q = $this->db->getQueryBuilder();
            $q->update('lf_dim_values')
                ->set('label', $q->createNamedParameter($next['label']))
                ->set('parent_id', $q->createNamedParameter($next['parentId'] === null ? null : (int)$next['parentId'],
                    IQueryBuilder::PARAM_INT))
                ->set('status', $q->createNamedParameter($next['status']))
                ->set('revision', $q->createNamedParameter($next['revision'], IQueryBuilder::PARAM_INT))
                ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($valueId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('revision', $q->createNamedParameter($expectedRevision, IQueryBuilder::PARAM_INT)));
            if ($q->executeStatement() !== 1) { throw new DomainException('dimension_stale_revision'); }
            $this->audit($spaceId, $action, 'dimension_value', $valueId);
            $this->db->commit();
            return $next + ['definitionId' => (string)$definitionId];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->access->requireFinancialCapability($spaceId, 'categories.manage');
            throw $e;
        }
    }

    /** Scope check; with $write, bumps the definition revision to serialize concurrent tree writers. */
    private function lockDefinition(int $spaceId, int $definitionId, bool $write): string {
        if ($write) {
            $q = $this->db->getQueryBuilder();
            $q->update('lf_dim_defs')
                ->set('revision', $q->createFunction('revision + 1'))
                ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter(DimensionHierarchy::STATUS_ACTIVE)));
            if ($q->executeStatement() !== 1) {
                // Distinguish an archived definition from an unknown or foreign one.
                throw new DomainException($this->definitionStatus($spaceId, $definitionId) === null
                    ? 'dimension_definition_not_found' : 'dimension_definition_archived');
            }
            return DimensionHierarchy::STATUS_ACTIVE;
        }
        $status = $this->definitionStatus($spaceId, $definitionId);
        if ($status === null) { throw new DomainException('dimension_definition_not_found'); }
        return $status;
    }

    /** @return array{status:string,revision:int}|null */
    private function definitionState(int $spaceId, int $definitionId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('status', 'revision')->from('lf_dim_defs')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : ['status' => (string)$row['status'], 'revision' => (int)$row['revision']];
    }

    private function definitionStatus(int $spaceId, int $definitionId): ?string {
        $q = $this->db->getQueryBuilder();
        $q->select('status')->from('lf_dim_defs')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)));
        $status = $q->executeQuery()->fetchOne();
        return $status === false ? null : (string)$status;
    }

    private function loadTree(int $spaceId, int $definitionId): DimensionHierarchy {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'label', 'parent_id', 'status', 'revision', 'effective_from', 'effective_to')
            ->from('lf_dim_values')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('definition_id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(DimensionHierarchy::MAX_VALUES + 1);
        $values = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $values[] = ['id' => (string)$r['id'], 'code' => $r['code'], 'label' => $r['label'],
                'parentId' => $r['parent_id'] === null ? null : (string)$r['parent_id'], 'status' => $r['status'],
                'revision' => (int)$r['revision'], 'effectiveFrom' => $r['effective_from'],
                'effectiveTo' => $r['effective_to']];
        }
        try {
            return DimensionHierarchy::fromValues((string)$spaceId, (string)$definitionId, $values);
        } catch (DomainException $e) {
            throw new DomainException('dimension_' . $e->getMessage(), previous: $e);
        }
    }

    /** Validates a candidate value against the pure contract; maps its errors to dimension_* codes. */
    private function candidate(DimensionHierarchy $tree, string $code, string $label, ?string $parent,
        ?string $from, ?string $to): void {
        self::rejectNul($code, $label);
        try {
            $tree->withValue(['id' => 'candidate', 'code' => $code, 'label' => $label, 'parentId' => $parent,
                'effectiveFrom' => $from, 'effectiveTo' => $to]);
        } catch (DomainException $e) {
            throw new DomainException('dimension_' . $e->getMessage(), previous: $e);
        }
    }

    /** NUL bytes are not storable in every supported database, so the stored text could differ from the validated one. */
    private static function rejectNul(string ...$texts): void {
        // One argument is a label; two are (code, label). Each field reports its own error code.
        if (count($texts) === 2 && str_contains($texts[0], "\0")) { throw new DomainException('dimension_invalid_code'); }
        if (str_contains($texts[count($texts) - 1] ?? '', "\0")) { throw new DomainException('dimension_invalid_label'); }
    }

    private function audit(int $spaceId, string $action, string $entity, int $entityId): void {
        $this->write->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(),
            'action' => $action, 'entity' => $entity, 'entity_id' => $entityId, 'occurred_at' => time()]);
    }
}
