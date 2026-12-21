<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\PaymentWorkflowService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;

/**
 * Sends approved payment batches through the connection's
 * OutboundPaymentProviderInterface, one item at a time, and follows them until
 * every item is final.
 *
 * Safety:
 *  - a batch is processed under a lease (lock_token, locked_until) taken by an
 *    atomic update, so concurrent cron runs never work on the same batch;
 *  - before the first send the approvals are checked again against the current
 *    rule and the approvers' current rights, the content hash is recomputed and
 *    the connection must still be active;
 *  - an item is marked `sent` by an atomic pending -> sent update BEFORE the
 *    bank call (insert-before-send), and always carries the same request key;
 *  - payment_unknown (and any unexpected answer) leaves the item `unknown`: it is
 *    only resolved by paymentStatus(), never sent again blindly;
 *  - a paid item linked to a payable is settled through PaymentWorkflowService
 *    with an operation key derived from its request key (idempotent), as the
 *    approver who completed the approval.
 */
class PaymentBatchExecutor {
    /** Lease of one run on a batch. */
    public const LEASE_SECONDS = 900;
    /** A run stops sending after this many seconds; the next run continues. */
    public const RUN_SECONDS = 240;
    private const DUE_BATCHES = 10;

    public function __construct(
        private PaymentBatchService $batches,
        private BankConnectionService $connections,
        private BankProviderRegistry $providers,
        private PaymentWorkflowService $workflow,
        private FinanceApi $finance,
        private IDBConnection $db,
        private IUserSession $session,
        private IUserManager $users,
        private ITimeFactory $time,
        private ISecureRandom $random,
        private ?BankCalendar $calendar = null,
    ) {}

    /** Autowired; resolved lazily so older manual constructions stay valid. */
    private function calendar(): BankCalendar {
        return $this->calendar ??= \OCP\Server::get(BankCalendar::class);
    }

