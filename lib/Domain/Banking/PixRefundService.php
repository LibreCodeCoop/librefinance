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
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry;
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ReceivedPix;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;

/**
 * Received Pix and Pix refunds (devolução) of a bank connection whose provider
 * implements PixProviderInterface. Listing is a live, read-only bank call
 * (bank.read). A refund moves money: it needs bank.manage, is checked against
 * the amount still refundable, and is recorded (who, how much, why) before the
 * provider is called. A repeated request key replays the stored request
 * instead of refunding twice; the bank also never refunds more than received.
 */
class PixRefundService {
    private const MODULE = 'librefinance_banking';
    public const MAX_DAYS = 7;
    public const REQUESTED = 'requested';
    private const KEY_PATTERN = '/^[A-Za-z0-9_-]{8,64}$/D';

    public function __construct(
        private FinanceApi $finance,
        private BankConnectionService $connections,
        private BankProviderRegistry $providers,
        private IDBConnection $db,
        private IUserSession $session,
        private ITimeFactory $time,
        private ISecureRandom $random,
        private ?BankCalendar $calendar = null,
    ) {}

    /** Autowired; resolved lazily so older manual constructions stay valid. */
    private function calendar(): BankCalendar {
        return $this->calendar ??= \OCP\Server::get(BankCalendar::class);
    }

