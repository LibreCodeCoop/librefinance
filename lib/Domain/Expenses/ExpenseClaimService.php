<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Expenses;

use DomainException;
use OCA\LibreFinance\Domain\Obligations\ObligationService;
use OCA\LibreFinance\Domain\Saas\FinancialCapabilities;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * Expense claims and advances of team members (docs/EXPENSES.md).
 *
 * A person writes and submits only their own claims; somebody else with the review capability
 * decides. An approval is the only thing that creates a payable, in the same transaction as the
 * status change, so it happens once. The payable is then paid like any other.
 */
final class ExpenseClaimService {
    private const MODULE = 'librefinance_obligations';
    private const CLAIMS = 'lf_expense_claims';
    private const ITEMS = 'lf_expense_items';
    private const PAGE = 50;
    private const MAX_RECEIPT = 10_485_760;
    private const STATUSES = ['draft', 'submitted', 'approved', 'declined', 'cancelled', 'settled'];

    public function __construct(
        private FinanceApi $finance,
        private ObligationService $obligations,
        private AccessService $access,
        private WriteService $writer,
        private IDBConnection $db,
        private BusinessClock $clock,
        private IRootFolder $root,
        private IUserManager $users,
    ) {}

    /** @return array<string,mixed> */
    public function list(int $spaceId, string $scope = 'mine', string $status = '', int $beforeId = 0): array {
        $role = $this->requireReader($spaceId);
        if ($beforeId < 0) {
            throw new DomainException('invalid_cursor');
        }
        if (!in_array($scope, ['mine', 'all'], true)
            || ($status !== '' && !in_array($status, self::STATUSES, true))) {
            throw new DomainException('invalid_expense_claim');
        }
        if ($scope === 'all') {
            FinancialCapabilities::requireAllowed($role, 'expenses.read');
        }
        $uid = $this->access->uid();
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::CLAIMS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')->setMaxResults(self::PAGE + 1);
        if ($beforeId > 0) {
            $q->andWhere($q->expr()->lt('id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
        }
        if ($status !== '') {
            $q->andWhere($q->expr()->eq('status', $q->createNamedParameter($status)));
        }
        $own = $q->expr()->eq('claimant_uid', $q->createNamedParameter($uid));
        // A draft is nobody else's business until it is submitted.
        $q->andWhere($scope === 'mine' ? $own
            : $q->expr()->orX($own, $q->expr()->notIn('status',
                $q->createNamedParameter(['draft', 'cancelled'], IQueryBuilder::PARAM_STR_ARRAY))));
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE;
        return ['claims' => $this->present($spaceId, array_slice($rows, 0, self::PAGE), $role),
            'nextBeforeId' => $more ? (int)$rows[self::PAGE - 1]['id'] : null];
    }

    /** @return array<string,mixed> */
    public function get(int $spaceId, int $claimId): array {
        $role = $this->requireReader($spaceId);
        return $this->present($spaceId, [$this->visible($spaceId, $claimId, $role)], $role)[0];
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function create(int $spaceId, array $in): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'expenses.submit');
        $uid = $this->access->uid();
        $claim = ExpenseClaimRules::claim($in, $this->clock->today($spaceId));
        $this->requireOwnAdvance($spaceId, $claim['advanceId'], $uid);
        $receipts = $this->observe($uid, $claim['items']);
        $now = $this->clock->timestamp();
        $id = $this->atomic(function () use ($spaceId, $uid, $claim, $receipts, $now): int {
            $this->writer->insert(self::CLAIMS, self::columns($claim) + ['space_id' => $spaceId, 'claimant_uid' => $uid,
                'currency' => $this->finance->currency($spaceId, self::MODULE), 'status' => 'draft', 'version' => 1,
                'created_at' => $now, 'updated_at' => $now]);
            $id = (int)$this->db->lastInsertId('*PREFIX*' . self::CLAIMS);
            $this->writeItems($spaceId, $id, $claim['items'], $receipts);
            $this->audit($spaceId, $id, 'created', $now);
            return $id;
        });
        return $this->get($spaceId, $id);
    }

    /**
     * Rewrite an own draft.
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function update(int $spaceId, int $claimId, int $expectedVersion, array $in): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'expenses.submit');
        $uid = $this->access->uid();
        $row = $this->own($spaceId, $claimId, $uid);
        $claim = ExpenseClaimRules::claim(['kind' => (string)$row['kind']] + $in, $this->clock->today($spaceId));
        $this->requireOwnAdvance($spaceId, $claim['advanceId'], $uid);
        $receipts = $this->observe($uid, $claim['items']);
        $now = $this->clock->timestamp();
        $this->atomic(function () use ($spaceId, $claimId, $expectedVersion, $claim, $receipts, $now): int {
            $this->move($spaceId, $claimId, $expectedVersion, 'draft', self::columns($claim) + ['updated_at' => $now]);
            $d = $this->db->getQueryBuilder();
            $d->delete(self::ITEMS)
                ->where($d->expr()->eq('claim_id', $d->createNamedParameter($claimId, IQueryBuilder::PARAM_INT)))
                ->andWhere($d->expr()->eq('space_id', $d->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            $this->writeItems($spaceId, $claimId, $claim['items'], $receipts);
            $this->audit($spaceId, $claimId, 'edited', $now);
            return $claimId;
        });
        return $this->get($spaceId, $claimId);
    }

    /**
     * Send an own draft for review. Every receipt must still be the file that was attached.
     *
     * @return array<string,mixed>
     */
    public function submit(int $spaceId, int $claimId, int $expectedVersion): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'expenses.submit');
        $uid = $this->access->uid();
        $row = $this->own($spaceId, $claimId, $uid);
        $this->requireOwnAdvance($spaceId, $row['advance_id'] === null ? null : (int)$row['advance_id'], $uid);
        foreach ($this->items($spaceId, [$claimId])[$claimId] ?? [] as $item) {
            if ($item['file_id'] !== null) {
                $this->content($uid, $item);
            }
        }
        $now = $this->clock->timestamp();
        return $this->step($spaceId, $claimId, $expectedVersion, 'draft', 'submitted',
            ['submitted_at' => $now], $now);
    }

    /**
     * Take back an own claim that nobody decided yet.
     *
     * @return array<string,mixed>
     */
    public function withdraw(int $spaceId, int $claimId, int $expectedVersion): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'expenses.submit');
        $this->own($spaceId, $claimId, $this->access->uid());
        return $this->step($spaceId, $claimId, $expectedVersion, 'submitted', 'draft',
            ['submitted_at' => null], $this->clock->timestamp(), 'withdrawn');
    }

    /**
     * Discard an own draft. The record stays.
     *
     * @return array<string,mixed>
     */
    public function cancel(int $spaceId, int $claimId, int $expectedVersion): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'expenses.submit');
        $this->own($spaceId, $claimId, $this->access->uid());
        return $this->step($spaceId, $claimId, $expectedVersion, 'draft', 'cancelled', [], $this->clock->timestamp());
    }

    /** @return array<string,mixed> */
    public function decline(int $spaceId, int $claimId, int $expectedVersion, string $note): array {
        $this->reviewable($spaceId, $claimId);
        $note = self::note($note);
        if ($note === null) {
            throw new DomainException('expense_note_required');
        }
        $now = $this->clock->timestamp();
        return $this->step($spaceId, $claimId, $expectedVersion, 'submitted', 'declined',
            ['decided_by' => $this->access->uid(), 'decided_at' => $now, 'decision_note' => $note], $now);
    }

    /**
     * Approve a claim of somebody else and create its payable. The part covered by an advance is
     * accounted for against it; $payableMinor is the amount the reviewer saw.
     *
     * @return array<string,mixed>
     */
    public function approve(int $spaceId, int $claimId, int $expectedVersion, int $payableMinor, string $dueOn,
        ?int $contactId = null, string $note = ''): array {
        $row = $this->reviewable($spaceId, $claimId);
        $note = self::note($note);
        $now = $this->clock->timestamp();
        $today = $this->clock->today($spaceId);
        $this->atomic(function () use ($spaceId, $claimId, $expectedVersion, $payableMinor, $dueOn, $contactId, $row, $note, $now, $today): int {
            $this->move($spaceId, $claimId, $expectedVersion, 'submitted', ['status' => 'approved',
                'decided_by' => $this->access->uid(), 'decided_at' => $now, 'decision_note' => $note, 'updated_at' => $now]);
            $covered = 0;
            if ($row['advance_id'] !== null) {
                $advance = $this->find($spaceId, (int)$row['advance_id']);
                $covered = $this->coverage($spaceId, $advance, (int)$row['total_minor']);
                if ($covered > 0) {
                    $this->applyAdvance($spaceId, $advance, $covered, $now);
                }
            }
            $payable = (int)$row['total_minor'] - $covered;
            if ($payable !== $payableMinor) {
                throw new DomainException('preview_changed');
            }
            $obligationId = $payable === 0 ? null : (int)$this->obligations->create($spaceId, 'payable',
                (string)$row['title'], self::reference($claimId), $payable, $today, $dueOn, $contactId)['id'];
            $this->writer->update(self::CLAIMS, ['applied_minor' => $covered, 'obligation_id' => $obligationId],
                ['id' => $claimId, 'space_id' => $spaceId]);
            $this->audit($spaceId, $claimId, 'approved', $now);
            return $claimId;
        });
        return $this->get($spaceId, $claimId);
    }

    /**
     * Close a paid advance. What was not accounted for by approved expenses becomes a receivable.
     *
     * @return array<string,mixed>
     */
    public function closeAdvance(int $spaceId, int $claimId, int $expectedVersion, int $returnMinor, string $dueOn,
        ?int $contactId = null): array {
        $row = $this->reviewable($spaceId, $claimId);
        if ($row['kind'] !== 'advance') {
            throw new DomainException('expense_status_conflict');
        }
        $now = $this->clock->timestamp();
        $today = $this->clock->today($spaceId);
        $this->atomic(function () use ($spaceId, $claimId, $expectedVersion, $returnMinor, $dueOn, $contactId, $now, $today): int {
            // The lock of the advance comes first: an expense approved meanwhile already counts.
            $this->move($spaceId, $claimId, $expectedVersion, 'approved', ['status' => 'settled', 'updated_at' => $now]);
            $row = $this->find($spaceId, $claimId);
            $payable = $this->obligation($spaceId, (int)$row['obligation_id']);
            if (($payable['status'] ?? null) !== 'settled') {
                throw new DomainException('advance_not_paid');
            }
            if ($this->pendingExpenses($spaceId, $claimId)) {
                throw new DomainException('advance_in_use');
            }
            $rest = ExpenseClaimRules::covered((int)$row['total_minor'], (int)$payable['paid_minor'],
                (int)$row['applied_minor'], (int)$row['returned_minor']);
            if ($rest !== $returnMinor) {
                throw new DomainException('preview_changed');
            }
            $obligationId = $rest === 0 ? null : (int)$this->obligations->create($spaceId, 'receivable',
                (string)$row['title'], self::reference($claimId), $rest, $today, $dueOn, $contactId)['id'];
            $this->writer->update(self::CLAIMS, ['returned_minor' => $rest, 'return_obligation_id' => $obligationId],
                ['id' => $claimId, 'space_id' => $spaceId]);
            $this->audit($spaceId, $claimId, 'settled', $now);
            return $claimId;
        });
        return $this->get($spaceId, $claimId);
    }

    /**
     * Bytes of a receipt for whoever may see the claim, only while the file is the attached one.
     *
     * @return array{content:string,name:string}
     */
    public function receipt(int $spaceId, int $claimId, int $itemId): array {
        $role = $this->requireReader($spaceId);
        $claim = $this->visible($spaceId, $claimId, $role);
        foreach ($this->items($spaceId, [$claimId])[$claimId] ?? [] as $item) {
            if ((int)$item['id'] === $itemId && $item['file_id'] !== null) {
                $content = $this->content((string)$claim['claimant_uid'], $item);
                $this->audit($spaceId, $claimId, 'receipt_read', $this->clock->timestamp());
                return ['content' => $content, 'name' => (string)$item['file_name']];
            }
        }
        throw new DomainException('receipt_not_found');
    }

    /** Anyone who may submit reads their own claims; expenses.read reads everybody's. */
    private function requireReader(int $spaceId): string {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.read');
        $role = $this->access->requireFinancialCapability($spaceId, 'obligations.read');
        if (!FinancialCapabilities::allows($role, 'expenses.submit') && !FinancialCapabilities::allows($role, 'expenses.read')) {
            throw new DomainException('permission_denied');
        }
        return $role;
    }

    /**
     * A claim the caller may see. Any other one answers as if it did not exist.
     *
     * @return array<string,mixed>
     */
    private function visible(int $spaceId, int $claimId, string $role): array {
        $row = $this->find($spaceId, $claimId);
        if ($row['claimant_uid'] !== $this->access->uid()
            && (!FinancialCapabilities::allows($role, 'expenses.read') || in_array($row['status'], ['draft', 'cancelled'], true))) {
            throw new DomainException('expense_claim_not_found');
        }
        return $row;
    }

    /** @return array<string,mixed> */
    private function own(int $spaceId, int $claimId, string $uid): array {
        $row = $this->find($spaceId, $claimId);
        return $row['claimant_uid'] === $uid ? $row : throw new DomainException('expense_claim_not_found');
    }

    /**
     * Whoever asked for the money never decides about it.
     *
     * @return array<string,mixed>
     */
    private function reviewable(int $spaceId, int $claimId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'expenses.review');
        $role = $this->access->requireFinancialCapability($spaceId, 'expenses.review');
        $row = $this->visible($spaceId, $claimId, $role);
        if ($row['claimant_uid'] === $this->access->uid()) {
            throw new DomainException('expense_own_claim');
        }
        return $row;
    }

    /**
     * @param array<string,scalar|null> $columns
     * @return array<string,mixed>
     */
    private function step(int $spaceId, int $claimId, int $expectedVersion, string $from, string $to, array $columns,
        int $now, ?string $action = null): array {
        $this->atomic(function () use ($spaceId, $claimId, $expectedVersion, $from, $to, $columns, $now, $action): int {
            $this->move($spaceId, $claimId, $expectedVersion, $from, ['status' => $to, 'updated_at' => $now] + $columns);
            $this->audit($spaceId, $claimId, $action ?? $to, $now);
            return $claimId;
        });
        return $this->get($spaceId, $claimId);
    }

    /**
     * Compare-and-set on status and version: of two concurrent changes, one wins.
     *
     * @param array<string,scalar|null> $columns
     */
    private function move(int $spaceId, int $claimId, int $expectedVersion, string $from, array $columns): void {
        $q = $this->db->getQueryBuilder();
        $q->update(self::CLAIMS)
            ->set('version', $q->createNamedParameter($expectedVersion + 1, IQueryBuilder::PARAM_INT));
        foreach ($columns as $name => $value) {
            $q->set($name, $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
        }
        $changed = $q->where($q->expr()->eq('id', $q->createNamedParameter($claimId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('version', $q->createNamedParameter($expectedVersion, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter($from)))
            ->executeStatement();
        if ($changed !== 1) {
            throw new DomainException($this->find($spaceId, $claimId)['status'] === $from
                ? 'concurrent_change' : 'expense_status_conflict');
        }
    }

    /** @param array<string,mixed> $advance */
    private function applyAdvance(int $spaceId, array $advance, int $minor, int $now): void {
        $q = $this->db->getQueryBuilder();
        $changed = $q->update(self::CLAIMS)
            ->set('applied_minor', $q->createNamedParameter((int)$advance['applied_minor'] + $minor, IQueryBuilder::PARAM_INT))
            ->set('version', $q->createNamedParameter((int)$advance['version'] + 1, IQueryBuilder::PARAM_INT))
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter((int)$advance['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('version', $q->createNamedParameter((int)$advance['version'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('approved')))
            ->executeStatement();
        if ($changed !== 1) {
            throw new DomainException('concurrent_change');
        }
    }

    /** @param array<string,mixed> $advance */
    private function coverage(int $spaceId, array $advance, int $totalMinor): int {
        if ($advance['status'] !== 'approved' || $advance['obligation_id'] === null) {
            return 0;
        }
        $paid = (int)($this->obligation($spaceId, (int)$advance['obligation_id'])['paid_minor'] ?? 0);
        return ExpenseClaimRules::covered($totalMinor, $paid, (int)$advance['applied_minor'], (int)$advance['returned_minor']);
    }

    private function pendingExpenses(int $spaceId, int $advanceId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from(self::CLAIMS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('advance_id', $q->createNamedParameter($advanceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('submitted')))->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** An expense only accounts for an open advance of the same person. */
    private function requireOwnAdvance(int $spaceId, ?int $advanceId, string $uid): void {
        if ($advanceId === null) {
            return;
        }
        $row = $this->own($spaceId, $advanceId, $uid);
        if ($row['kind'] !== 'advance' || $row['status'] !== 'approved') {
            throw new DomainException('advance_not_open');
        }
    }

    /**
     * Read each attached file once. The files must belong to the claimant: a file shared by
     * somebody else could be shown to a reviewer that its owner never chose.
     *
     * @param list<array{spentOn:string,description:string,amountMinor:int,fileId:?int}> $items
     * @return array<int,array{name:string,size:int,sha256:string}>
     */
    private function observe(string $uid, array $items): array {
        $receipts = [];
        foreach ($items as $item) {
            $fileId = $item['fileId'];
            if ($fileId === null || isset($receipts[$fileId])) {
                continue;
            }
            $file = $this->file($uid, $fileId);
            $bytes = $this->read($file);
            $receipts[$fileId] = ['name' => mb_substr($file->getName(), -250), 'size' => strlen($bytes),
                'sha256' => hash('sha256', $bytes)];
        }
        return $receipts;
    }

    private function file(string $uid, int $fileId): File {
        foreach ($this->root->getUserFolder($uid)->getById($fileId) as $node) {
            if ($node instanceof File && $node->isReadable() && $node->getOwner()?->getUID() === $uid) {
                return $node;
            }
        }
        throw new DomainException('receipt_not_found');
    }

    private function read(File $file): string {
        if ($file->getSize() > self::MAX_RECEIPT) {
            throw new DomainException('receipt_too_large');
        }
        try {
            return $file->getContent();
        } catch (\Throwable) {
            throw new DomainException('receipt_not_found');
        }
    }

    /** @param array<string,mixed> $item */
    private function content(string $claimantUid, array $item): string {
        $bytes = $this->read($this->file($claimantUid, (int)$item['file_id']));
        if (!hash_equals((string)$item['file_sha256'], hash('sha256', $bytes))) {
            throw new DomainException('receipt_changed');
        }
        return $bytes;
    }

    /**
     * @param list<array{spentOn:string,description:string,amountMinor:int,fileId:?int}> $items
     * @param array<int,array{name:string,size:int,sha256:string}> $receipts
     */
    private function writeItems(int $spaceId, int $claimId, array $items, array $receipts): void {
        foreach ($items as $item) {
            $receipt = $item['fileId'] === null ? null : $receipts[$item['fileId']];
            $this->writer->insert(self::ITEMS, ['space_id' => $spaceId, 'claim_id' => $claimId,
                'spent_on' => $item['spentOn'], 'description' => $item['description'], 'amount_minor' => $item['amountMinor'],
                'file_id' => $item['fileId'], 'file_name' => $receipt['name'] ?? null,
                'file_size' => $receipt['size'] ?? null, 'file_sha256' => $receipt['sha256'] ?? null]);
        }
    }

    /**
     * @param array{kind:string,title:string,notes:?string,advanceId:?int,totalMinor:int,items:list<array<string,mixed>>} $claim
     * @return array<string,scalar|null>
     */
    private static function columns(array $claim): array {
        return ['kind' => $claim['kind'], 'title' => $claim['title'], 'notes' => $claim['notes'],
            'advance_id' => $claim['advanceId'], 'total_minor' => $claim['totalMinor']];
    }

    private static function reference(int $claimId): string {
        return 'EXP-' . $claimId . '-' . strtoupper(bin2hex(random_bytes(4)));
    }

    private static function note(string $note): ?string {
        $note = trim($note);
        if (mb_strlen($note) > 500) {
            throw new DomainException('expense_note_required');
        }
        return $note === '' ? null : $note;
    }

    /** @param callable():int $write */
    private function atomic(callable $write): int {
        $this->db->beginTransaction();
        try {
            $id = $write();
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function audit(int $spaceId, int $claimId, string $action, int $now): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(),
            'action' => 'expense.' . $action, 'entity' => 'expense_claim', 'entity_id' => $claimId, 'occurred_at' => $now]);
    }

    /** @return array<string,mixed> */
    private function find(int $spaceId, int $claimId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::CLAIMS)
            ->where($q->expr()->eq('id', $q->createNamedParameter($claimId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? throw new DomainException('expense_claim_not_found') : $row;
    }

    /**
     * @param list<int> $claimIds
     * @return array<int,list<array<string,mixed>>>
     */
    private function items(int $spaceId, array $claimIds): array {
        if ($claimIds === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::ITEMS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('claim_id', $q->createNamedParameter($claimIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('id', 'ASC');
        $items = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $items[(int)$row['claim_id']][] = $row;
        }
        return $items;
    }

    /** @return array<string,mixed>|null */
    private function obligation(int $spaceId, int $obligationId): ?array {
        return $this->obligationRows($spaceId, [$obligationId])[$obligationId] ?? null;
    }

    /**
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    private function obligationRows(int $spaceId, array $ids): array {
        $rows = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'amount_minor', 'paid_minor', 'status', 'due_on')->from('lfob_obligations')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $rows[(int)$row['id']] = $row;
            }
        }
        return $rows;
    }

    /**
     * Other expenses of the workspace with the same receipt, or the same day and amount. Drafts of
     * other people and declined or cancelled claims do not count.
     *
     * @param array<int,list<array<string,mixed>>> $items items by claim
     * @return array<int,list<array{reason:string,claimId:int}>> by item
     */
    private function duplicates(int $spaceId, array $items): array {
        $all = array_merge(...array_values($items) ?: [[]]);
        $found = [];
        foreach (array_chunk($all, 200) as $chunk) {
            $hashes = array_values(array_unique(array_filter(array_column($chunk, 'file_sha256'))));
            $q = $this->db->getQueryBuilder();
            $same = [$q->expr()->andX(
                $q->expr()->in('i.spent_on', $q->createNamedParameter(array_values(array_unique(array_column($chunk, 'spent_on'))), IQueryBuilder::PARAM_STR_ARRAY)),
                $q->expr()->in('i.amount_minor', $q->createNamedParameter(array_values(array_unique(array_map(intval(...), array_column($chunk, 'amount_minor')))), IQueryBuilder::PARAM_INT_ARRAY)))];
            if ($hashes !== []) {
                $same[] = $q->expr()->in('i.file_sha256', $q->createNamedParameter($hashes, IQueryBuilder::PARAM_STR_ARRAY));
            }
            $q->select('i.id', 'i.claim_id', 'i.spent_on', 'i.amount_minor', 'i.file_sha256', 'c.status')
                ->from(self::ITEMS, 'i')
                ->innerJoin('i', self::CLAIMS, 'c', $q->expr()->eq('c.id', 'i.claim_id'))
                ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->notIn('c.status', $q->createNamedParameter(['declined', 'cancelled'], IQueryBuilder::PARAM_STR_ARRAY)))
                ->andWhere($q->expr()->orX(...$same))->orderBy('i.id', 'ASC');
            $candidates = $q->executeQuery()->fetchAllAssociative();
            foreach ($chunk as $item) {
                foreach ($candidates as $other) {
                    if ((int)$other['id'] === (int)$item['id']
                        || ($other['status'] === 'draft' && (int)$other['claim_id'] !== (int)$item['claim_id'])) {
                        continue;
                    }
                    $reason = $item['file_sha256'] !== null && $item['file_sha256'] === $other['file_sha256'] ? 'same_file'
                        : ($item['spent_on'] === $other['spent_on'] && (int)$item['amount_minor'] === (int)$other['amount_minor']
                            ? 'same_day_and_amount' : null);
                    if ($reason !== null) {
                        $found[(int)$item['id']][$reason . $other['claim_id']] = ['reason' => $reason, 'claimId' => (int)$other['claim_id']];
                    }
                }
            }
        }
        return array_map(array_values(...), $found);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function present(int $spaceId, array $rows, string $role): array {
        $uid = $this->access->uid();
        $readsAll = FinancialCapabilities::allows($role, 'expenses.read');
        $reviews = FinancialCapabilities::allows($role, 'expenses.review');
        $items = $this->items($spaceId, array_map(static fn(array $r): int => (int)$r['id'], $rows));
        $duplicates = $this->duplicates($spaceId, $items);
        $own = array_fill_keys(array_map(static fn(array $r): int => (int)$r['id'],
            array_filter($rows, static fn(array $r): bool => $r['claimant_uid'] === $uid)), true);
        $obligations = $this->obligationRows($spaceId, array_values(array_unique(array_map(intval(...), array_filter(array_merge(
            array_column($rows, 'obligation_id'), array_column($rows, 'return_obligation_id')))))));
        $advances = [];
        return array_map(function (array $r) use ($spaceId, $uid, $readsAll, $reviews, $items, $duplicates, $own, $obligations, &$advances): array {
            $id = (int)$r['id'];
            $mine = $r['claimant_uid'] === $uid;
            $total = (int)$r['total_minor'];
            $covered = (int)$r['applied_minor'];
            $advance = null;
            if ($r['advance_id'] !== null) {
                $advance = $advances[(int)$r['advance_id']] ??= $this->find($spaceId, (int)$r['advance_id']);
                if (in_array($r['status'], ['draft', 'submitted'], true)) {
                    $covered = $this->coverage($spaceId, $advance, $total);
                }
            }
            $paid = $r['obligation_id'] === null ? 0 : (int)($obligations[(int)$r['obligation_id']]['paid_minor'] ?? 0);
            return [
                'id' => $id, 'kind' => (string)$r['kind'], 'status' => (string)$r['status'], 'version' => (int)$r['version'],
                'claimant' => (string)$r['claimant_uid'],
                'claimantName' => $this->users->get((string)$r['claimant_uid'])?->getDisplayName() ?? (string)$r['claimant_uid'],
                'title' => (string)$r['title'], 'notes' => $r['notes'] === null ? null : (string)$r['notes'],
                'currency' => (string)$r['currency'], 'totalMinor' => $total,
                'advanceId' => $advance === null ? null : (int)$advance['id'],
                'advanceTitle' => $advance === null ? null : (string)$advance['title'],
                'coveredMinor' => $r['kind'] === 'advance' ? 0 : $covered,
                'payableMinor' => $r['kind'] === 'advance' ? $total : $total - $covered,
                'accountedMinor' => $r['kind'] === 'advance' ? (int)$r['applied_minor'] : 0,
                'availableMinor' => $r['kind'] === 'advance' && $r['status'] === 'approved'
                    ? ExpenseClaimRules::covered($total, $paid, (int)$r['applied_minor'], (int)$r['returned_minor']) : 0,
                'returnedMinor' => (int)$r['returned_minor'],
                'payable' => self::settlement($obligations, $r['obligation_id']),
                'returnReceivable' => self::settlement($obligations, $r['return_obligation_id']),
                'submittedAt' => $r['submitted_at'] === null ? null : (int)$r['submitted_at'],
                'decidedBy' => $r['decided_by'] === null ? null : (string)$r['decided_by'],
                'decidedAt' => $r['decided_at'] === null ? null : (int)$r['decided_at'],
                'decisionNote' => $r['decision_note'] === null ? null : (string)$r['decision_note'],
                'createdAt' => (int)$r['created_at'], 'own' => $mine,
                'canReview' => $reviews && !$mine,
                'items' => array_map(static fn(array $i): array => [
                    'id' => (int)$i['id'], 'spentOn' => (string)$i['spent_on'], 'description' => (string)$i['description'],
                    'amountMinor' => (int)$i['amount_minor'],
                    // The file number only helps the person who can open the file.
                    'fileId' => $mine && $i['file_id'] !== null ? (int)$i['file_id'] : null,
                    'receiptName' => $i['file_name'] === null ? null : (string)$i['file_name'],
                    // Someone who sees only their own claims learns of the repetition, not of whose it is.
                    'duplicates' => array_map(static fn(array $d): array => ['reason' => $d['reason'],
                        'claimId' => $readsAll || isset($own[$d['claimId']]) ? $d['claimId'] : null],
                        $duplicates[(int)$i['id']] ?? []),
                ], $items[$id] ?? []),
            ];
        }, $rows);
    }

    /**
     * @param array<int,array<string,mixed>> $obligations
     * @return array{id:int,amountMinor:int,paidMinor:int,status:string,dueOn:string}|null
     */
    private static function settlement(array $obligations, mixed $id): ?array {
        $row = $id === null ? null : ($obligations[(int)$id] ?? null);
        return $row === null ? null : ['id' => (int)$row['id'], 'amountMinor' => (int)$row['amount_minor'],
            'paidMinor' => (int)$row['paid_minor'], 'status' => (string)$row['status'], 'dueOn' => (string)$row['due_on']];
    }
}
