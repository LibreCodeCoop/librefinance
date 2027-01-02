<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRefundProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeReversals;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * Refunds and disputes of paid charges, through a provider that implements
 * ChargeRefundProviderInterface. A refund moves money: it needs bank.manage, is limited to
 * what was paid and not yet returned, and is recorded before the provider is called.
 *
 * Nothing here posts to the ledger. Money taken back arrives as a statement line, and the
 * charge is marked for review (needsReview) so that a person reverses the receipt.
 */
class ChargeRefundService {
    private const BANK_MODULE = 'librefinance_banking';
    public const REQUESTED = 'requested';
    /** Paid charges are watched for refunds and disputes for this long. */
    public const WATCH_SECONDS = 180 * 86400;
    public const WATCH_EVERY_SECONDS = 86400;
    public const MAX_CHECK = 20;
    private const KEY_PATTERN = '/^[A-Za-z0-9_-]{8,64}$/D';
    private const PENDING = [self::REQUESTED, ChargeRefund::PROCESSING];
    /** Answers that prove no money moved. */
    private const NOT_MOVED = ['charge_refund_rejected', 'charge_refund_not_sent', 'charge_rate_limited',
        'charge_access_rejected', 'charge_binding_mismatch', 'charge_not_found'];
    private const READ_CODES = ['charge_rate_limited', 'charge_access_rejected', 'charge_binding_mismatch', 'charge_not_found'];

    public function __construct(
        private FinanceApi $finance,
        private BankConnectionService $connections,
        private ChargeService $charges,
        private IDBConnection $db,
        private IUserSession $session,
        private ITimeFactory $time,
        private ISecureRandom $random,
        private LoggerInterface $logger,
    ) {}

    /** @return array<string,mixed> the stored request, after the provider answered */
    public function refund(int $spaceId, int $chargeRowId, int $amountCents, string $reason, string $requestKey): array {
        $charge = $this->managedCharge($spaceId, $chargeRowId);
        $reason = trim($reason);
        if ($amountCents < 1) {
            throw new DomainException('charge_refund_amount_invalid');
        }
        if ($reason === '' || mb_strlen($reason) > 140 || preg_match('/[\x00-\x1F\x7F]/u', $reason) !== 0) {
            throw new DomainException('charge_refund_reason_invalid');
        }
        if (!preg_match(self::KEY_PATTERN, $requestKey)) {
            throw new DomainException('charge_request_key_invalid');
        }
        if (($stored = $this->replay($chargeRowId, $amountCents, $reason, $requestKey)) !== null) {
            return $stored;
        }
        if ($charge['status'] !== ProviderCharge::PAID) {
            throw new DomainException('charge_not_paid');
        }
        [$context, $provider, $request] = $this->providerCall($charge, false);
        if (!in_array($charge['method'], self::read(static fn (): array => $provider->refundableMethods($context)), true)) {
            throw new DomainException('charge_refund_unsupported');
        }
        $reversals = $this->observe($charge, $context, $provider, $request);
        if (in_array($reversals->dispute, [ChargeReversals::DISPUTE_OPEN, ChargeReversals::DISPUTE_LOST], true)) {
            // The dispute already takes the money back: refunding too would return it twice.
            throw new DomainException('charge_disputed');
        }
        try {
            $id = $this->reserve($charge, $reversals, $amountCents, $reason, $requestKey);
        } catch (DomainException $e) {
            // A concurrent identical request may have won: replay it.
            return $this->replay($chargeRowId, $amountCents, $reason, $requestKey) ?? throw $e;
        }
        $this->submit($id, $charge, $context, $provider, $request, false);
        return self::row($this->rowById($id));
    }