    /**
     * One scheduled pass: approved batches whose moment came (or that the bank
     * may schedule) and batches still executing.
     * @return array{batches:int,sent:int,codes:list<string>}
     */
    public function runDue(): array {
        $now = $this->time->getTime();
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_payment_batches')
            ->where($q->expr()->orX(
                $q->expr()->andX(
                    $q->expr()->eq('status', $q->createNamedParameter(PaymentBatchPolicy::APPROVED)),
                    $q->expr()->orX(
                        $q->expr()->lte('scheduled_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)),
                        $q->expr()->eq('bank_scheduling', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)))),
                $q->expr()->eq('status', $q->createNamedParameter(PaymentBatchPolicy::EXECUTING))))
            // Least recently run first, so batches that stay open (waiting for the bank signature, an
            // unknown outcome, a stopped connection) never starve newer ones.
            ->orderBy('last_run_at', 'ASC')->addOrderBy('scheduled_at', 'ASC')->addOrderBy('id', 'ASC')
            ->setMaxResults(self::DUE_BATCHES);
        $summary = ['batches' => 0, 'sent' => 0, 'codes' => []];
        $deadline = $now + self::RUN_SECONDS;
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            if ($this->time->getTime() >= $deadline) {
                break;
            }
            $result = $this->withLease((int)$row['space_id'], (int)$row['id'],
                fn (string $token): array => $this->process((int)$row['space_id'], (int)$row['id'], $token, true, $deadline));
            if ($result === null) {
                continue;
            }
            $summary['batches']++;
            $summary['sent'] += $result['sent'];
            if ($result['code'] !== null) {
                $summary['codes'][] = $result['code'];
            }
        }
        $summary['codes'] = array_values(array_unique($summary['codes']));
        return $summary;
    }

    /**
     * Ask the bank about every item not final yet, settle paid items whose
     * settlement is missing and close the batch when everything is final.
     * Never sends a pending item.
     * @return array<string,mixed>
     */
    public function refresh(int $spaceId, int $batchId): array {
        $this->finance->requireModuleCapability($spaceId, PaymentBatchService::MODULE, 'payments.prepare');
        $this->batches->requireBatch($spaceId, $batchId);
        $done = $this->withLease($spaceId, $batchId,
            fn (string $token): array => $this->process($spaceId, $batchId, $token, false, $this->time->getTime() + 60),
            true);
        if ($done === null) {
            throw new DomainException('payment_batch_busy');
        }
        return $this->batches->show($spaceId, $batchId);
    }

    /**
     * @param callable(string):array{sent:int,code:?string} $work
     * @return array{sent:int,code:?string}|null null when another run holds the batch
     */
    private function withLease(int $spaceId, int $batchId, callable $work, bool $anyStatus = false): ?array {
        $token = $this->random->generate(32, ISecureRandom::CHAR_ALPHANUMERIC);
        $now = $this->time->getTime();
        $q = $this->db->getQueryBuilder();
        $q->update('lf_payment_batches')
            ->set('lock_token', $q->createNamedParameter($token))
            ->set('locked_until', $q->createNamedParameter($now + self::LEASE_SECONDS, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->orX($q->expr()->isNull('locked_until'),
                $q->expr()->lt('locked_until', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))));
        if (!$anyStatus) {
            $q->andWhere($q->expr()->in('status', $q->createNamedParameter(
                [PaymentBatchPolicy::APPROVED, PaymentBatchPolicy::EXECUTING], IQueryBuilder::PARAM_STR_ARRAY)));
        }
        if ($q->executeStatement() !== 1) {
            return null;
        }
        try {
            return $work($token);
        } finally {
            $q = $this->db->getQueryBuilder();
            $q->update('lf_payment_batches')
                ->set('lock_token', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('locked_until', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('last_run_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('lock_token', $q->createNamedParameter($token)));
            $q->executeStatement();
        }
    }

    /** @return array{sent:int,code:?string} */
    private function process(int $spaceId, int $batchId, string $token, bool $send, int $deadline): array {
        $batch = $this->batches->requireBatch($spaceId, $batchId);
        $status = (string)$batch['status'];
        if (in_array($status, [PaymentBatchPolicy::DRAFT, PaymentBatchPolicy::PENDING_APPROVAL, PaymentBatchPolicy::CANCELLED], true)) {
            return ['sent' => 0, 'code' => null];
        }
        try {
            // Session-free gate of unattended runs: active workspace and connection, enabled provider app.
            $context = $this->connections->requireScheduledExecutionContext($spaceId, (int)$batch['connection_id']);
        } catch (DomainException $e) {
            return $this->stopped($batch, $e->getMessage());
        }
        $provider = $this->providers->provider($context->providerId);
        if (!$provider instanceof OutboundPaymentProviderInterface) {
            return $this->stopped($batch, 'payments_unsupported');
        }
        try {
            $capabilities = $provider->outboundCapabilities($context);
        } catch (\Throwable) {
            return $this->stopped($batch, OutboundPaymentException::PAYMENT_PROVIDER_UNAVAILABLE);
        }
        $actor = null;
        if ($status === PaymentBatchPolicy::APPROVED) {
            if (!$send) {
                return ['sent' => 0, 'code' => null];
            }
            $bankZone = $this->calendar()->zone($spaceId, $context->providerId);
            $mode = PaymentBatchPolicy::sendMode((int)$batch['scheduled_at'], $this->time->getTime(),
                (bool)$batch['bank_scheduling'], $capabilities, $bankZone);
            if ($mode === 'wait') {
                return ['sent' => 0, 'code' => null];
            }
            $actor = $this->recheckApproval($batch);
            if ($actor === null) {
                return ['sent' => 0, 'code' => 'payment_approval_insufficient'];
            }
            $q = $this->db->getQueryBuilder();
            $q->update('lf_payment_batches')
                ->set('status', $q->createNamedParameter(PaymentBatchPolicy::EXECUTING))
                ->set('started_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
                ->set('updated_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
                ->set('last_error', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('version', $q->createFunction('version + 1'))
                ->where($q->expr()->eq('id', $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter(PaymentBatchPolicy::APPROVED)))
                ->andWhere($q->expr()->eq('lock_token', $q->createNamedParameter($token)));
            if ($q->executeStatement() !== 1) {
                return ['sent' => 0, 'code' => null];
            }
            $batch = $this->batches->requireBatch($spaceId, $batchId);
        }
        $actor ??= $this->settlementActor($batch);
        $code = null;
        $sent = 0;
        // Ask the bank first about everything already handed to it, within the same deadline as the
        // sends: a large batch is followed over several runs. Least recently updated first, so the
        // items a run did not reach are asked first by the next one.
        $polled = array_values(array_filter($this->batches->itemRows($batchId),
            static fn (array $item): bool => in_array($item['status'], PaymentBatchPolicy::ITEM_POLLED, true)));
        usort($polled, static fn (array $x, array $y): int =>
            [(int)$x['updated_at'], (int)$x['position']] <=> [(int)$y['updated_at'], (int)$y['position']]);
        foreach ($polled as $item) {
            if ($this->time->getTime() >= $deadline) {
                break;
            }
            $outcome = self::pollOne($provider, $context, (string)$item['request_key'],
                $item['bank_reference'] === null ? null : (string)$item['bank_reference']);
            $this->applyPoll($item, $outcome);
            if ($outcome['action'] === 'stop') {
                $code = $outcome['code'];
                break;
            }
        }
        if ($send && $code === null && $batch['status'] === PaymentBatchPolicy::EXECUTING) {
            $bankZone = $this->calendar()->zone($spaceId, $context->providerId);
            $mode = PaymentBatchPolicy::sendMode((int)$batch['scheduled_at'], $this->time->getTime(),
                (bool)$batch['bank_scheduling'], $capabilities, $bankZone);
            if ($mode !== 'wait') {
                $scheduledFor = $mode === 'bank'
                    ? (new DateTimeImmutable('@' . (int)$batch['scheduled_at']))->setTimezone($bankZone)
                    : null;
                foreach ($this->batches->itemRows($batchId) as $item) {
                    if ($item['status'] !== PaymentBatchPolicy::ITEM_PENDING) {
                        continue;
                    }
                    if ($this->time->getTime() >= $deadline) {
                        break;
                    }
                    $result = $this->sendItem($batch, $item, $provider, $context, $capabilities, $scheduledFor);
                    $sent += $result === 'sent' ? 1 : 0;
                    if (!in_array($result, ['sent', 'failed', 'skipped', 'retry'], true)) {
                        $code = $result;
                        break;
                    }
                }
            }
        }
        $this->settlePaid($batch, $actor, !$send);
        $this->setLastError($batchId, $code);
        if ($batch['status'] === PaymentBatchPolicy::EXECUTING) {
            $this->batches->finishIfFinal($spaceId, $batchId);
        }
        return ['sent' => $sent, 'code' => $code];
    }

    /**
     * Send one pending item. Returns 'sent' (handed to the bank, whatever the
     * answer), 'failed', 'skipped' (taken by someone else), 'retry' (never
     * reached the bank: pending again for the next run) or the code that stops
     * this run.
     * @param list<string> $capabilities
     */
    private function sendItem(array $batch, array $item, OutboundPaymentProviderInterface $provider,
        BankConnectionContext $context, array $capabilities, ?DateTimeImmutable $scheduledFor): string {
        $spaceId = (int)$batch['space_id'];
        $itemId = (int)$item['id'];
        // A payable settled meanwhile (by hand or elsewhere) must not be paid again.
        try {
            $outstanding = $this->batches->payableOutstanding($spaceId, (int)$batch['id'], $item, $context->currency)[0];
            if ((int)$item['amount_cents'] > $outstanding) {
                throw new DomainException('payment_amount_exceeds_payable');
            }
        } catch (DomainException $e) {
            $this->markFailed($itemId, PaymentBatchPolicy::ITEM_PENDING, $e->getMessage());
            return 'failed';
        }
        try {
            $destination = PaymentBatchService::destination(json_decode((string)$item['destination'], true, 4, JSON_THROW_ON_ERROR));
            $payment = new OutboundPayment((string)$item['request_key'], (int)$item['amount_cents'], $destination,
                (string)($item['description'] ?? ''), $item['payee_tax_id'] === null ? null : (string)$item['payee_tax_id'],
                $scheduledFor);
        } catch (DomainException|InvalidArgumentException|\JsonException) {
            $this->markFailed($itemId, PaymentBatchPolicy::ITEM_PENDING, 'invalid_outbound_payment');
            return 'failed';
        }
        if (!in_array($destination->method, $capabilities, true)) {
            $this->markFailed($itemId, PaymentBatchPolicy::ITEM_PENDING, OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED);
            return 'failed';
        }
        $check = self::payeeCheck($provider, $context, $destination, $payment->payeeTaxId, $capabilities);
        if ($check['action'] === 'failed') {
            $this->markFailed($itemId, PaymentBatchPolicy::ITEM_PENDING, (string)$check['code']);
            return 'failed';
        }
        if ($check['action'] === 'stop') {
            return (string)$check['code'];
        }
        // Insert-before-send: only the run that moves the item from pending to sent calls the bank.
        $q = $this->db->getQueryBuilder();
        $q->update('lf_payment_batch_items')
            ->set('status', $q->createNamedParameter(OutboundPaymentResult::SENT))
            ->set('attempts', $q->createFunction('attempts + 1'))
            ->set('updated_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter(PaymentBatchPolicy::ITEM_PENDING)));
        if ($q->executeStatement() !== 1) {
            return 'skipped';
        }
        $outcome = self::sendOne($provider, $context, $payment);
        $attempts = (int)$item['attempts'] + 1;
        switch ($outcome['action']) {
            case 'result':
                $this->applyResult($itemId, $outcome['result']);
                return 'sent';
            case 'failed':
                $this->markFailed($itemId, OutboundPaymentResult::SENT, (string)$outcome['code']);
                return 'failed';
            case 'retry':
            case 'stop':
                if ($attempts >= PaymentBatchPolicy::MAX_ATTEMPTS) {
                    $this->markFailed($itemId, OutboundPaymentResult::SENT, (string)$outcome['code']);
                    return 'failed';
                }
                $this->setItemStatus($itemId, [OutboundPaymentResult::SENT], PaymentBatchPolicy::ITEM_PENDING, null);
                // Nothing reached the bank: this item waits for the next run, the others go on;
                // a rate limit or refused access stops the run.
                return $outcome['action'] === 'retry' ? 'retry' : (string)$outcome['code'];
            default:
                $this->setItemStatus($itemId, [OutboundPaymentResult::SENT], PaymentBatchPolicy::ITEM_UNKNOWN, (string)$outcome['code']);
                return 'sent';
        }
    }

    /**
     * Call sendPayment() and say what it means.
     * @return array{action:'result'|'retry'|'stop'|'failed'|'unknown',result:?OutboundPaymentResult,code:?string}
     */
    public static function sendOne(OutboundPaymentProviderInterface $provider, BankConnectionContext $context,
        OutboundPayment $payment): array {
        try {
            $result = $provider->sendPayment($context, $payment);
        } catch (\Throwable $e) {
            $code = OutboundPaymentException::normalize($e, true)->code();
            return ['action' => PaymentBatchPolicy::sendFailure($code), 'result' => null, 'code' => $code];
        }
        if (!$result instanceof OutboundPaymentResult || $result->requestKey !== $payment->requestKey) {
            return ['action' => 'unknown', 'result' => null, 'code' => 'payment_unconfirmed'];
        }
        return ['action' => 'result', 'result' => $result, 'code' => null];
    }

    /**
     * Call paymentStatus() and say what it means: the bank's state, 'retry'
     * (the bank has no payment with this key: the same key may be sent again),
     * 'stop' (rate limited: ask no more in this run) or 'keep' (ask later).
     * @return array{action:'result'|'retry'|'stop'|'keep',result:?OutboundPaymentResult,code:?string}
     */
    public static function pollOne(OutboundPaymentProviderInterface $provider, BankConnectionContext $context,
        string $requestKey, ?string $bankReference): array {
        try {
            $result = $provider->paymentStatus($context, $requestKey, $bankReference);
        } catch (\Throwable $e) {
            $code = OutboundPaymentException::normalize($e, false)->code();
            return ['action' => match ($code) {
                OutboundPaymentException::PAYMENT_NOT_SENT => 'retry',
                OutboundPaymentException::PAYMENT_RATE_LIMITED => 'stop',
                default => 'keep',
            }, 'result' => null, 'code' => $code];
        }
        if (!$result instanceof OutboundPaymentResult || $result->requestKey !== $requestKey) {
            return ['action' => 'keep', 'result' => null, 'code' => OutboundPaymentException::PAYMENT_PROVIDER_UNAVAILABLE];
        }
        return ['action' => 'result', 'result' => $result, 'code' => null];
    }

    /**
     * Before paying a Pix key with an expected payee, ask the DICT (when the
     * provider can) whether the key belongs to that tax id.
     * @param list<string> $capabilities
     * @return array{action:'ok'|'failed'|'stop',code:?string}
     */
    public static function payeeCheck(OutboundPaymentProviderInterface $provider, BankConnectionContext $context,
        PaymentDestination $destination, ?string $payeeTaxId, array $capabilities): array {
        if ($destination->method !== PaymentDestination::PIX_KEY || $payeeTaxId === null
            || !in_array(OutboundPayment::CAPABILITY_PIX_KEY_LOOKUP, $capabilities, true)) {
            return ['action' => 'ok', 'code' => null];
        }
        try {
            $owner = $provider->lookupPixKey($context, (string)$destination->keyType, (string)$destination->key);
        } catch (\Throwable $e) {
            $code = OutboundPaymentException::normalize($e, false)->code();
            return match ($code) {
                OutboundPaymentException::PIX_KEY_NOT_FOUND => ['action' => 'failed', 'code' => $code],
                OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED => ['action' => 'ok', 'code' => null],
                default => ['action' => 'stop', 'code' => $code],
            };
        }
        if (!$owner instanceof PixKeyOwner || !$owner->matchesTaxId($payeeTaxId)) {
            return ['action' => 'failed', 'code' => 'payment_payee_mismatch'];
        }
        return ['action' => 'ok', 'code' => null];
    }

    /** @param array{action:string,result:?OutboundPaymentResult,code:?string} $outcome */
    private function applyPoll(array $item, array $outcome): void {
        if ($outcome['action'] === 'result') {
            $this->applyResult((int)$item['id'], $outcome['result']);
        } elseif ($outcome['action'] === 'retry') {
            // The bank has nothing under this key: the next run sends it again with the same key.
            $this->setItemStatus((int)$item['id'], PaymentBatchPolicy::ITEM_POLLED, PaymentBatchPolicy::ITEM_PENDING, null);
        }
    }

    private function applyResult(int $itemId, OutboundPaymentResult $result): void {
        $now = $this->time->getTime();
        $q = $this->db->getQueryBuilder();
        $q->update('lf_payment_batch_items')
            ->set('status', $q->createNamedParameter($result->status))
            ->set('bank_message', $q->createNamedParameter($result->bankMessage))
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
            // A late or concurrent answer never overwrites a final state.
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(PaymentBatchPolicy::ITEM_POLLED, IQueryBuilder::PARAM_STR_ARRAY)));
        if ($result->bankReference !== null) {
            $q->set('bank_reference', $q->createNamedParameter($result->bankReference));
        }
        if (in_array($result->status, [OutboundPaymentResult::FAILED, OutboundPaymentResult::CANCELLED], true)) {
            $q->set('failure_code', $q->createNamedParameter($result->failureCode
                ?? ($result->status === OutboundPaymentResult::FAILED ? OutboundPaymentException::PAYMENT_REJECTED : 'payment_cancelled')));
        } else {
            $q->set('failure_code', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
        }
        if ($result->status === OutboundPaymentResult::PAID) {
            $q->set('paid_at', $q->createNamedParameter($result->paidAt?->getTimestamp() ?? $now, IQueryBuilder::PARAM_INT));
        }
        $q->executeStatement();
    }

    /** @param list<string>|string $from */
    private function markFailed(int $itemId, array|string $from, string $code): void {
        $this->setItemStatus($itemId, (array)$from, OutboundPaymentResult::FAILED, $code);
    }

    /** @param list<string> $from */
    private function setItemStatus(int $itemId, array $from, string $to, ?string $code): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lf_payment_batch_items')
            ->set('status', $q->createNamedParameter($to))
            ->set('failure_code', $q->createNamedParameter($code))
            ->set('updated_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));
        $q->executeStatement();
    }

    /**
     * Settle each paid item linked to a payable that has no settlement yet. A
     * failed settlement is kept as settlement_error; the scheduled run only
     * retries items without one, a manual refresh retries every item.
     */
    private function settlePaid(array $batch, ?string $actor, bool $retryErrors): void {
        foreach ($this->batches->itemRows((int)$batch['id']) as $item) {
            if ($item['status'] !== OutboundPaymentResult::PAID || $item['settled_journal_id'] !== null
                || ($item['obligation_id'] === null && $item['invoice_id'] === null)
                || ($item['settlement_error'] !== null && !$retryErrors)) {
                continue;
            }
            $error = null;
            $settled = null;
            $user = $actor === null ? null : $this->users->get($actor);
            if ($user === null || !$user->isEnabled()) {
                $error = 'actor_unavailable';
            } else {
                $previous = $this->session->getUser();
                $this->session->setUser($user);
                try {
                    $settled = $this->settle($batch, $item);
                } catch (DomainException $e) {
                    $error = substr($e->getMessage(), 0, 64);
                } catch (\Throwable) {
                    $error = 'settlement_failed';
                } finally {
                    $this->session->setUser($previous);
                }
            }
            $q = $this->db->getQueryBuilder();
            $q->update('lf_payment_batch_items')
                ->set('settlement_error', $q->createNamedParameter($error))
                ->set('updated_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter((int)$item['id'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNull('settled_journal_id'));
            if ($settled !== null) {
                $q->set('settled_journal_id', $q->createNamedParameter((int)$settled['journalId'], IQueryBuilder::PARAM_INT))
                    ->set('receipt_number', $q->createNamedParameter($settled['receiptNumber'] === null ? null : (string)$settled['receiptNumber']));
            }
            $q->executeStatement();
        }
    }

    /**
     * The cash settlement of one paid item, on its payment date (bank
     * timezone), from the batch's bank account. Idempotent by the operation
     * key derived from the item's request key.
     * @return array<string,mixed>
     */
    private function settle(array $batch, array $item): array {
        $paidOn = $this->calendar()->dateOf((int)($item['paid_at'] ?? $this->time->getTime()),
            (int)$batch['space_id'], $this->connections->executionContext((int)$batch['space_id'], (int)$batch['connection_id'])?->providerId);
        $key = self::operationKey((string)$item['request_key']);
        if ($item['invoice_id'] !== null) {
            return $this->workflow->forInvoice((int)$batch['space_id'], (int)$item['invoice_id'],
                (int)$batch['bank_account_id'], (int)$item['counter_account_id'], (int)$item['amount_cents'], $paidOn, $key);
        }
        return $this->workflow->forObligation((int)$batch['space_id'], (int)$item['obligation_id'],
            (int)$batch['bank_account_id'], (int)$item['counter_account_id'], (int)$item['amount_cents'], $paidOn, $key);
    }

    /** Settlement operation key of an item (PaymentWorkflowService accepts 12-55 of A-Za-z0-9_.:-). */
    public static function operationKey(string $requestKey): string {
        return 'lfbatch:' . $requestKey;
    }

    /**
     * The approver whose approval completed the rule, or null after taking the
     * batch back to pending_approval (an approver lost payments.approve, or the
     * rule became stricter) or to draft (the stored content no longer matches
     * its hash).
     */
    private function recheckApproval(array $batch): ?string {
        $spaceId = (int)$batch['space_id'];
        $items = $this->batches->itemRows((int)$batch['id']);
        $hash = PaymentBatchPolicy::contentHash((int)$batch['connection_id'], (int)$batch['bank_account_id'],
            (int)$batch['scheduled_at'], (bool)$batch['bank_scheduling'], $items);
        if ($batch['content_hash'] === null || !hash_equals((string)$batch['content_hash'], $hash)) {
            $this->demote($batch, PaymentBatchPolicy::DRAFT, 'payment_batch_changed');
            return null;
        }
        $valid = [];
        foreach ($this->batches->approvers($batch) as $uid) {
            if ($this->stillApprover($spaceId, $uid)) {
                $valid[] = $uid;
            }
        }
        $rule = $this->batches->effectiveRule($spaceId, (int)$batch['connection_id']);
        if (!PaymentBatchPolicy::isSatisfied($rule, (string)$batch['prepared_by'], $valid, (int)$batch['total_cents'])) {
            $this->demote($batch, PaymentBatchPolicy::PENDING_APPROVAL, 'payment_approval_insufficient');
            return null;
        }
        return end($valid) ?: null;
    }

    private function stillApprover(int $spaceId, string $uid): bool {
        $user = $this->users->get($uid);
        if ($user === null || !$user->isEnabled()) {
            return false;
        }
        $previous = $this->session->getUser();
        $this->session->setUser($user);
        try {
            $this->finance->requireModuleCapability($spaceId, PaymentBatchService::MODULE, 'payments.approve');
            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            $this->session->setUser($previous);
        }
    }

    /** The approver used for settlements of an executing batch: the last valid approval. */
    private function settlementActor(array $batch): ?string {
        $approvers = $this->batches->approvers($batch);
        return $approvers === [] ? null : (string)end($approvers);
    }

    private function demote(array $batch, string $to, string $code): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lf_payment_batches')
            ->set('status', $q->createNamedParameter($to))
            ->set('last_error', $q->createNamedParameter($code))
            ->set('updated_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
            ->set('version', $q->createFunction('version + 1'))
            ->where($q->expr()->eq('id', $q->createNamedParameter((int)$batch['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter(PaymentBatchPolicy::APPROVED)));
        if ($to === PaymentBatchPolicy::DRAFT) {
            $q->set('content_hash', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('approved_at', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
        } else {
            $q->set('approved_at', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
        }
        $q->executeStatement();
    }

    /** @return array{sent:int,code:string} */
    private function stopped(array $batch, string $code): array {
        $this->setLastError((int)$batch['id'], $code);
        return ['sent' => 0, 'code' => $code];
    }

    private function setLastError(int $batchId, ?string $code): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lf_payment_batches')
            ->set('last_error', $q->createNamedParameter($code))
            ->where($q->expr()->eq('id', $q->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
    }
}
