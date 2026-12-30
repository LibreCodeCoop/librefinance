<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Category taxonomy independent from the chart of accounts.
 * Child inherits accounting account only if its own account is NULL.
 * Every field may be edited. A parent change locks the workspace's categories
 * so two concurrent moves can never build a cycle. The kind changes only while
 * the category is unused, and deletion is allowed only for an unused category.
 * Every writer that references a category (journal posting, document
 * classification, child creation) first locks its row, so a delete never
 * leaves a dangling reference.
 * Only leaf categories (without children) classify journals and documents:
 * a category that is already used never receives children.
 */
final class CategoryService {
    public function __construct(private IDBConnection $db, private AccessService $access, private WriteService $write,
        private AccountReferenceGuard $accountGuard) {}

    public function list(int $spaceId, int $afterId = 0): array {
        $this->access->requireFinancialCapability($spaceId, 'categories.read');
        if ($afterId < 0) { throw new DomainException('invalid_cursor'); }
        $q = $this->db->getQueryBuilder();
        $q->select('id','code','name','kind','parent_id','account_id','active','color')
            ->from('lf_categories')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id','ASC')->setMaxResults(51);
        $rows=$q->executeQuery()->fetchAllAssociative();
        $hasMore=count($rows)>50;
        $rows=array_slice($rows,0,50);
        // Resolve ancestor chains in batches, not one query per category (no N+1).
        $byId=[];
        foreach ($rows as $r) { $byId[(int)$r['id']]=$r; }
        $frontier=array_values(array_filter(array_map(
            static fn(array $r):?int=>$r['parent_id']===null?null:(int)$r['parent_id'], $rows
        )));
        for ($depth=0; $frontier!==[] && $depth<48; ++$depth) {
            $needed=array_values(array_unique(array_filter($frontier,static fn(int $v):bool=>!isset($byId[$v]))));
            if ($needed===[]) {break;}
            $q=$this->db->getQueryBuilder();
            $q->select('id','parent_id','account_id')->from('lf_categories')
                ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('id',$q->createNamedParameter($needed,IQueryBuilder::PARAM_INT_ARRAY)));
            $ancestors=$q->executeQuery()->fetchAllAssociative();
            if (count($ancestors)!==count($needed)) {throw new DomainException('category_parent_not_found');}
            $frontier=[];
            foreach ($ancestors as $ancestor) {
                $byId[(int)$ancestor['id']]=$ancestor;
                if ($ancestor['parent_id']!==null) {$frontier[]=(int)$ancestor['parent_id'];}
            }
        }
        if ($frontier!==[]) {
            foreach ($frontier as $parentId) {
                if (!isset($byId[$parentId])) {throw new DomainException('category_depth_exceeded');}
            }
        }
        foreach ($rows as &$row) {
            $row=self::cast($row);
            $visited=[];
            $cursor=$row;
            $effective=null;
            for ($depth=0;$depth<48 && $cursor!==null;++$depth) {
                $cursorId=(int)$cursor['id'];
                if (isset($visited[$cursorId])) {throw new DomainException('category_cycle');}
                $visited[$cursorId]=true;
                if ($cursor['account_id']!==null) {$effective=(int)$cursor['account_id'];break;}
                $parentId=$cursor['parent_id'];
                $cursor=$parentId===null?null:($byId[(int)$parentId]??null);
                if ($parentId!==null && $cursor===null) {throw new DomainException('category_parent_not_found');}
            }
            if ($cursor!==null && $effective===null) {throw new DomainException('category_depth_exceeded');}
            $row['effective_account_id']=$effective;
        }
        unset($row);
        return ['categories'=>$rows,'nextAfterId'=>$hasMore?(int)end($rows)['id']:null];
    }

    /**
     * Resolve a leaf category to its effective account for a new posting.
     * Posted journals keep their category ID and the account they were posted to.
     */
    public function resolveForPosting(int $spaceId, int $categoryId): int {
        $this->access->requireFinancialCapability($spaceId, 'categories.use');
        if ($this->db->inTransaction()) {
            // The journal will reference the category: block a concurrent delete.
            $this->lockRow($spaceId, $categoryId);
        }
        $category=$this->find($spaceId,$categoryId);
        if($category===null || !(bool)$category['active']){
            throw new DomainException('category_not_found');
        }
        if($this->hasChildren($spaceId,$categoryId)){
            throw new DomainException('category_not_leaf');
        }
        $accountId=$this->effectiveAccount($spaceId,$category);
        if($accountId===null){throw new DomainException('category_account_unresolved');}
        $this->requireAccount($spaceId,$accountId,(string)$category['kind']);
        return $accountId;
    }

    /**
     * Resolve the category chosen for a posted cash movement: like a new posting, and its kind must be
     * the direction of the money (income for what came in, expense for what went out).
     */
    public function resolveForMovement(int $spaceId, int $categoryId, bool $inflow): int {
        $accountId = $this->resolveForPosting($spaceId, $categoryId);
        $category = $this->find($spaceId, $categoryId);
        if ($category === null || $category['kind'] !== ($inflow ? 'income' : 'expense')) {
            throw new DomainException('category_kind_mismatch');
        }
        return $accountId;
    }

    /**
     * Resolve the category of an imported historical cash journal (cash-basis posting of a source
     * transaction). Unlike resolveForPosting, the category may be inactive (archived at the source) or a
     * parent (the source linked the transaction to it): the history keeps the source classification. The
     * effective account rule is unchanged: an active leaf account of the category's class is required.
     */
    public function resolveForHistoricalPosting(int $spaceId, int $categoryId): int {
        $this->access->requireFinancialCapability($spaceId, 'categories.use');
        if ($this->db->inTransaction()) {
            $this->lockRow($spaceId, $categoryId);
        }
        $category=$this->find($spaceId,$categoryId);
        if($category===null){
            throw new DomainException('category_not_found');
        }
        $accountId=$this->effectiveAccount($spaceId,$category);
        if($accountId===null){throw new DomainException('category_account_unresolved');}
        $this->requireAccount($spaceId,$accountId,(string)$category['kind']);
        return $accountId;
    }

    /**
     * Whether a payment of a document may post to this account: the result class of the document's
     * direction, or exactly the account of the document's own category (for example member capital).
     * Any other balance sheet account is refused, because it would clear a balance nobody recognized.
     */
    public function acceptsDocumentCounterpart(int $spaceId, string $documentKind, ?int $categoryId,
        int $accountId, string $accountClass): bool {
        if ($accountClass === ($documentKind === 'invoice' ? 'revenue' : 'expense')) {
            return true;
        }
        $category = $categoryId === null ? null : $this->find($spaceId, $categoryId);
        return $category !== null && $category['kind'] === ($documentKind === 'invoice' ? 'income' : 'expense')
            && $this->effectiveAccount($spaceId, $category) === $accountId;
    }

    /**
     * Categories whose effective account is a balance sheet account: what they classify is neither
     * revenue nor expense.
     *
     * @return list<int>
     */
    public function balanceSheetCategoryIds(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('c.id', 'c.parent_id', 'c.account_id', 'a.class')->from('lf_categories', 'c')
            ->leftJoin('c', 'lf_accounts', 'a', 'a.id = c.account_id AND a.space_id = c.space_id')
            ->where($q->expr()->eq('c.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('c.id', 'ASC');
        $byId = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $byId[(int)$row['id']] = $row;
        }
        $ids = [];
        foreach ($byId as $id => $row) {
            for ($depth = 0; $depth < 48 && $row !== null && $row['account_id'] === null; ++$depth) {
                $row = $row['parent_id'] === null ? null : ($byId[(int)$row['parent_id']] ?? null);
            }
            if ($row !== null && in_array($row['class'], ['asset', 'liability', 'equity'], true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Create a category. $historical (imports only) keeps the source's archived state: the category may be
     * created inactive and may hang under an inactive (archived) parent, as the source had it.
     */
    public function create(int $spaceId, string $code, string $name, string $kind,
        ?int $parentId = null, ?int $accountId = null, string $color = '#64748B',
        bool $active = true, bool $historical = false): array {
        $this->access->requireFinancialCapability($spaceId, 'categories.manage');
        $code=strtoupper(trim($code));
        $name=trim($name);
        if (!preg_match('/^[A-Z0-9_-]{2,40}$/',$code)) { throw new DomainException('invalid_category_code'); }
        if ($name==='' || mb_strlen($name)>150) { throw new DomainException('invalid_category_name'); }
        if (!in_array($kind,['income','expense'],true)) { throw new DomainException('invalid_category_kind'); }
        if ($parentId !== null) {
            $parent=$this->find($spaceId,$parentId);
            if ($parent===null) {throw new DomainException('category_parent_not_found');}
            if ($parent['kind']!==$kind || (!$historical && !(bool)$parent['active'])) {throw new DomainException('category_parent_incompatible');}
            $this->validateAncestors($spaceId,$parent);
        }
        $color = self::validColor($color);
        $this->db->beginTransaction();
        try {
            if ($parentId !== null) {
                // The new child references its parent: block a concurrent delete or move.
                $this->lockRow($spaceId, $parentId);
                $parent = $this->find($spaceId, $parentId);
                if ($parent === null || $parent['kind'] !== $kind || (!$historical && !(bool)$parent['active'])) {
                    throw new DomainException('category_parent_incompatible');
                }
                $this->validateAncestors($spaceId, $parent);
                // Only leaves classify natively: a used leaf never gets children. A parent that already has
                // children (and keeps historical documents imported on it) may still receive more.
                if (!$this->hasChildren($spaceId, $parentId) && $this->usage($spaceId, $parentId, false) !== []) {
                    throw new DomainException('category_in_use');
                }
            }
            if ($accountId !== null) {
                try {
                    $this->accountGuard->reserve($spaceId, $accountId);
                } catch (DomainException $e) {
                    if ($e->getMessage() === 'account_reference_busy') {
                        throw $e;
                    }
                    throw new DomainException('category_account_incompatible', previous: $e);
                }
                $this->requireAccount($spaceId, $accountId, $kind, true);
            }
            $q=$this->db->getQueryBuilder();
            $q->insert('lf_categories')->values([
                'space_id'=>$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT),
                'code'=>$q->createNamedParameter($code),
                'name'=>$q->createNamedParameter($name),
                'kind'=>$q->createNamedParameter($kind),
                'parent_id'=>$q->createNamedParameter($parentId,IQueryBuilder::PARAM_INT),
                'account_id'=>$q->createNamedParameter($accountId,IQueryBuilder::PARAM_INT),
                'active'=>$q->createNamedParameter($active ? 1 : 0,IQueryBuilder::PARAM_INT),
                'color'=>$q->createNamedParameter($color),
                'created_at'=>$q->createNamedParameter(time(),IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            $id=(int)$this->db->lastInsertId('*PREFIX*lf_categories');
            $this->db->commit();
            return ['id'=>$id,'code'=>$code,'name'=>$name,'kind'=>$kind,'parent_id'=>$parentId,
                'account_id'=>$accountId,'effective_account_id'=>$accountId??($parentId!==null?$this->resolveParent($spaceId,$parentId):null),
                'active'=>$active,'color'=>$color];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception && $e->getReason()===\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('category_code_conflict',previous:$e);
            }
            throw $e;
        }
    }

    /**
     * Edit a category. Null keeps the current value; for $parentId and
     * $accountId the value 0 clears it (root category / inherited account).
     */
    public function update(int $spaceId, int $categoryId, string $name,
        string $color, bool $active = true, ?string $code = null, ?string $kind = null,
        ?int $parentId = null, ?int $accountId = null): array {
        $this->access->requireFinancialCapability($spaceId, 'categories.manage');
        $name = trim($name);
        $color = self::validColor($color);
        if ($name === '' || mb_strlen($name) > 150) {
            throw new DomainException('invalid_category_name');
        }
        if ($code !== null) {
            $code = strtoupper(trim($code));
            if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code)) { throw new DomainException('invalid_category_code'); }
        }
        if ($kind !== null && !in_array($kind, ['income', 'expense'], true)) {
            throw new DomainException('invalid_category_kind');
        }
        if (($parentId !== null && $parentId < 0) || ($accountId !== null && $accountId < 0)) {
            throw new DomainException($parentId !== null && $parentId < 0 ? 'category_parent_not_found' : 'category_account_incompatible');
        }
        $this->db->beginTransaction();
        try {
            // A parent or kind change locks every category of the workspace as the first statement:
            // one global lock order (no deadlock with a concurrent move) and a fresh snapshot for the
            // usage and hierarchy checks below, also under MySQL/MariaDB REPEATABLE READ.
            $structural = $parentId !== null || $kind !== null;
            if ($structural) {
                $this->lockWorkspace($spaceId);
            }
            $this->lockRow($spaceId, $categoryId);
            $existing = $this->findFull($spaceId, $categoryId);
            if ($existing === null) { throw new DomainException('category_not_found'); }
            $newCode = $code ?? (string)$existing['code'];
            $newKind = $kind ?? (string)$existing['kind'];
            $oldParent = $existing['parent_id'] !== null ? (int)$existing['parent_id'] : null;
            $newParent = $parentId === null ? $oldParent : ($parentId === 0 ? null : $parentId);
            $oldAccount = $existing['account_id'] !== null ? (int)$existing['account_id'] : null;
            $newAccount = $accountId === null ? $oldAccount : ($accountId === 0 ? null : $accountId);
            $changed = [];
            if ($newKind !== $existing['kind']) {
                // Journals and documents were classified under the old kind: never reinterpret them.
                // Children share their parent's kind, so a category with children keeps its kind too.
                if ($this->usage($spaceId, $categoryId, false) !== [] || $this->hasChildren($spaceId, $categoryId)) {
                    throw new DomainException('category_in_use');
                }
                $changed[] = 'kind';
            }
            if ($newParent !== $oldParent || ($newParent !== null && $newKind !== $existing['kind'])) {
                $this->checkHierarchy($spaceId, $categoryId, $newParent, $newKind, $newParent !== $oldParent);
                if ($newParent !== $oldParent) { $changed[] = 'parent'; }
            }
            if ($newAccount !== $oldAccount || ($newAccount !== null && $newKind !== $existing['kind'])) {
                if ($newAccount !== null) {
                    try {
                        $this->accountGuard->reserve($spaceId, $newAccount);
                    } catch (DomainException $e) {
                        if ($e->getMessage() === 'account_reference_busy') {
                            throw $e;
                        }
                        throw new DomainException('category_account_incompatible', previous: $e);
                    }
                    $this->requireAccount($spaceId, $newAccount, $newKind, true);
                }
                if ($newAccount !== $oldAccount) { $changed[] = 'account'; }
            }
            if ($newCode !== $existing['code']) { $changed[] = 'code'; }
            $this->write->update('lf_categories', ['code' => $newCode, 'kind' => $newKind, 'name' => $name,
                'color' => $color, 'active' => $active ? 1 : 0, 'parent_id' => $newParent,
                'account_id' => $newAccount], ['space_id' => $spaceId, 'id' => $categoryId]);
            $this->write->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(),
                'action' => $changed === [] ? 'category.updated' : 'category.updated:' . implode(',', $changed),
                'entity' => 'category', 'entity_id' => $categoryId, 'occurred_at' => time()]);
            $effective = $newAccount ?? ($newParent !== null ? $this->resolveParent($spaceId, $newParent) : null);
            $this->db->commit();
            return ['id' => $categoryId, 'code' => $newCode, 'name' => $name, 'kind' => $newKind,
                'parent_id' => $newParent, 'account_id' => $newAccount, 'effective_account_id' => $effective,
                'color' => $color, 'active' => $active];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('category_code_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Physically delete a category that nothing references: no child category,
     * journal, document or import mapping. A used category is archived instead
     * (active = false), which keeps its history readable.
     */
    public function delete(int $spaceId, int $categoryId): array {
        $this->access->requireFinancialCapability($spaceId, 'categories.manage');
        $this->db->beginTransaction();
        try {
            $this->lockRow($spaceId, $categoryId);
            if ($this->usage($spaceId, $categoryId, true) !== []) {
                throw new DomainException('category_in_use');
            }
            $q = $this->db->getQueryBuilder();
            $q->delete('lf_categories')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($categoryId, IQueryBuilder::PARAM_INT)));
            if ($q->executeStatement() !== 1) { throw new DomainException('category_not_found'); }
            $this->write->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(),
                'action' => 'category.deleted', 'entity' => 'category',
                'entity_id' => $categoryId, 'occurred_at' => time()]);
            $this->db->commit();
            return ['id' => $categoryId, 'deleted' => true];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Lock a category row for the rest of the caller's transaction (same-value
     * write, portable to SQLite/PostgreSQL/MariaDB/MySQL). Writers that store a
     * category reference call it first, so a concurrent delete cannot slip in.
     */
    public function lockRow(int $spaceId, int $categoryId): void {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('category_lock_requires_transaction');
        }
        if ($categoryId < 1) { throw new DomainException('category_not_found'); }
        $q = $this->db->getQueryBuilder();
        $q->update('lf_categories')
            ->set('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($categoryId, IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() !== 1) { throw new DomainException('category_not_found'); }
    }

    /** @return list<string> what still references the category */
    private function usage(int $spaceId, int $categoryId, bool $forDelete): array {
        $checks = [['lf_journals', 'category_id', 'journals'], ['lfi_invoices', 'category_id', 'documents']];
        if ($forDelete) {
            $checks[] = ['lf_categories', 'parent_id', 'children'];
            $checks[] = ['lfa_assets', 'category_id', 'fixed_assets'];
        }
        $found = [];
        foreach ($checks as [$table, $column, $label]) {
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from($table)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq($column, $q->createNamedParameter($categoryId, IQueryBuilder::PARAM_INT)))
                ->setMaxResults(1);
            if ($q->executeQuery()->fetchOne() !== false) { $found[] = $label; }
        }
        if ($forDelete) {
            // An imported category keeps its source mapping: deleting it would orphan the provenance.
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lfm_records')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter('category')))
                ->andWhere($q->expr()->eq('target_id', $q->createNamedParameter($categoryId, IQueryBuilder::PARAM_INT)))
                ->setMaxResults(1);
            if ($q->executeQuery()->fetchOne() !== false) { $found[] = 'import_mappings'; }
        }
        return $found;
    }

    /**
     * Validate a new parent: it exists, has the same kind, and the move keeps the
     * tree acyclic and at most 48 levels deep for the whole moved subtree. A real
     * move first locks every category of the workspace (same-value write), so
     * concurrent moves are serialized and cannot combine into a cycle.
     */
    private function checkHierarchy(int $spaceId, int $categoryId, ?int $parentId, string $kind, bool $moved): void {
        // The caller (update) already holds the workspace category lock taken first in its transaction.
        if ($parentId === null) {
            return;
        }
        if ($parentId === $categoryId) { throw new DomainException('category_cycle'); }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'parent_id', 'kind', 'active')->from('lf_categories')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $parents = [];
        $rows = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $rows[(int)$row['id']] = $row;
            $parents[(int)$row['id']] = $row['parent_id'] !== null ? (int)$row['parent_id'] : null;
        }
        if (!isset($rows[$parentId])) { throw new DomainException('category_parent_not_found'); }
        $parentHasOtherChildren = false;
        foreach ($parents as $id => $parent) {
            if ($parent === $parentId && $id !== $categoryId) {
                $parentHasOtherChildren = true;
                break;
            }
        }
        if ($moved && !$parentHasOtherChildren && $this->usage($spaceId, $parentId, false) !== []) {
            // Only leaves classify natively: a used leaf never becomes a parent. A parent that already has
            // children (and keeps historical documents imported on it) may still receive more.
            throw new DomainException('category_in_use');
        }
        if ($rows[$parentId]['kind'] !== $kind || ($moved && !(bool)$rows[$parentId]['active'])) {
            throw new DomainException('category_parent_incompatible');
        }
        // The children of a category share its kind.
        foreach ($parents as $id => $parent) {
            if ($parent === $categoryId && $rows[$id]['kind'] !== $kind) {
                throw new DomainException('category_parent_incompatible');
            }
        }
        $parents[$categoryId] = $parentId;
        foreach (array_keys($parents) as $start) {
            $seen = [];
            $cursor = $start;
            for ($depth = 0; $cursor !== null; ++$depth) {
                if (isset($seen[$cursor])) { throw new DomainException('category_cycle'); }
                if ($depth >= 48) { throw new DomainException('category_depth_exceeded'); }
                $seen[$cursor] = true;
                $cursor = $parents[$cursor] ?? null;
            }
        }
    }

    /** Same-value write on every category of the workspace: serializes hierarchy changes. */
    private function lockWorkspace(int $spaceId): void {
        $lock = $this->db->getQueryBuilder();
        $lock->update('lf_categories')
            ->set('space_id', $lock->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT))
            ->where($lock->expr()->eq('space_id', $lock->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    private function hasChildren(int $spaceId, int $categoryId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_categories')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('parent_id', $q->createNamedParameter($categoryId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    private function findFull(int $spaceId, int $categoryId): ?array {
        $q=$this->db->getQueryBuilder();
        $q->select('id','code','kind','parent_id','account_id','active')->from('lf_categories')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id',$q->createNamedParameter($categoryId,IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    private static function validColor(string $color): string {
        $color = strtoupper(trim($color));
        if (!preg_match('/^#[0-9A-F]{6}$/D', $color)) {
            throw new DomainException('invalid_category_color');
        }
        return $color;
    }

    /**
     * The kind of a category is the direction of the money: income classifies receipts and sales
     * invoices, expense classifies payments and bills. The class of its account tells the accounting
     * nature: revenue or expense, or a balance sheet account when the money is neither (member
     * capital, advances, withheld taxes to pay). Only the opposite result class and bank accounts
     * are refused.
     */
    private function requireAccount(int $spaceId, int $accountId, string $kind, bool $reserved = false): void {
        $q=$this->db->getQueryBuilder();
        $q->select('class','active','kind','is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id',$q->createNamedParameter($accountId,IQueryBuilder::PARAM_INT)));
        // Category creation has already reserved the account. Read its current
        // kind under that lock, including on repeatable-read databases.
        if ($reserved && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        $row=$q->executeQuery()->fetchAssociative();
        if (!$row || !(bool)$row['active'] || $row['kind']!=='leaf' || (bool)$row['is_bank']
            || $row['class']===($kind==='income'?'expense':'revenue')) {
            throw new DomainException('category_account_incompatible');
        }
    }

    private function find(int $spaceId, int $categoryId): ?array {
        $q=$this->db->getQueryBuilder();
        $q->select('id','kind','parent_id','account_id','active')->from('lf_categories')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id',$q->createNamedParameter($categoryId,IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    private function validateAncestors(int $spaceId,array $category): void {
        $visited=[];
        for ($step=0;$step<48 && $category!==null;++$step) {
            $id=(int)$category['id'];
            if (isset($visited[$id])) {throw new DomainException('category_cycle');}
            $visited[$id]=true;
            $parent=$category['parent_id'];
            $category=$parent===null?null:$this->find($spaceId,(int)$parent);
            if ($parent!==null && $category===null) {throw new DomainException('category_parent_not_found');}
        }
        if ($category!==null) {throw new DomainException('category_depth_exceeded');}
    }

    private function effectiveAccount(int $spaceId,array $category): ?int {
        if ($category['account_id']!==null) {return (int)$category['account_id'];}
        return $category['parent_id']===null?null:$this->resolveParent($spaceId,(int)$category['parent_id']);
    }

    private function resolveParent(int $spaceId,int $parentId): ?int {
        $visited=[];
        for ($step=0;$step<48;++$step) {
            if (isset($visited[$parentId])) {throw new DomainException('category_cycle');}
            $visited[$parentId]=true;
            $parent=$this->find($spaceId,$parentId);
            if (!$parent) {throw new DomainException('category_parent_not_found');}
            if ($parent['account_id']!==null) {return (int)$parent['account_id'];}
            if ($parent['parent_id']===null) {return null;}
            $parentId=(int)$parent['parent_id'];
        }
        throw new DomainException('category_depth_exceeded');
    }

    private static function cast(array $row):array {
        $row['id']=(int)$row['id'];
        $row['parent_id']=$row['parent_id']!==null?(int)$row['parent_id']:null;
        $row['account_id']=$row['account_id']!==null?(int)$row['account_id']:null;
        $row['active']=(bool)$row['active'];
        return $row;
    }
}