    /**
     * Ask the provider about a refund without a final answer. One the provider does not know is
     * sent again with the same refund id, but never while the first request may be on its way.
     * @return array<string,mixed>
     */
    public function refresh(int $spaceId, int $chargeRowId, int $refundRowId): array {
        $charge = $this->managedCharge($spaceId, $chargeRowId);
        $row = $this->rowById($refundRowId);
        if ($row === null || (int)$row['charge_row_id'] !== $chargeRowId) {
            throw new DomainException('charge_refund_not_found');
        }
        if (!in_array($row['status'], self::PENDING, true)) {
            return self::row($row);
        }
        [$context, $provider, $request] = $this->providerCall($charge, false);
        $reversals = $this->observe($charge, $context, $provider, $request);
        $unconfirmed = $row['status'] === self::REQUESTED || $row['failure_code'] === 'charge_refund_unconfirmed';
        if ($unconfirmed && $reversals->find((string)$row['refund_id'], self::text($row['provider_ref'])) === null
            && $this->time->getTime() - (int)$row['updated_at'] >= ChargeService::RESEND_AFTER_SECONDS) {
            $this->submit($refundRowId, $charge, $context, $provider, $request, true);
        }
        return self::row($this->rowById($refundRowId));
    }

    /** @return array{refunds:list<array<string,mixed>>} */
    public function refunds(int $spaceId, int $chargeRowId): array {
        $this->finance->requireModuleCapability($spaceId, self::BANK_MODULE, 'bank.read');
        $this->charges->ownRow($spaceId, $chargeRowId);
        return ['refunds' => array_map([self::class, 'row'], array_reverse($this->rowsOf($chargeRowId)))];
    }

