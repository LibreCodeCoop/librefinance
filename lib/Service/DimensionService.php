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
 * No allocation is persisted here: posting integration is out of scope until
 * the authoritative posting contract supports it.
 */
final class DimensionService {
    public function __construct(private IDBConnection $db, private AccessService $access,
        private WriteService $write) {}

    public function createDefinition(int $spaceId, string $code, string $label): array {
        $this->access->requireFinancialCapability($spaceId, 'categories.manage');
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
            $this->audit($spaceId, 'dimension.definition.created', 'dimension_definition', $id);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('dimension_code_conflict', previous: $e);
            }
            throw $e;
        }
        return ['id' => (string)$id, 'code' => $code, 'label' => $label, 'status' => 'active', 'revision' => 1];
    }

    /** Bounded, keyset-paginated definition lookup (max 50). */
    public function listDefinitions(int $spaceId, int $afterId = 0): array {
        $this->access->requireFinancialCapability($spaceId, 'categories.read');
        if ($afterId < 0) { throw new DomainException('invalid_cursor'); }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'label', 'status', 'revision')->from('lf_dim_defs')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(51);
        $rows = $q->executeQuery()->fetchAllAssociative();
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
        $this->db->beginTransaction();
        try {
            $this->lockDefinition($spaceId, $definitionId, true);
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
            throw $e;
        }
    }

    /** Bounded keyset lookup of one definition's values; archived values included only on request. */
    public function listValues(int $spaceId, int $definitionId, int $afterId = 0,
        bool $includeArchived = false): array {
        $this->access->requireFinancialCapability($spaceId, 'categories.read');
        if ($afterId < 0) { throw new DomainException('invalid_cursor'); }
        [$definitionStatus, $tree] = $this->readConsistent($spaceId, $definitionId);
        $definitionActive = $definitionStatus !== DimensionHierarchy::STATUS_ARCHIVED;
        $out = [];
        $more = false;
        foreach ($tree->toArray() as $value) {
            if ((int)$value['id'] <= $afterId
                || (!$includeArchived && $value['status'] === DimensionHierarchy::STATUS_ARCHIVED)) {
                continue;
            }
            if (count($out) === 50) { $more = true; break; }
            $out[] = $value + ['selectable' => $definitionActive && $tree->isSelectable($value['id'])];
        }
        return ['values' => $out, 'nextAfterId' => $more ? (int)end($out)['id'] : null];
    }

    /**
     * Typed validation contract for postings, reports and migration. With
     * $forNewFact, archived/ineffective values are rejected; without it any
     * existing value in this scope resolves so historical facts stay valid.
     * Persists nothing; allocations are out of scope.
     */
    public function resolveValue(int $spaceId, int $definitionId, int $valueId,
        bool $forNewFact = false, ?string $onDate = null): array {
        $this->access->requireFinancialCapability($spaceId, $forNewFact ? 'categories.use' : 'categories.read');
        if ($onDate !== null) {
            $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $onDate) === 1
                ? \DateTimeImmutable::createFromFormat('!Y-m-d', $onDate) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $onDate) {
                throw new DomainException('dimension_invalid_effective_date');
            }
        }
        [$definitionStatus, $tree] = $this->readConsistent($spaceId, $definitionId);
        $id = (string)$valueId;
        if (!$tree->has($id)) { throw new DomainException('dimension_value_not_found'); }
        $value = $tree->get($id);
        if ($forNewFact) {
            if ($definitionStatus === DimensionHierarchy::STATUS_ARCHIVED) {
                throw new DomainException('dimension_definition_archived');
            }
            if (!$tree->isSelectable($id)) { throw new DomainException('dimension_value_archived'); }
            if ($onDate !== null
                && (($value['effectiveFrom'] !== null && $onDate < $value['effectiveFrom'])
                    || ($value['effectiveTo'] !== null && $onDate > $value['effectiveTo']))) {
                throw new DomainException('dimension_value_not_effective');
            }
        }
        return $value + ['definitionId' => (string)$definitionId, 'selectable' => $definitionStatus !== DimensionHierarchy::STATUS_ARCHIVED
            && $tree->isSelectable($id)];
    }

    private function mutateValue(int $spaceId, int $valueId, int $expectedRevision, string $action,
        callable $change): array {
        // definition_id is immutable: read it before the write transaction so no read snapshot needs upgrading.
        $q = $this->db->getQueryBuilder();
        $q->select('definition_id')->from('lf_dim_values')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($valueId, IQueryBuilder::PARAM_INT)));
        $definitionId = $q->executeQuery()->fetchOne();
        if ($definitionId === false) { throw new DomainException('dimension_value_not_found'); }
        $definitionId = (int)$definitionId;
        $this->db->beginTransaction();
        try {
            $this->lockDefinition($spaceId, $definitionId, true);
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

    /**
     * Definition status and value tree from one consistent state. Every tree write and every
     * archive/restore bumps the definition revision, so an unchanged revision around the tree
     * read proves status and tree match; otherwise the read is retried.
     *
     * @return array{0:string,1:DimensionHierarchy}
     */
    private function readConsistent(int $spaceId, int $definitionId): array {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $before = $this->definitionState($spaceId, $definitionId);
            if ($before === null) { throw new DomainException('dimension_definition_not_found'); }
            $tree = $this->loadTree($spaceId, $definitionId);
            if ($this->definitionState($spaceId, $definitionId) === $before) {
                return [$before['status'], $tree];
            }
        }
        throw new DomainException('dimension_stale_revision');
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
        foreach ($texts as $text) {
            if (str_contains($text, "\0")) { throw new DomainException('dimension_invalid_label'); }
        }
    }

    private function audit(int $spaceId, string $action, string $entity, int $entityId): void {
        $this->write->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(),
            'action' => $action, 'entity' => $entity, 'entity_id' => $entityId, 'occurred_at' => time()]);
    }
}
