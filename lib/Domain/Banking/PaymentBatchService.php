<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\BackgroundJob\PaymentBatchJob;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry;
use OCA\LibreFinance\Domain\Banking\Providers\BrazilianTaxId;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\WriteService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;

/**
 * Payment batches (lotes de pagamento): a list of outbound payments from one
 * bank connection's account, scheduled for a moment and approved by people
 * before PaymentBatchExecutor sends them one by one.
 *
 * Capabilities: payments.prepare (create, edit, submit, cancel, read),
 * payments.approve (approve) and payments.rules.manage (approval rules).
 * Every change of a pending or approved batch takes it back to draft; an
 * approval is bound to the batch's submission and content hash, so a change
 * always needs new approvals. Nothing here calls the bank.
 */
class PaymentBatchService {
    public const MODULE = 'librefinance_banking';
    /** A batch cannot be scheduled further ahead than this. */
    public const MAX_SCHEDULE_AHEAD = 400 * 86400;
    private const PAGE = 50;

    public function __construct(
        private FinanceApi $finance,
        private BankConnectionService $connections,
        private BankProviderRegistry $providers,
        private IDBConnection $db,
        private IUserSession $session,
        private ITimeFactory $time,
        private ISecureRandom $random,
        private IJobList $jobs,
    ) {}