    /**
     * ChargeService::refresh() and, for a paid charge, what was refunded or disputed since.
     * @return array<string,mixed> the charge
     */
    public function refreshCharge(int $spaceId, int $chargeRowId): array {
        $charge = $this->charges->refresh($spaceId, $chargeRowId);
        if ($charge['status'] !== ProviderCharge::PAID) {
            return $charge;
        }
        $row = $this->charges->ownRow($spaceId, $chargeRowId);
        try {
            $this->observe($row, ...$this->providerCall($row, false));
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'charge_refund_unsupported') {
                throw $e;
            }
        }
        return ChargeService::row($this->charges->ownRow($spaceId, $chargeRowId));
    }

    /**
     * Unattended check of the paid charges not looked at for $olderThan seconds, oldest check
     * first: the scheduled job (every connection) or a webhook hint (one connection). No
     * refund is ever sent from here.
     * @return int charges checked
     */
    public function checkDue(?int $spaceId = null, ?int $connectionId = null, int $olderThan = self::WATCH_EVERY_SECONDS,
        int $limit = self::MAX_CHECK): int {
        $now = $this->time->getTime();
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_charges')
            ->where($q->expr()->eq('status', $q->createNamedParameter(ProviderCharge::PAID)))
            ->andWhere($q->expr()->gt('paid_at', $q->createNamedParameter($now - self::WATCH_SECONDS, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lte('reversals_checked_at', $q->createNamedParameter($now - max(0, $olderThan), IQueryBuilder::PARAM_INT)))
            ->orderBy('reversals_checked_at', 'ASC')->addOrderBy('id', 'ASC')
            ->setMaxResults(max(1, min($limit, self::MAX_CHECK)));
        foreach (['space_id' => $spaceId, 'connection_id' => $connectionId] as $column => $value) {
            if ($value !== null) {
                $q->andWhere($q->expr()->eq($column, $q->createNamedParameter($value, IQueryBuilder::PARAM_INT)));
            }
        }
        $checked = 0;
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            try {
                $this->observe($row, ...$this->providerCall($row, true));
                $checked++;
            } catch (\Throwable $e) {
                // Postponed too, so that one failing connection never holds back the others.
                $this->store((int)$row['id'], []);
                if ($e->getMessage() !== 'charge_refund_unsupported') {
                    $this->logger->info('Charge reversal check deferred', ['app' => 'librefinance', 'charge' => (int)$row['id'],
                        'code' => $e instanceof DomainException ? $e->getMessage() : 'charge_provider_unavailable']);
                }
            }
        }
        return $checked;
    }

    /** @return array<string,mixed> */
    private function managedCharge(int $spaceId, int $chargeRowId): array {
        $this->finance->requireModuleCapability($spaceId, self::BANK_MODULE, 'bank.manage');
        $charge = $this->charges->ownRow($spaceId, $chargeRowId);
        $this->connections->requireReadableConnection($spaceId, (int)$charge['connection_id']);
        return $charge;
    }

    /**
     * @param array<string,mixed> $charge
     * @return array{0:BankConnectionContext,1:ChargeRefundProviderInterface,2:ChargeRequest}
     */
    private function providerCall(array $charge, bool $scheduled): array {
        [$context, $provider, $request] = $this->charges->providerCall($charge, $scheduled);
        if (!$provider instanceof ChargeRefundProviderInterface) {
            throw new DomainException('charge_refund_unsupported');
        }
        return [$context, $provider, $request];
    }

    /**
     * Read what was taken back from a paid charge, and store it on the charge and on its
     * pending requests.
     * @param array<string,mixed> $charge
     */
    private function observe(array $charge, BankConnectionContext $context, ChargeRefundProviderInterface $provider,
        ChargeRequest $request): ChargeReversals {
        $reversals = self::read(static fn (): ChargeReversals =>
            $provider->chargeReversals($context, $request, self::text($charge['provider_ref'])));
        if ($reversals->committedCents() > (int)$charge['paid_amount']) {
            throw new DomainException('charge_provider_unavailable');
        }
        $this->store((int)$charge['id'], ['refunded_amount' => $reversals->refundedCents() ?: null,
            'dispute' => $reversals->dispute, 'disputed_amount' => $reversals->disputedCents]);
        foreach ($this->rowsOf((int)$charge['id']) as $row) {
            $refund = $reversals->find((string)$row['refund_id'], self::text($row['provider_ref']));
            if ($refund !== null && in_array($row['status'], self::PENDING, true)) {
                $this->update((int)$row['id'], $refund);
            }
        }
        return $reversals;
    }

    /**
     * Record the request if the amount is still refundable. Writing to the charge row first
     * makes concurrent requests wait for each other, so together they never pass the amount paid.
     * @param array<string,mixed> $charge
     */
    private function reserve(array $charge, ChargeReversals $reversals, int $amountCents, string $reason, string $requestKey): int {
        $uid = $this->session->getUser()?->getUID() ?? throw new DomainException('authentication_required');
        $this->db->beginTransaction();
        try {
            $this->store((int)$charge['id'], []);
            $available = self::refundableCents((int)$charge['paid_amount'], $reversals, $this->rowsOf((int)$charge['id']));
            if ($amountCents > $available) {
                throw new DomainException('charge_refund_amount_exceeded');
            }
            $now = $this->time->getTime();
            $q = $this->db->getQueryBuilder();
            $q->insert('lfb_charge_refunds')->values([
                'space_id' => $q->createNamedParameter((int)$charge['space_id'], IQueryBuilder::PARAM_INT),
                'charge_row_id' => $q->createNamedParameter((int)$charge['id'], IQueryBuilder::PARAM_INT),
                'refund_id' => $q->createNamedParameter('LF' . $this->random->generate(30, ISecureRandom::CHAR_ALPHANUMERIC)),
                'request_key' => $q->createNamedParameter($requestKey),
                'amount' => $q->createNamedParameter($amountCents, IQueryBuilder::PARAM_INT),
                'reason' => $q->createNamedParameter($reason),
                'status' => $q->createNamedParameter(self::REQUESTED),
                'requested_by' => $q->createNamedParameter($uid),
                'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            ]);
            $q->executeStatement();
            $id = $q->getLastInsertId();
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('idempotency_conflict');
            }
            throw $e;
        }
    }

    /**
     * What was paid, less what the provider reports as returned or on its way, less the local
     * requests the provider does not list yet.
     * @param list<array<string,mixed>> $rows
     */
    public static function refundableCents(int $paidCents, ChargeReversals $reversals, array $rows): int {
        $left = $paidCents - $reversals->committedCents();
        foreach ($rows as $row) {
            if ($row['status'] !== ChargeRefund::FAILED
                && $reversals->find((string)$row['refund_id'], self::text($row['provider_ref'])) === null) {
                $left -= (int)$row['amount'];
            }
        }
        return max(0, $left);
    }

    /** @param array<string,mixed> $charge */
    private function submit(int $id, array $charge, BankConnectionContext $context, ChargeRefundProviderInterface $provider,
        ChargeRequest $request, bool $recovery): void {
        $row = $this->rowById($id);
        try {
            $refund = $provider->refundCharge($context, $request, self::text($charge['provider_ref']),
                (string)$row['refund_id'], (int)$row['amount']);
            if ($refund->amountCents !== (int)$row['amount'] || ($refund->refundId ?? $row['refund_id']) !== $row['refund_id']) {
                throw new DomainException('charge_refund_unconfirmed');
            }
            $this->update($id, $refund);
        } catch (\Throwable $e) {
            $code = $e instanceof DomainException ? $e->getMessage() : '';
            if (!in_array($code, self::NOT_MOVED, true)) {
                $this->mark($id, ChargeRefund::PROCESSING, 'charge_refund_unconfirmed');
            } elseif ($recovery) {
                // Says nothing about the first attempt, which may have arrived: keep it pending.
                throw new DomainException($code);
            } else {
                $this->mark($id, ChargeRefund::FAILED, $code);
            }
        }
    }

    /** @return array<string,mixed>|null */
    private function replay(int $chargeRowId, int $amountCents, string $reason, string $requestKey): ?array {
        foreach ($this->rowsOf($chargeRowId) as $row) {
            if ($row['request_key'] === $requestKey) {
                if ((int)$row['amount'] !== $amountCents || $row['reason'] !== $reason) {
                    throw new DomainException('idempotency_conflict');
                }
                return self::row($row);
            }
        }
        return null;
    }

    /**
     * @template T
     * @param callable():T $call
     * @return T
     */
    private static function read(callable $call): mixed {
        try {
            return $call();
        } catch (\Throwable $e) {
            $code = $e instanceof DomainException ? $e->getMessage() : '';
            throw new DomainException(in_array($code, self::READ_CODES, true) ? $code : 'charge_provider_unavailable');
        }
    }

    /** @return list<array<string,mixed>> oldest first */
    private function rowsOf(int $chargeRowId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_charge_refunds')
            ->where($q->expr()->eq('charge_row_id', $q->createNamedParameter($chargeRowId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @return array<string,mixed>|null */
    private function rowById(int $id): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_charge_refunds')
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    private function update(int $id, ChargeRefund $refund): void {
        $this->mark($id, $refund->status, $refund->status === ChargeRefund::FAILED ? 'charge_refund_rejected' : null, $refund->providerRef);
    }

    private function mark(int $id, string $status, ?string $failureCode, ?string $providerRef = null): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfb_charge_refunds')
            ->set('status', $q->createNamedParameter($status))
            ->set('failure_code', $q->createNamedParameter($failureCode))
            ->set('updated_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            // A late or concurrent answer never overwrites a final state.
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(self::PENDING, IQueryBuilder::PARAM_STR_ARRAY)));
        if ($providerRef !== null) {
            $q->set('provider_ref', $q->createNamedParameter($providerRef));
        }
        $q->executeStatement();
    }

    /** @param array<string,int|string|null> $values what the provider reported, besides the time of the check */
    private function store(int $chargeRowId, array $values): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfb_charges')
            ->set('reversals_checked_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($chargeRowId, IQueryBuilder::PARAM_INT)));
        foreach ($values as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, match (true) {
                $value === null => IQueryBuilder::PARAM_NULL,
                is_int($value) => IQueryBuilder::PARAM_INT,
                default => IQueryBuilder::PARAM_STR,
            }));
        }
        $q->executeStatement();
    }

    private static function text(mixed $value): ?string {
        return $value === null ? null : (string)$value;
    }

    /** @return array<string,mixed> */
    public static function row(array $r): array {
        return ['id' => (int)$r['id'], 'chargeId' => (int)$r['charge_row_id'], 'refundId' => (string)$r['refund_id'],
            'amountCents' => (int)$r['amount'], 'reason' => (string)$r['reason'], 'status' => (string)$r['status'],
            'failureCode' => self::text($r['failure_code']), 'providerRef' => self::text($r['provider_ref']),
            'requestedBy' => (string)$r['requested_by'], 'createdAt' => (int)$r['created_at'], 'updatedAt' => (int)$r['updated_at']];
    }
}