    /** @return array{items:list<array<string,mixed>>,from:string,to:string} */
    public function received(int $spaceId, int $connectionId, string $from, string $to): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        [$context, $provider] = $this->pixContext($spaceId, $connectionId);
        [$start, $end] = self::window($from, $to, $this->time->getTime(), $this->calendar()->zone($spaceId, $context->providerId));
        $items = self::read(fn () => $provider->receivedPix($context, $start, $end));
        $local = $this->rowsByPix($spaceId, $connectionId);
        $out = [];
        foreach ($items as $pix) {
            if (!$pix instanceof ReceivedPix) {
                throw new DomainException('pix_provider_unavailable');
            }
            $out[] = self::present($pix, $local[$pix->endToEndId] ?? []);
        }
        usort($out, static fn (array $a, array $b): int => $b['receivedAt'] <=> $a['receivedAt']);
        return ['items' => $out, 'from' => $start->format('Y-m-d'), 'to' => $end->modify('-1 day')->format('Y-m-d')];
    }

    /** @return array<string,mixed> the stored request, after the provider answered */
    public function refund(int $spaceId, int $connectionId, string $endToEndId, int $amountCents,
        string $description, string $requestKey): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.manage');
        $description = trim($description);
        if (!preg_match(ReceivedPix::END_TO_END_PATTERN, $endToEndId)) {
            throw new DomainException('pix_end_to_end_invalid');
        }
        if ($amountCents < 1) {
            throw new DomainException('pix_refund_amount_invalid');
        }
        if ($description === '' || mb_strlen($description) > 140 || preg_match('/[\x00-\x1F\x7F]/u', $description)) {
            throw new DomainException('pix_refund_description_invalid');
        }
        if (!preg_match(self::KEY_PATTERN, $requestKey)) {
            throw new DomainException('pix_refund_request_key_invalid');
        }
        $replay = fn (): ?array => $this->replay($connectionId, $spaceId, $endToEndId, $amountCents, $description, $requestKey);
        if (($stored = $replay()) !== null) {
            return $stored;
        }
        [$context, $provider] = $this->pixContext($spaceId, $connectionId);
        $pix = self::read(fn () => $provider->receivedPixById($context, $endToEndId));
        if (!$pix instanceof ReceivedPix || $pix->endToEndId !== $endToEndId) {
            throw new DomainException('pix_not_found');
        }
        $pending = self::pendingCents($pix, $this->rowsByPix($spaceId, $connectionId)[$endToEndId] ?? []);
        if ($amountCents > $pix->refundableCents() - $pending) {
            // A concurrent identical request may have taken the amount: replay it instead of refusing.
            return $replay() ?? throw new DomainException('pix_refund_amount_exceeded');
        }
        try {
            $id = $this->insert($spaceId, $connectionId, $endToEndId, $amountCents, $description, $requestKey);
        } catch (DomainException $e) {
            if ($e->getMessage() === 'idempotency_conflict' && ($stored = $replay()) !== null) {
                return $stored;
            }
            throw $e;
        }
        $this->submit($id, $context, $provider);
        return self::row($this->rowById($id));
    }

    /** The stored request for this key when the data match; idempotency_conflict when they differ; null when none. */
    private function replay(int $connectionId, int $spaceId, string $endToEndId, int $amountCents,
        string $description, string $requestKey): ?array {
        $existing = $this->rowByKey($connectionId, $requestKey);
        if ($existing === null) {
            return null;
        }
        if ((int)$existing['space_id'] !== $spaceId || $existing['end_to_end_id'] !== $endToEndId
            || (int)$existing['amount'] !== $amountCents || $existing['description'] !== $description) {
            throw new DomainException('idempotency_conflict');
        }
        return self::row($existing);
    }

    /**
     * Send a recorded request to the bank with its own refund id. The provider's same-id
     * idempotency makes a resend (refresh of a request left `requested`) never refund twice.
     */
    private function submit(int $id, BankConnectionContext $context, PixProviderInterface $provider, bool $recovery = false): void {
        $row = $this->rowById($id);
        try {
            $result = $provider->refundPix($context, (string)$row['end_to_end_id'], (string)$row['refund_id'],
                (int)$row['amount'], (string)$row['description']);
            if (!$result instanceof PixRefund || $result->refundId !== $row['refund_id']) {
                throw new DomainException('pix_refund_unconfirmed');
            }
            $this->update($id, $result->status, null, $result->returnId);
        } catch (\Throwable $e) {
            $code = $e instanceof DomainException ? $e->getMessage() : '';
            // A resend that never reached the bank says nothing about the original attempt,
            // which may have been delivered before the interruption: keep it recoverable.
            if ($recovery && in_array($code, ['pix_refund_not_sent', 'pix_rate_limited', 'pix_access_rejected', 'pix_binding_mismatch'], true)) {
                throw new DomainException($code);
            }
            // Nothing moved only when the bank refused or throttled the request; anything else may have reached it.
            if (in_array($code, ['pix_refund_rejected', 'pix_refund_not_sent', 'pix_rate_limited', 'pix_access_rejected', 'pix_binding_mismatch', 'pix_not_found'], true)) {
                $this->update($id, PixRefund::FAILED, $code, null);
            } else {
                $this->update($id, PixRefund::PROCESSING, 'pix_refund_unconfirmed', null);
            }
        }
    }

    /** Ask the bank again for a refund that is still processing. */
    public function refresh(int $spaceId, int $connectionId, int $refundRowId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.manage');
        $row = $this->rowById($refundRowId);
        if ($row === null || (int)$row['space_id'] !== $spaceId || (int)$row['connection_id'] !== $connectionId) {
            throw new DomainException('pix_refund_not_found');
        }
        if (!in_array($row['status'], [self::REQUESTED, PixRefund::PROCESSING], true)) {
            return self::row($row);
        }
        [$context, $provider] = $this->pixContext($spaceId, $connectionId);
        if ($row['status'] === self::REQUESTED) {
            // Interrupted before it reached the bank: send it now with the same refund id.
            $this->submit($refundRowId, $context, $provider, true);
            return self::row($this->rowById($refundRowId));
        }
        try {
            $result = $provider->pixRefund($context, (string)$row['end_to_end_id'], (string)$row['refund_id']);
        } catch (\Throwable $e) {
            $code = $e instanceof DomainException ? $e->getMessage() : '';
            throw new DomainException(in_array($code, ['pix_rate_limited', 'pix_access_rejected', 'pix_binding_mismatch', 'pix_not_found'], true)
                ? $code : 'pix_provider_unavailable');
        }
        if (!$result instanceof PixRefund || $result->refundId !== $row['refund_id']) {
            throw new DomainException('pix_provider_unavailable');
        }
        $this->update($refundRowId, $result->status, $result->status === PixRefund::FAILED ? 'pix_refund_rejected' : null, $result->returnId);
        return self::row($this->rowById($refundRowId));
    }

    /** @return array{refunds:list<array<string,mixed>>} */
    public function refunds(int $spaceId, int $connectionId): array {
        $this->connections->requireReadableConnection($spaceId, $connectionId);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_pix_refunds')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')->setMaxResults(200);
        return ['refunds' => array_map([self::class, 'row'], $q->executeQuery()->fetchAllAssociative())];
    }

    /**
     * Calendar dates of the bank ($zone) $from..$to inclusive, at most MAX_DAYS days, not in the future.
     * @return array{0:DateTimeImmutable,1:DateTimeImmutable} [start, end) instants
     */
    public static function window(string $from, string $to, int $now, DateTimeZone $zone): array {
        $tz = $zone;
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from, $tz);
        $last = DateTimeImmutable::createFromFormat('!Y-m-d', $to, $tz);
        if ($start === false || $last === false || $start->format('Y-m-d') !== $from || $last->format('Y-m-d') !== $to) {
            throw new DomainException('pix_window_invalid');
        }
        $today = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->format('Y-m-d');
        if ($last < $start || $to > $today || (int)$start->diff($last)->format('%a') >= self::MAX_DAYS) {
            throw new DomainException('pix_window_invalid');
        }
        return [$start, $last->modify('+1 day')];
    }

    /**
     * Local requests the bank does not list yet (still requested or processing) also hold back money.
     * @param list<array<string,mixed>> $rows
     */
    public static function pendingCents(ReceivedPix $pix, array $rows): int {
        $known = [];
        foreach ($pix->refunds as $refund) {
            $known[$refund->refundId] = true;
        }
        $pending = 0;
        foreach ($rows as $row) {
            if (!isset($known[(string)$row['refund_id']])
                && in_array($row['status'], [self::REQUESTED, PixRefund::PROCESSING], true)) {
                $pending += (int)$row['amount'];
            }
        }
        return $pending;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    public static function present(ReceivedPix $pix, array $rows): array {
        $byRefund = [];
        foreach ($rows as $row) {
            $byRefund[(string)$row['refund_id']] = self::row($row);
        }
        $refunds = [];
        foreach ($pix->refunds as $refund) {
            $local = $byRefund[$refund->refundId] ?? null;
            unset($byRefund[$refund->refundId]);
            $refunds[] = ['refundId' => $refund->refundId, 'amountCents' => $refund->amountCents,
                'status' => $refund->status, 'requestedBy' => $local['requestedBy'] ?? null,
                'description' => $local['description'] ?? null, 'id' => $local['id'] ?? null];
        }
        foreach ($byRefund as $local) {
            if ($local['status'] !== PixRefund::FAILED) {
                $refunds[] = ['refundId' => $local['refundId'], 'amountCents' => $local['amountCents'],
                    'status' => $local['status'], 'requestedBy' => $local['requestedBy'],
                    'description' => $local['description'], 'id' => $local['id']];
            }
        }
        return ['endToEndId' => $pix->endToEndId, 'amountCents' => $pix->amountCents, 'receivedAt' => $pix->receivedAt,
            'txid' => $pix->txid, 'payerName' => $pix->payerName,
            'refundableCents' => max(0, $pix->refundableCents() - self::pendingCents($pix, $rows)), 'refunds' => $refunds];
    }

    /** @return array<string,mixed> */
    public static function row(array $r): array {
        return ['id' => (int)$r['id'], 'endToEndId' => (string)$r['end_to_end_id'], 'refundId' => (string)$r['refund_id'],
            'amountCents' => (int)$r['amount'], 'description' => (string)$r['description'], 'status' => (string)$r['status'],
            'failureCode' => $r['failure_code'] === null ? null : (string)$r['failure_code'],
            'returnId' => $r['return_id'] === null ? null : (string)$r['return_id'],
            'requestedBy' => (string)$r['requested_by'], 'createdAt' => (int)$r['created_at'], 'updatedAt' => (int)$r['updated_at']];
    }

    /** @return array{0:BankConnectionContext,1:PixProviderInterface} */
    private function pixContext(int $spaceId, int $connectionId): array {
        $this->connections->requireReadableConnection($spaceId, $connectionId);
        $context = $this->connections->requireExecutionContext($spaceId, $connectionId);
        $provider = $this->providers->provider($context->providerId);
        if (!$provider instanceof PixProviderInterface) {
            throw new DomainException('pix_unsupported');
        }
        return [$context, $provider];
    }

    private static function read(callable $call): mixed {
        try {
            return $call();
        } catch (\Throwable $e) {
            $code = $e instanceof DomainException ? $e->getMessage() : '';
            throw new DomainException(in_array($code, ['pix_rate_limited', 'pix_access_rejected', 'pix_binding_mismatch', 'pix_not_found'], true)
                ? $code : 'pix_provider_unavailable');
        }
    }

    /** @return array<string,list<array<string,mixed>>> */
    private function rowsByPix(int $spaceId, int $connectionId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_pix_refunds')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)));
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $out[(string)$row['end_to_end_id']][] = $row;
        }
        return $out;
    }

    private function rowByKey(int $connectionId, string $key): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_pix_refunds')
            ->where($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('request_key', $q->createNamedParameter($key)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    private function rowById(int $id): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_pix_refunds')
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    private function insert(int $spaceId, int $connectionId, string $endToEndId, int $amountCents,
        string $description, string $requestKey): int {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null) {
            throw new DomainException('authentication_required');
        }
        $now = $this->time->getTime();
        $q = $this->db->getQueryBuilder();
        $q->insert('lfb_pix_refunds')->values([
            'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
            'connection_id' => $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT),
            'end_to_end_id' => $q->createNamedParameter($endToEndId),
            'refund_id' => $q->createNamedParameter('LF' . $this->random->generate(30, ISecureRandom::CHAR_ALPHANUMERIC)),
            'request_key' => $q->createNamedParameter($requestKey),
            'amount' => $q->createNamedParameter($amountCents, IQueryBuilder::PARAM_INT),
            'description' => $q->createNamedParameter($description),
            'status' => $q->createNamedParameter(self::REQUESTED),
            'requested_by' => $q->createNamedParameter($uid),
            'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ]);
        try {
            $q->executeStatement();
        } catch (DbException $e) {
            if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('idempotency_conflict');
            }
            throw $e;
        }
        return $q->getLastInsertId();
    }

    private function update(int $id, string $status, ?string $failureCode, ?string $returnId): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfb_pix_refunds')
            ->set('status', $q->createNamedParameter($status))
            ->set('failure_code', $q->createNamedParameter($failureCode))
            ->set('updated_at', $q->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            // A late or concurrent answer never overwrites a final state.
            ->andWhere($q->expr()->in('status', $q->createNamedParameter([self::REQUESTED, PixRefund::PROCESSING], IQueryBuilder::PARAM_STR_ARRAY)));
        if ($returnId !== null) {
            $q->set('return_id', $q->createNamedParameter($returnId));
        }
        $q->executeStatement();
    }
}