    /**
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    public function create(int $spaceId, int $connectionId, string $description, int $scheduledAt,
        bool $bankScheduling, array $items, string $source = 'manual'): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'payments.prepare');
        return $this->createPrepared($spaceId, $connectionId, $description, $scheduledAt, $bankScheduling, $items, $source);
    }

    /**
     * A draft batch made by an extension module (source module:<appid>) for
     * its payables; the module's own capability was checked by FinanceApi.
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    public function createForModule(int $spaceId, string $moduleId, int $connectionId, string $description,
        int $scheduledAt, bool $bankScheduling, array $items): array {
        if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $moduleId)) {
            throw new DomainException('module_not_found');
        }
        return $this->createPrepared($spaceId, $connectionId, $description, $scheduledAt, $bankScheduling, $items,
            'module:' . $moduleId);
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    private function createPrepared(int $spaceId, int $connectionId, string $description, int $scheduledAt,
        bool $bankScheduling, array $items, string $source): array {
        $uid = $this->uid();
        [$context, $capabilities] = $this->outboundContext($spaceId, $connectionId);
        $description = $this->validHeader($description, $scheduledAt);
        $now = $this->time->getTime();
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->insert('lf_payment_batches')->values([
                'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'connection_id' => $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT),
                'bank_account_id' => $q->createNamedParameter($context->bankAccountId, IQueryBuilder::PARAM_INT),
                'description' => $q->createNamedParameter($description),
                'source' => $q->createNamedParameter($source),
                'status' => $q->createNamedParameter(PaymentBatchPolicy::DRAFT),
                'scheduled_at' => $q->createNamedParameter($scheduledAt, IQueryBuilder::PARAM_INT),
                'bank_scheduling' => $q->createNamedParameter($bankScheduling ? 1 : 0, IQueryBuilder::PARAM_INT),
                'prepared_by' => $q->createNamedParameter($uid),
                'version' => $q->createNamedParameter(1, IQueryBuilder::PARAM_INT),
                'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            ]);
            $q->executeStatement();
            $batchId = $q->getLastInsertId();
            $this->replaceItems($spaceId, $batchId, $context, $capabilities, $items);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->show($spaceId, $batchId);
    }

    /**
     * Replace the header and items of a batch that was not sent yet. A pending
     * or approved batch goes back to draft: its approvals no longer count.
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    public function update(int $spaceId, int $batchId, int $expectedVersion, string $description, int $scheduledAt,
        bool $bankScheduling, array $items): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'payments.prepare');
        $batch = $this->requireBatch($spaceId, $batchId);
        if (!in_array($batch['status'], PaymentBatchPolicy::EDITABLE, true)) {
            throw new DomainException('payment_batch_state_conflict');
        }
        [$context, $capabilities] = $this->outboundContext($spaceId, (int)$batch['connection_id']);
        $description = $this->validHeader($description, $scheduledAt);
        $this->db->beginTransaction();
        try {
            $this->transition($batch, $expectedVersion, PaymentBatchPolicy::DRAFT, [
                'description' => $description, 'scheduled_at' => $scheduledAt, 'bank_scheduling' => $bankScheduling ? 1 : 0,
                'content_hash' => null, 'approved_at' => null, 'last_error' => null,
            ], allowSame: true);
            $this->replaceItems($spaceId, $batchId, $context, $capabilities, $items);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->show($spaceId, $batchId);
    }

    /**
     * Freeze the content for approval: the payables are checked again and the
     * content hash is computed over the stored items.
     * @return array<string,mixed>
     */
    public function submit(int $spaceId, int $batchId, int $expectedVersion): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'payments.prepare');
        $batch = $this->requireBatch($spaceId, $batchId);
        [$context] = $this->outboundContext($spaceId, (int)$batch['connection_id']);
        $items = $this->itemRows($batchId);
        if ($items === []) {
            throw new DomainException('payment_batch_empty');
        }
        foreach ($items as $item) {
            if ((int)$item['amount_cents'] > $this->payableOutstanding($spaceId, $batchId, $item, $context->currency)[0]) {
                throw new DomainException('payment_amount_exceeds_payable');
            }
        }
        $this->requireConfirmedDestinations($spaceId, (string)$batch['source'], $items);
        $hash = PaymentBatchPolicy::contentHash((int)$batch['connection_id'], (int)$batch['bank_account_id'],
            (int)$batch['scheduled_at'], (bool)$batch['bank_scheduling'], $items);
        $this->transition($batch, $expectedVersion, PaymentBatchPolicy::PENDING_APPROVAL, [
            'content_hash' => $hash, 'submission' => (int)$batch['submission'] + 1,
            'submitted_at' => $this->time->getTime(), 'last_error' => null,
        ]);
        return $this->show($spaceId, $batchId);
    }

    /**
     * Approve the exact content the approver saw ($contentHash). When the rule
     * is satisfied the batch is approved and waits for its scheduled time.
     * @return array<string,mixed>
     */
    public function approve(int $spaceId, int $batchId, string $contentHash): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'payments.approve');
        $uid = $this->uid();
        $batch = $this->requireBatch($spaceId, $batchId);
        if ($batch['status'] !== PaymentBatchPolicy::PENDING_APPROVAL) {
            throw new DomainException('payment_batch_state_conflict');
        }
        if (!hash_equals((string)$batch['content_hash'], $contentHash)) {
            throw new DomainException('payment_batch_changed');
        }
        $rule = $this->effectiveRule($spaceId, (int)$batch['connection_id']);
        $approvers = $this->approvers($batch);
        if (!PaymentBatchPolicy::mayApprove($rule, $uid, (string)$batch['prepared_by'], $approvers)) {
            throw new DomainException(in_array($uid, $approvers, true) ? 'payment_already_approved' : 'payment_preparer_cannot_approve');
        }
        $now = $this->time->getTime();
        $this->db->beginTransaction();
        try {
            // Lock the batch row: a concurrent edit or approval waits for this one.
            $current = $this->lockedBatch($spaceId, $batchId);
            if ($current['status'] !== PaymentBatchPolicy::PENDING_APPROVAL
                || !hash_equals((string)$current['content_hash'], $contentHash)
                || (int)$current['submission'] !== (int)$batch['submission']) {
                throw new DomainException('payment_batch_changed');
            }
            $q = $this->db->getQueryBuilder();
            $q->insert('lf_payment_approvals')->values([
                'batch_id' => $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT),
                'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'submission' => $q->createNamedParameter((int)$current['submission'], IQueryBuilder::PARAM_INT),
                'user_id' => $q->createNamedParameter($uid),
                'content_hash' => $q->createNamedParameter($contentHash),
                'approved_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            ]);
            $q->executeStatement();
            $approvers[] = $uid;
            if (PaymentBatchPolicy::isSatisfied($rule, (string)$current['prepared_by'], $approvers, (int)$current['total_cents'])) {
                $this->transition($current, (int)$current['version'], PaymentBatchPolicy::APPROVED, ['approved_at' => $now]);
            } else {
                $this->touch($current);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->jobs->add(PaymentBatchJob::class);
        return $this->show($spaceId, $batchId);
    }

    /** @return array<string,mixed> */
    public function returnToDraft(int $spaceId, int $batchId, int $expectedVersion): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'payments.prepare');
        $batch = $this->requireBatch($spaceId, $batchId);
        $this->transition($batch, $expectedVersion, PaymentBatchPolicy::DRAFT,
            ['content_hash' => null, 'approved_at' => null, 'last_error' => null]);
        return $this->show($spaceId, $batchId);
    }

    /**
     * Cancel what was not sent. Before execution the whole batch is cancelled;
     * while executing only items still pending are cancelled (an item already
     * handed to the bank keeps its course) and the batch ends once every item
     * is final.
     * @return array<string,mixed>
     */
    public function cancel(int $spaceId, int $batchId, int $expectedVersion): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'payments.prepare');
        $uid = $this->uid();
        $batch = $this->requireBatch($spaceId, $batchId);
        if ((int)$batch['version'] !== $expectedVersion) {
            throw new DomainException('payment_batch_version_conflict');
        }
        $this->db->beginTransaction();
        try {
            if (in_array($batch['status'], PaymentBatchPolicy::EDITABLE, true)) {
                $this->transition($batch, $expectedVersion, PaymentBatchPolicy::CANCELLED,
                    ['cancelled_by' => $uid, 'completed_at' => $this->time->getTime()]);
            } elseif ($batch['status'] === PaymentBatchPolicy::EXECUTING) {
                $this->touch($batch, ['cancelled_by' => $uid]);
            } else {
                throw new DomainException('payment_batch_state_conflict');
            }
            $q = $this->db->getQueryBuilder();
            $q->update('lf_payment_batch_items')
                ->set('status', $q->createNamedParameter(OutboundPaymentResult::CANCELLED))
                ->set('failure_code', $q->createNamedParameter('payment_cancelled'))
                ->set('updated_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('batch_id', $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter(PaymentBatchPolicy::ITEM_PENDING)));
            $q->executeStatement();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        if ($batch['status'] === PaymentBatchPolicy::EXECUTING) {
            $this->finishIfFinal($spaceId, $batchId);
        }
        return $this->show($spaceId, $batchId);
    }

    /** @return array{batches:list<array<string,mixed>>,nextAfterId:?int} */
    public function list(int $spaceId, ?string $status = null, int $afterId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'payments.prepare');
        if ($status !== null && !in_array($status, PaymentBatchPolicy::BATCH_STATUSES, true)) {
            throw new DomainException('payment_batch_status_invalid');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_payment_batches')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')->setMaxResults(self::PAGE + 1);
        if ($afterId > 0) {
            $q->andWhere($q->expr()->lt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)));
        }
        if ($status !== null) {
            $q->andWhere($q->expr()->eq('status', $q->createNamedParameter($status)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $next = null;
        if (count($rows) > self::PAGE) {
            array_pop($rows);
            $next = (int)end($rows)['id'];
        }
        return ['batches' => array_map([self::class, 'presentBatch'], $rows), 'nextAfterId' => $next];
    }

    /** @return array<string,mixed> */
    public function show(int $spaceId, int $batchId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'payments.prepare');
        $batch = $this->requireBatch($spaceId, $batchId);
        $rule = $this->effectiveRule($spaceId, (int)$batch['connection_id']);
        $approvals = $this->approvalRows($batch);
        $approvers = array_map(static fn (array $a): string => (string)$a['user_id'], $approvals);
        $uid = $this->session->getUser()?->getUID() ?? '';
        $out = self::presentBatch($batch);
        $out['items'] = array_map([self::class, 'presentItem'], $this->itemRows($batchId));
        $out['approvals'] = array_map(static fn (array $a): array => ['userId' => (string)$a['user_id'],
            'approvedAt' => (int)$a['approved_at']], $approvals);
        $out['rule'] = $rule;
        $out['requiredApprovals'] = PaymentBatchPolicy::requiredApprovals($rule, (int)$batch['total_cents']);
        $out['canApprove'] = $batch['status'] === PaymentBatchPolicy::PENDING_APPROVAL
            && PaymentBatchPolicy::mayApprove($rule, $uid, (string)$batch['prepared_by'], $approvers);
        return $out;
    }

    /** @return array{global:?array<string,mixed>,connections:list<array<string,mixed>>,default:array<string,mixed>} */
    public function rules(int $spaceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'payments.prepare');
        return $this->storedRules($spaceId);
    }

    /**
     * Rules without a workspace session (administrator command only).
     * @return array{global:?array<string,mixed>,connections:list<array<string,mixed>>,default:array<string,mixed>}
     */
    public function storedRules(int $spaceId): array {
        $global = null;
        $connections = [];
        foreach ($this->ruleRows($spaceId) as $row) {
            $rule = self::presentRule($row);
            if ((int)$row['connection_id'] === 0) {
                $global = $rule;
            } else {
                $connections[] = $rule;
            }
        }
        return ['global' => $global, 'connections' => $connections,
            'default' => PaymentBatchPolicy::effectiveRule(null, null)];
    }

    /**
     * Set the workspace's global rule ($connectionId 0) or a connection's
     * override. Exempt users must be members of the workspace.
     * @param list<mixed> $exemptUserIds
     * @return array<string,mixed>
     */
    public function setRule(int $spaceId, int $connectionId, int $requiredApprovals, ?int $twoApprovalsFromCents,
        bool $preparerMayApprove, array $exemptUserIds): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'payments.rules.manage');
        return $this->storeRule($spaceId, $connectionId, $requiredApprovals, $twoApprovalsFromCents,
            $preparerMayApprove, $exemptUserIds, $this->uid());
    }

    /**
     * Administrator path (occ) with no workspace session: same validation and
     * storage, attributed to $actor.
     * @param list<mixed> $exemptUserIds
     * @return array<string,mixed>
     */
    public function setRuleAsAdministrator(int $spaceId, int $connectionId, int $requiredApprovals,
        ?int $twoApprovalsFromCents, bool $preparerMayApprove, array $exemptUserIds, string $actor): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException('space_not_found');
        }
        return $this->storeRule($spaceId, $connectionId, $requiredApprovals, $twoApprovalsFromCents,
            $preparerMayApprove, $exemptUserIds, $actor);
    }

    /** Remove a connection's override (it then follows the global rule) or the global rule (default applies). */
    public function deleteRule(int $spaceId, int $connectionId): void {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'payments.rules.manage');
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->delete('lf_payment_approval_rules')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)));
            if ($q->executeStatement() > 0) {
                $this->auditRule($spaceId, $connectionId, 'payment_approval_rule.deleted', $this->uid());
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Audit entry of an approval rule change; entity_id is the connection
     * (0 for the workspace's global rule), actor_uid the user or "occ".
     */
    private function auditRule(int $spaceId, int $connectionId, string $action, string $actor): void {
        (new WriteService($this->db))->insert('lf_audit', [
            'space_id' => $spaceId, 'actor_uid' => $actor, 'action' => $action,
            'entity' => 'payment_approval_rule', 'entity_id' => $connectionId,
            'occurred_at' => $this->time->getTime(),
        ]);
    }

    /**
     * @param list<mixed> $exemptUserIds
     * @return array<string,mixed>
     */
    private function storeRule(int $spaceId, int $connectionId, int $requiredApprovals, ?int $twoApprovalsFromCents,
        bool $preparerMayApprove, array $exemptUserIds, string $actor): array {
        $rule = PaymentBatchPolicy::validRule($requiredApprovals, $twoApprovalsFromCents, $preparerMayApprove, $exemptUserIds);
        if ($connectionId < 0) {
            throw new DomainException('payment_rule_invalid');
        }
        if ($connectionId > 0) {
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lfb_connections')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)));
            if ($q->executeQuery()->fetchOne() === false) {
                throw new DomainException('connection_not_found');
            }
        }
        if ($rule['exemptUserIds'] !== []) {
            $q = $this->db->getQueryBuilder();
            $q->select('uid')->from('lf_members')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('uid', $q->createNamedParameter($rule['exemptUserIds'], IQueryBuilder::PARAM_STR_ARRAY)));
            $members = array_map('strval', $q->executeQuery()->fetchFirstColumn());
            if (array_diff($rule['exemptUserIds'], $members) !== []) {
                throw new DomainException('payment_rule_exempt_not_member');
            }
        }
        $now = $this->time->getTime();
        $values = [
            'required_approvals' => $rule['requiredApprovals'],
            'two_approvals_from_cents' => $rule['twoApprovalsFromCents'],
            'preparer_may_approve' => $rule['preparerMayApprove'] ? 1 : 0,
            'exempt_user_ids' => json_encode($rule['exemptUserIds'], JSON_THROW_ON_ERROR),
            'updated_by' => $actor,
            'updated_at' => $now,
        ];
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->update('lf_payment_approval_rules')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)));
            foreach ($values as $column => $value) {
                $q->set($column, $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT
                    : ($value === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR)));
            }
            $action = 'payment_approval_rule.updated';
            if ($q->executeStatement() === 0) {
                $q = $this->db->getQueryBuilder();
                $insert = ['space_id' => $spaceId, 'connection_id' => $connectionId, 'created_at' => $now] + $values;
                $q->insert('lf_payment_approval_rules');
                foreach ($insert as $column => $value) {
                    $q->setValue($column, $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT
                        : ($value === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR)));
                }
                $q->executeStatement();
                $action = 'payment_approval_rule.created';
            }
            $this->auditRule($spaceId, $connectionId, $action, $actor);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        foreach ($this->ruleRows($spaceId) as $row) {
            if ((int)$row['connection_id'] === $connectionId) {
                return self::presentRule($row);
            }
        }
        throw new DomainException('payment_rule_invalid');
    }

    /** @return array<string,mixed> the rule that applies to batches of this connection */
    public function effectiveRule(int $spaceId, int $connectionId): array {
        $global = null;
        $connection = null;
        foreach ($this->ruleRows($spaceId) as $row) {
            if ((int)$row['connection_id'] === 0) {
                $global = self::presentRule($row);
            } elseif ((int)$row['connection_id'] === $connectionId) {
                $connection = self::presentRule($row);
            }
        }
        return PaymentBatchPolicy::effectiveRule($global, $connection);
    }

    /** @return list<array<string,mixed>> */
    private function ruleRows(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_payment_approval_rules')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('connection_id', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /**
     * Approvals of the batch's current submission and content hash.
     * @return list<array<string,mixed>>
     */
    public function approvalRows(array $batch): array {
        if ($batch['content_hash'] === null) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('user_id', 'approved_at')->from('lf_payment_approvals')
            ->where($q->expr()->eq('batch_id', $q->createNamedParameter((int)$batch['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('submission', $q->createNamedParameter((int)$batch['submission'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('content_hash', $q->createNamedParameter((string)$batch['content_hash'])))
            ->orderBy('id', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @return list<string> */
    public function approvers(array $batch): array {
        return array_map(static fn (array $a): string => (string)$a['user_id'], $this->approvalRows($batch));
    }

    /** @return list<array<string,mixed>> */
    public function itemRows(int $batchId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_payment_batch_items')
            ->where($q->expr()->eq('batch_id', $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)))
            ->orderBy('position', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @return array<string,mixed> */
    public function requireBatch(int $spaceId, int $batchId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_payment_batches')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('payment_batch_not_found');
        }
        return $row;
    }

    /** Close an executing batch whose items are all final. */
    public function finishIfFinal(int $spaceId, int $batchId): ?string {
        $statuses = array_map(static fn (array $i): string => (string)$i['status'], $this->itemRows($batchId));
        $final = PaymentBatchPolicy::finalStatus($statuses);
        if ($final === null) {
            return null;
        }
        $now = $this->time->getTime();
        $q = $this->db->getQueryBuilder();
        $q->update('lf_payment_batches')
            ->set('status', $q->createNamedParameter($final))
            ->set('completed_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->set('version', $q->createFunction('version + 1'))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter(PaymentBatchPolicy::EXECUTING)));
        $q->executeStatement();
        return $final;
    }

    /**
     * The connection's context and outbound capabilities. Needs a live
     * connection whose provider implements OutboundPaymentProviderInterface.
     * @return array{0:BankConnectionContext,1:list<string>}
     */
    private function outboundContext(int $spaceId, int $connectionId): array {
        $this->connections->requireReadableConnection($spaceId, $connectionId);
        $context = $this->connections->requireExecutionContext($spaceId, $connectionId);
        $provider = $this->providers->provider($context->providerId);
        if (!$provider instanceof OutboundPaymentProviderInterface) {
            throw new DomainException('payments_unsupported');
        }
        try {
            $capabilities = $provider->outboundCapabilities($context);
        } catch (\Throwable) {
            throw new DomainException('payment_provider_unavailable');
        }
        return [$context, array_values(array_filter($capabilities, 'is_string'))];
    }

    private function validHeader(string $description, int $scheduledAt): string {
        $description = trim($description);
        if ($description === '' || !PaymentDestination::isValidName($description)) {
            throw new DomainException('payment_batch_description_invalid');
        }
        if ($scheduledAt < 1 || $scheduledAt > $this->time->getTime() + self::MAX_SCHEDULE_AHEAD) {
            throw new DomainException('payment_batch_schedule_invalid');
        }
        return $description;
    }

    /**
     * Validate every item and store them (new request keys), replacing the
     * batch's previous items, inside the caller's transaction.
     * @param list<array<string,mixed>> $items
     * @param list<string> $capabilities
     */
    private function replaceItems(int $spaceId, int $batchId, BankConnectionContext $context, array $capabilities,
        array $items): void {
        if ($items === [] || count($items) > PaymentBatchPolicy::MAX_ITEMS || !array_is_list($items)) {
            throw new DomainException(count($items) > PaymentBatchPolicy::MAX_ITEMS ? 'payment_batch_too_large' : 'payment_batch_empty');
        }
        $rows = [];
        $payables = [];
        foreach ($items as $position => $input) {
            $row = $this->validItem($spaceId, $batchId, $context, $capabilities, is_array($input) ? $input : [], $position);
            foreach (['obligation_id' => 'o', 'invoice_id' => 'i'] as $column => $prefix) {
                if ($row[$column] !== null) {
                    $key = $prefix . $row[$column];
                    if (isset($payables[$key])) {
                        throw new DomainException('payable_duplicated');
                    }
                    $payables[$key] = true;
                }
            }
            $rows[] = $row;
        }
        $q = $this->db->getQueryBuilder();
        $q->delete('lf_payment_batch_items')
            ->where($q->expr()->eq('batch_id', $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
        $now = $this->time->getTime();
        $total = 0;
        foreach ($rows as $row) {
            $total += (int)$row['amount_cents'];
            $q = $this->db->getQueryBuilder();
            $q->insert('lf_payment_batch_items');
            foreach ($row + ['batch_id' => $batchId, 'space_id' => $spaceId,
                'request_key' => 'LFP' . $this->random->generate(32, ISecureRandom::CHAR_ALPHANUMERIC),
                'status' => PaymentBatchPolicy::ITEM_PENDING, 'attempts' => 0,
                'created_at' => $now, 'updated_at' => $now] as $column => $value) {
                $q->setValue($column, $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT
                    : ($value === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR)));
            }
            $q->executeStatement();
        }
        if ($total > OutboundPayment::MAX_AMOUNT_CENTS) {
            throw new DomainException('payment_amount_invalid');
        }
        $q = $this->db->getQueryBuilder();
        $q->update('lf_payment_batches')
            ->set('item_count', $q->createNamedParameter(count($rows), IQueryBuilder::PARAM_INT))
            ->set('total_cents', $q->createNamedParameter($total, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
    }

    /**
     * @param array<string,mixed> $input
     * @param list<string> $capabilities
     * @return array<string,int|string|null>
     */
    private function validItem(int $spaceId, int $batchId, BankConnectionContext $context, array $capabilities,
        array $input, int $position): array {
        $destination = self::destination($input['destination'] ?? null);
        if (!in_array($destination->method, $capabilities, true)) {
            throw new DomainException('payment_capability_unsupported');
        }
        $description = trim((string)($input['description'] ?? ''));
        if ($description !== '' && !PaymentDestination::isValidName($description)) {
            throw new DomainException('payment_description_invalid');
        }
        $payeeTaxId = isset($input['payeeTaxId']) && $input['payeeTaxId'] !== '' ? (string)$input['payeeTaxId'] : null;
        if ($payeeTaxId !== null && (!BrazilianTaxId::isValid($payeeTaxId)
            || ($destination->holderTaxId !== null && $destination->holderTaxId !== $payeeTaxId))) {
            throw new DomainException('payment_payee_tax_id_invalid');
        }
        $row = [
            'position' => $position,
            'contact_id' => self::optionalId($input['contactId'] ?? null),
            'destination_ref' => self::optionalId($input['destinationRef'] ?? null),
            'destination' => json_encode($destination->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'method' => $destination->method,
            'payee_tax_id' => $payeeTaxId,
            'amount_cents' => isset($input['amountCents']) ? (int)$input['amountCents'] : 0,
            'description' => $description,
            'obligation_id' => self::optionalId($input['obligationId'] ?? null),
            'invoice_id' => self::optionalId($input['invoiceId'] ?? null),
            'counter_account_id' => self::optionalId($input['counterAccountId'] ?? null),
        ];
        if ($row['obligation_id'] !== null && $row['invoice_id'] !== null) {
            throw new DomainException('payable_invalid');
        }
        if ($row['obligation_id'] !== null) {
            // An obligation born from a bill is paid through the bill.
            $q = $this->db->getQueryBuilder();
            $q->select('invoice_id')->from('lf_invoice_obligation_links')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('obligation_id', $q->createNamedParameter($row['obligation_id'], IQueryBuilder::PARAM_INT)));
            $linked = $q->executeQuery()->fetchOne();
            if ($linked !== false) {
                $row['invoice_id'] = (int)$linked;
                $row['obligation_id'] = null;
            }
        }
        if ($row['obligation_id'] !== null || $row['invoice_id'] !== null) {
            [$outstanding, $contactId] = $this->payableOutstanding($spaceId, $batchId, $row, $context->currency);
            if ($row['amount_cents'] === 0) {
                $row['amount_cents'] = $outstanding;
            }
            if ($row['amount_cents'] > $outstanding) {
                throw new DomainException('payment_amount_exceeds_payable');
            }
            $row['contact_id'] ??= $contactId;
            if ($row['counter_account_id'] === null) {
                throw new DomainException('payment_counter_account_required');
            }
            $this->requireCounterAccount($spaceId, (int)$row['counter_account_id'], $context->currency);
        } elseif ($row['counter_account_id'] !== null) {
            throw new DomainException('payable_invalid');
        }
        if ($row['amount_cents'] < 1 || $row['amount_cents'] > OutboundPayment::MAX_AMOUNT_CENTS) {
            throw new DomainException('payment_amount_invalid');
        }
        if ($row['contact_id'] !== null) {
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lf_contacts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($row['contact_id'], IQueryBuilder::PARAM_INT)));
            if ($q->executeQuery()->fetchOne() === false) {
                throw new DomainException('contact_not_found');
            }
        }
        return $row;
    }

    /**
     * An item whose destinationRef names a payee destination of the workspace (of the item's contact, when it
     * has one) that a member sent through the portal and the finance team has not confirmed (or rejected) is
     * refused: payee_destination_unconfirmed. In a module's batch without a contact the reference is the
     * module's own id and is not looked up. The destination data an item carries is what is paid; data typed
     * into an item is the preparer's, whatever a portal destination holds.
     * @param list<array<string,mixed>> $items
     */
    private function requireConfirmedDestinations(int $spaceId, string $source, array $items): void {
        $checked = [];
        foreach ($items as $item) {
            if ($item['destination_ref'] === null) {
                continue;
            }
            $contactId = $item['contact_id'] === null ? null : (int)$item['contact_id'];
            if ($contactId === null && str_starts_with($source, 'module:')) {
                continue;
            }
            $checked[] = [(int)$item['destination_ref'], $contactId];
        }
        if ($checked === []) {
            return;
        }
        // One query per 500 references, so a batch of thousands of items stays cheap to submit.
        $rows = [];
        foreach (array_chunk(array_values(array_unique(array_column($checked, 0))), 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'contact_id', 'source', 'confirmed_at', 'rejected_by')->from('lf_payee_destinations')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $rows[(int)$row['id']] = $row;
            }
        }
        foreach ($checked as [$ref, $contactId]) {
            $row = $rows[$ref] ?? null;
            if ($row === null || ($contactId !== null && (int)$row['contact_id'] !== $contactId)) {
                continue;
            }
            if (PayeeDestinations::status($row) !== PayeeDestinations::STATUS_CONFIRMED) {
                throw new DomainException('payee_destination_unconfirmed');
            }
        }
    }

    /** @param mixed $input */
    public static function destination(mixed $input): PaymentDestination {
        if (!is_array($input)) {
            throw new DomainException('invalid_payment_destination');
        }
        $field = static function (string $name) use ($input): ?string {
            $value = $input[$name] ?? null;
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_string($value) && !is_int($value)) {
                throw new DomainException('invalid_payment_destination');
            }
            return (string)$value;
        };
        try {
            return new PaymentDestination((string)$field('method'), $field('keyType'), $field('key'), $field('ispb'),
                $field('bankCode'), $field('branch'), $field('account'), $field('accountDigit'), $field('accountType'),
                $field('holderName'), $field('holderTaxId'));
        } catch (InvalidArgumentException $e) {
            throw new DomainException($e->getMessage());
        }
    }

    private static function optionalId(mixed $value): ?int {
        if ($value === null || $value === '' || $value === 0) {
            return null;
        }
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new DomainException('payable_invalid');
        }
        $id = (int)$value;
        if ($id < 1) {
            throw new DomainException('payable_invalid');
        }
        return $id;
    }

    /**
     * Amount still open on the payable of an item, and its contact. The payable
     * must be an open payable of the workspace in the connection's currency,
     * and no other live batch may be paying it.
     * @param array<string,mixed> $item
     * @return array{0:int,1:?int}
     */
    public function payableOutstanding(int $spaceId, int $batchId, array $item, string $currency): array {
        $obligationId = $item['obligation_id'] === null ? null : (int)$item['obligation_id'];
        $invoiceId = $item['invoice_id'] === null ? null : (int)$item['invoice_id'];
        if ($obligationId === null && $invoiceId === null) {
            return [PHP_INT_MAX, null];
        }
        $q = $this->db->getQueryBuilder();
        if ($obligationId !== null) {
            $q->select('kind', 'status', 'currency', 'amount_minor', 'paid_minor', 'contact_id')->from('lfob_obligations')
                ->where($q->expr()->eq('id', $q->createNamedParameter($obligationId, IQueryBuilder::PARAM_INT)));
        } else {
            $q->select('kind', 'status', 'currency', 'total_minor', 'paid_minor', 'contact_id', 'tax_minor', 'withheld_minor')
                ->from('lfi_invoices')
                ->where($q->expr()->eq('id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        }
        $q->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('payable_not_found');
        }
        if ($obligationId !== null) {
            if ($row['kind'] !== 'payable' || !in_array($row['status'], ['open', 'partial'], true)) {
                throw new DomainException('payable_not_open');
            }
            $outstanding = (int)$row['amount_minor'] - (int)$row['paid_minor'];
        } else {
            if ($row['kind'] !== 'bill' || !in_array($row['status'], ['issued', 'partially_paid'], true)) {
                throw new DomainException('payable_not_open');
            }
            // total_minor is already net of withholdings. A bill with tax or withholdings is paid, but its
            // cash settlement is left to the operator (settlement_error invoice_tax_allocation_required).
            $h = $this->db->getQueryBuilder();
            $h->select('source_paid_minor')->from('lfi_bill_origins')
                ->where($h->expr()->eq('space_id', $h->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($h->expr()->eq('invoice_id', $h->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
            $historical = $h->executeQuery()->fetchOne();
            $outstanding = (int)$row['total_minor'] - (int)$row['paid_minor'] - ($historical === false ? 0 : (int)$historical);
        }
        if ((string)$row['currency'] !== $currency) {
            throw new DomainException('payment_currency_mismatch');
        }
        if ($outstanding < 1) {
            throw new DomainException('payable_not_open');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('i.id')->from('lf_payment_batch_items', 'i')
            ->innerJoin('i', 'lf_payment_batches', 'b', 'b.id = i.batch_id')
            ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->neq('i.batch_id', $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->neq('b.status', $q->createNamedParameter(PaymentBatchPolicy::CANCELLED)))
            ->andWhere($q->expr()->notIn('i.status', $q->createNamedParameter(
                [OutboundPaymentResult::FAILED, OutboundPaymentResult::CANCELLED], IQueryBuilder::PARAM_STR_ARRAY)))
            ->setMaxResults(1);
        if ($obligationId !== null) {
            $q->andWhere($q->expr()->eq('i.obligation_id', $q->createNamedParameter($obligationId, IQueryBuilder::PARAM_INT)));
        } else {
            $q->andWhere($q->expr()->eq('i.invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        }
        // A paid item settles the payable; until then it still holds it.
        $q->andWhere($q->expr()->isNull('i.settled_journal_id'));
        if ($q->executeQuery()->fetchOne() !== false) {
            throw new DomainException('payable_in_other_batch');
        }
        return [$outstanding, $row['contact_id'] === null ? null : (int)$row['contact_id']];
    }

    private function requireCounterAccount(int $spaceId, int $accountId, string $currency): void {
        $q = $this->db->getQueryBuilder();
        $q->select('currency', 'active', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false || !(bool)$row['active'] || (bool)$row['is_bank'] || (string)$row['currency'] !== $currency) {
            throw new DomainException('payment_account_not_found');
        }
    }

    /**
     * Compare-and-set on status and version. With $allowSame a batch already
     * in $to (draft edited again) only gets its new values.
     * @param array<string,mixed> $batch
     * @param array<string,int|string|null> $values
     */
    private function transition(array $batch, int $expectedVersion, string $to, array $values = [], bool $allowSame = false): void {
        if ((int)$batch['version'] !== $expectedVersion) {
            throw new DomainException('payment_batch_version_conflict');
        }
        if (!($allowSame && $batch['status'] === $to)) {
            PaymentBatchPolicy::requireTransition((string)$batch['status'], $to);
        }
        $q = $this->db->getQueryBuilder();
        $q->update('lf_payment_batches')
            ->set('status', $q->createNamedParameter($to))
            ->set('version', $q->createNamedParameter($expectedVersion + 1, IQueryBuilder::PARAM_INT))
            ->set('updated_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter((int)$batch['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('version', $q->createNamedParameter($expectedVersion, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter((string)$batch['status'])));
        foreach ($values as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT
                : ($value === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR)));
        }
        if ($q->executeStatement() !== 1) {
            throw new DomainException('payment_batch_version_conflict');
        }
    }

    /**
     * New version without a status change.
     * @param array<string,mixed> $batch
     * @param array<string,int|string|null> $values
     */
    private function touch(array $batch, array $values = []): void {
        $this->transition($batch, (int)$batch['version'], (string)$batch['status'], $values, true);
    }

    /** @return array<string,mixed> */
    private function lockedBatch(int $spaceId, int $batchId): array {
        // A no-op write takes the row lock on every supported database (SQLite locks the file).
        $q = $this->db->getQueryBuilder();
        $q->update('lf_payment_batches')
            ->set('version', 'version')
            ->where($q->expr()->eq('id', $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
        return $this->requireBatch($spaceId, $batchId);
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null) {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }

    /** @return array<string,mixed> */
    public static function presentBatch(array $r): array {
        return ['id' => (int)$r['id'], 'connectionId' => (int)$r['connection_id'],
            'bankAccountId' => (int)$r['bank_account_id'], 'description' => (string)$r['description'],
            'source' => (string)$r['source'], 'status' => (string)$r['status'],
            'scheduledAt' => (int)$r['scheduled_at'], 'bankScheduling' => (bool)$r['bank_scheduling'],
            'itemCount' => (int)$r['item_count'], 'totalCents' => (int)$r['total_cents'],
            'contentHash' => $r['content_hash'] === null ? null : (string)$r['content_hash'],
            'preparedBy' => (string)$r['prepared_by'],
            'submittedAt' => $r['submitted_at'] === null ? null : (int)$r['submitted_at'],
            'approvedAt' => $r['approved_at'] === null ? null : (int)$r['approved_at'],
            'startedAt' => $r['started_at'] === null ? null : (int)$r['started_at'],
            'completedAt' => $r['completed_at'] === null ? null : (int)$r['completed_at'],
            'cancelledBy' => $r['cancelled_by'] === null ? null : (string)$r['cancelled_by'],
            'lastError' => $r['last_error'] === null ? null : (string)$r['last_error'],
            'version' => (int)$r['version'], 'createdAt' => (int)$r['created_at'], 'updatedAt' => (int)$r['updated_at']];
    }

    /** @return array<string,mixed> */
    public static function presentItem(array $r): array {
        $destination = json_decode((string)$r['destination'], true, 4, JSON_THROW_ON_ERROR);
        return ['id' => (int)$r['id'], 'position' => (int)$r['position'],
            'contactId' => $r['contact_id'] === null ? null : (int)$r['contact_id'],
            'destinationRef' => $r['destination_ref'] === null ? null : (int)$r['destination_ref'],
            'destination' => $destination,
            'destinationMasked' => self::destination($destination)->masked(),
            'payeeTaxId' => $r['payee_tax_id'] === null ? null : (string)$r['payee_tax_id'],
            'amountCents' => (int)$r['amount_cents'], 'description' => (string)($r['description'] ?? ''),
            'obligationId' => $r['obligation_id'] === null ? null : (int)$r['obligation_id'],
            'invoiceId' => $r['invoice_id'] === null ? null : (int)$r['invoice_id'],
            'counterAccountId' => $r['counter_account_id'] === null ? null : (int)$r['counter_account_id'],
            'requestKey' => (string)$r['request_key'], 'status' => (string)$r['status'],
            'bankReference' => $r['bank_reference'] === null ? null : (string)$r['bank_reference'],
            'failureCode' => $r['failure_code'] === null ? null : (string)$r['failure_code'],
            'bankMessage' => $r['bank_message'] === null ? null : (string)$r['bank_message'],
            'paidAt' => $r['paid_at'] === null ? null : (int)$r['paid_at'],
            'settledJournalId' => $r['settled_journal_id'] === null ? null : (int)$r['settled_journal_id'],
            'receiptNumber' => $r['receipt_number'] === null ? null : (string)$r['receipt_number'],
            'settlementError' => $r['settlement_error'] === null ? null : (string)$r['settlement_error'],
            'attempts' => (int)$r['attempts'], 'updatedAt' => (int)$r['updated_at']];
    }

    /** @return array<string,mixed> */
    public static function presentRule(array $r): array {
        $exempt = json_decode((string)$r['exempt_user_ids'], true);
        return ['connectionId' => (int)$r['connection_id'] === 0 ? null : (int)$r['connection_id'],
            'requiredApprovals' => (int)$r['required_approvals'],
            'twoApprovalsFromCents' => $r['two_approvals_from_cents'] === null ? null : (int)$r['two_approvals_from_cents'],
            'preparerMayApprove' => (bool)$r['preparer_may_approve'],
            'exemptUserIds' => is_array($exempt) ? array_values(array_map('strval', $exempt)) : [],
            'updatedBy' => (string)$r['updated_by'], 'updatedAt' => (int)$r['updated_at']];
    }
}
