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
use OCA\LibreFinance\Domain\Banking\Providers\ReceivedPix;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Received Pix seen live, before the bank statement shows them.
 *
 * Banks publish a received Pix in the Pix API at once but in the account
 * statement only later, and many Pix (paid to a key, without a charge) trigger
 * no webhook. poll() reads the Pix API of an auto-sync connection and records
 * each new Pix once (lfb_pix_received) as PROVISIONAL information: it never
 * creates a statement line, a journal or a match, so balances are not counted
 * twice. link() then ties each provisional Pix to the statement line that the
 * normal synchronization stages later, by amount and date only when the pairing
 * is unambiguous; anything else stays provisional for a person to look at.
 * A linked line keeps its statement evidence untouched; the Pix row adds who
 * paid and the end-to-end id next to it.
 */
class PixLiveService {
    /** Each poll re-reads this much of the past: a Pix the bank publishes late is still seen. */
    public const LOOKBACK = 2 * 86400;
    /** Provisional Pix older than this are no longer paired automatically. */
    public const LINK_DAYS = 10;
    /** A provisional Pix not in the statement after this long is shown as overdue. */
    public const OVERDUE_DAYS = 3;
    public const SCAN_LIMIT = 50;
    /** Bounded reads while linking; dates a cut read may leave incomplete wait. */
    private const PIX_LIMIT = 1000;
    private const LINE_LIMIT = 2000;

    public function __construct(
        private BankConnectionService $connections,
        private BankProviderRegistry $providers,
        private IDBConnection $db,
        private ITimeFactory $time,
        private ?ChargeService $charges = null,
        private ?LoggerInterface $logger = null,
        private ?BankCalendar $calendar = null,
    ) {}

    /** Autowired; resolved lazily so older manual constructions stay valid. */
    private function calendar(): BankCalendar {
        return $this->calendar ??= \OCP\Server::get(BankCalendar::class);
    }

    /** Whether the connection's provider speaks the Pix API. */
    public function supportsPix(BankConnectionContext $context): bool {
        return $this->providers->provider($context->providerId) instanceof PixProviderInterface;
    }

    /**
     * Session-free scheduled pass over auto-sync connections whose provider
     * speaks Pix. A failure is isolated to its connection and recorded.
     *
     * @return array{connections:int,created:int,linked:int,failed:int,codes:list<string>}
     */
    public function pollAll(): array {
        $out = ['connections' => 0, 'created' => 0, 'linked' => 0, 'failed' => 0, 'codes' => []];
        $after = 0;
        do {
            $page = $this->connections->scanAutoSync($after, self::SCAN_LIMIT);
            foreach ($page['items'] as $item) {
                try {
                    $context = $this->connections->requireScheduledExecutionContext($item['spaceId'], $item['connectionId']);
                } catch (\Throwable) {
                    continue;
                }
                if (!$this->supportsPix($context)) {
                    continue;
                }
                $out['connections']++;
                try {
                    $result = $this->pollContext($item['spaceId'], $item['connectionId'], $context);
                    $out['created'] += $result['created'];
                    $out['linked'] += $result['linked'];
                } catch (\Throwable $e) {
                    $out['failed']++;
                    $out['codes'][] = $e instanceof DomainException ? $e->getMessage() : 'pix_provider_unavailable';
                }
            }
            $after = (int)($page['nextAfterId'] ?? 0);
        } while ($page['nextAfterId'] !== null);
        $out['codes'] = array_values(array_unique($out['codes']));
        return $out;
    }

    /**
     * Explicit "check now" from a person (bank.read: it only reads the bank).
     *
     * @return array<string,mixed> the same view as live()
     */
    public function pollNow(int $spaceId, int $connectionId): array {
        $this->connections->requireReadableConnection($spaceId, $connectionId);
        $context = $this->connections->requireExecutionContext($spaceId, $connectionId);
        if (!$this->supportsPix($context)) {
            throw new DomainException('pix_unsupported');
        }
        $this->pollContext($spaceId, $connectionId, $context);
        return $this->live($spaceId, $connectionId);
    }

    /**
     * Provisional Pix of the connection (not yet in the statement), recently
     * linked ones, and the state of the last poll. Reads the database only.
     *
     * @return array<string,mixed>
     */
    public function live(int $spaceId, int $connectionId): array {
        $this->connections->requireReadableConnection($spaceId, $connectionId);
        $now = $this->time->getTime();
        $pending = array_map(static fn (array $row): array => self::present($row, $now),
            $this->received($spaceId, $connectionId, null));
        $linked = array_map(static fn (array $row): array => self::present($row, $now),
            $this->received($spaceId, $connectionId, $now - 2 * 86400));
        // The total covers every provisional Pix, not only the listed ones.
        $sum = $this->db->getQueryBuilder();
        $sum->select($sum->func()->sum('amount'))->from('lfb_pix_received')
            ->where($sum->expr()->eq('space_id', $sum->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($sum->expr()->eq('connection_id', $sum->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($sum->expr()->isNull('transaction_id'));
        $pendingTotal = (int)$sum->executeQuery()->fetchOne();
        $state = $this->state($connectionId);
        return ['pending' => $pending, 'pendingTotalCents' => $pendingTotal, 'linked' => $linked,
            'lastSuccessAt' => $state === null || $state['last_success_at'] === null ? null : (int)$state['last_success_at'],
            'lastFailureCode' => $state['last_failure_code'] ?? null,
            'lastFailureAt' => $state === null || $state['last_failure_at'] === null ? null : (int)$state['last_failure_at']];
    }

    /**
     * Newest received Pix of the connection: provisional ones (null $linkedSince)
     * or those tied to a statement line since the given time.
     *
     * @return list<array<string,mixed>>
     */
    private function received(int $spaceId, int $connectionId, ?int $linkedSince): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_pix_received')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)));
        if ($linkedSince === null) {
            $q->andWhere($q->expr()->isNull('transaction_id'));
        } else {
            $q->andWhere($q->expr()->isNotNull('transaction_id'))
                ->andWhere($q->expr()->gte('received_at', $q->createNamedParameter($linkedSince, IQueryBuilder::PARAM_INT)));
        }
        $q->orderBy('received_at', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults(200);
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @return array{created:int,linked:int} */
    private function pollContext(int $spaceId, int $connectionId, BankConnectionContext $context): array {
        $provider = $this->providers->provider($context->providerId);
        if (!$provider instanceof PixProviderInterface) {
            throw new DomainException('pix_unsupported');
        }
        $now = $this->time->getTime();
        $through = (new DateTimeImmutable('@' . ($now + 60)))->setTimezone(new DateTimeZone('UTC'));
        $from = (new DateTimeImmutable('@' . ($now - self::LOOKBACK)))->setTimezone(new DateTimeZone('UTC'));
        try {
            $items = $provider->receivedPix($context, $from, $through);
            foreach ($items as $pix) {
                if (!$pix instanceof ReceivedPix) {
                    throw new DomainException('pix_provider_unavailable');
                }
            }
        } catch (\Throwable $e) {
            $code = $e instanceof DomainException && in_array($e->getMessage(),
                ['pix_rate_limited', 'pix_access_rejected', 'pix_binding_mismatch'], true)
                ? $e->getMessage() : 'pix_provider_unavailable';
            $this->recordState($spaceId, $connectionId, false, $code);
            throw new DomainException($code);
        }
        // Only Pix not recorded yet are inserted: each poll re-reads two days, and a failed
        // insert per known Pix would flood the database log every minute.
        $known = $this->knownEndToEndIds($connectionId, array_map(static fn (ReceivedPix $p): string => $p->endToEndId, $items));
        $created = 0;
        $charged = false;
        foreach ($items as $pix) {
            if (!isset($known[$pix->endToEndId])) {
                $created += $this->record($spaceId, $connectionId, $context->bankAccountId, $pix, $now) ? 1 : 0;
                $charged = $charged || str_starts_with((string)$pix->txid, 'LF');
            }
        }
        $linked = $this->link($spaceId, $context->bankAccountId);
        $this->recordState($spaceId, $connectionId, true, null);
        if ($charged && $this->charges !== null) {
            // A new Pix paying one of our charges: check the charges now instead of waiting.
            try {
                $this->charges->refreshConnection($spaceId, $connectionId);
            } catch (Throwable $e) {
                $this->logger?->info('Charge refresh after a received Pix deferred', ['app' => 'librefinance',
                    'connection' => $connectionId, 'code' => $e instanceof DomainException ? $e->getMessage() : 'charge_provider_unavailable']);
            }
        }
        return ['created' => $created, 'linked' => $linked];
    }

    /**
     * @param list<string> $ids
     * @return array<string,true>
     */
    private function knownEndToEndIds(int $connectionId, array $ids): array {
        $known = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('end_to_end_id')->from('lfb_pix_received')
                ->where($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('end_to_end_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchFirstColumn() as $id) {
                $known[(string)$id] = true;
            }
        }
        return $known;
    }

    private function record(int $spaceId, int $connectionId, int $accountId, ReceivedPix $pix, int $now): bool {
        $q = $this->db->getQueryBuilder();
        $q->insert('lfb_pix_received')->values([
            'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
            'connection_id' => $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT),
            'bank_account_id' => $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT),
            'end_to_end_id' => $q->createNamedParameter($pix->endToEndId),
            'txid' => $q->createNamedParameter($pix->txid),
            'amount' => $q->createNamedParameter($pix->amountCents, IQueryBuilder::PARAM_INT),
            'received_at' => $q->createNamedParameter($pix->receivedAt, IQueryBuilder::PARAM_INT),
            'booking_date' => $q->createNamedParameter($this->calendar()->dateOf($pix->receivedAt, $spaceId, $this->connections->executionContext($spaceId, $connectionId)?->providerId)),
            'payer_name' => $q->createNamedParameter($pix->payerName === null ? null : trim($pix->payerName)),
            'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ]);
        try {
            $q->executeStatement();
            return true;
        } catch (DbException $e) {
            if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return false; // Already recorded: a Pix is recorded once and never changed.
            }
            throw $e;
        }
    }

    /**
     * Ties provisional Pix of the account to credit statement lines. Rules,
     * applied per amount: (1) same Brasília date, as many Pix as unlinked
     * lines: paired in bank order (line id) and time order; (2) otherwise a Pix
     * whose only candidate line (same or next day) is claimed by no other Pix.
     * Lines that mention Pix are preferred when some do. Everything else waits.
     */
    public function link(int $spaceId, int $accountId): int {
        $now = $this->time->getTime();
        $pix = $this->unlinkedPix($spaceId, $accountId, $now - self::LINK_DAYS * 86400);
        if ($pix === []) {
            return 0;
        }
        // A bounded read must never change a decision: when a read is cut, dates
        // that may be incomplete wait for a later pass (oldest dates go first).
        if (count($pix) > self::PIX_LIMIT) {
            $cut = $pix[self::PIX_LIMIT]['date'];
            $pix = array_values(array_filter($pix, static fn (array $p): bool => $p['date'] < $cut));
        }
        if ($pix === []) {
            return 0;
        }
        $minDate = min(array_column($pix, 'date'));
        [$lines, $lineCut] = $this->candidateLines($spaceId, $accountId, $minDate, array_values(array_unique(array_column($pix, 'amount'))));
        if ($lineCut !== null) {
            // Rule 2 also looks at the next day's lines.
            $dayBefore = (new DateTimeImmutable($lineCut))->modify('-1 day')->format('Y-m-d');
            $lines = array_values(array_filter($lines, static fn (array $l): bool => $l['date'] < $lineCut));
            $pix = array_values(array_filter($pix, static fn (array $p): bool => $p['date'] < $dayBefore));
        }
        $byAmount = [];
        foreach ($pix as $p) {
            $byAmount[$p['amount']]['pix'][] = $p;
        }
        foreach ($lines as $l) {
            if (isset($byAmount[$l['amount']])) {
                $byAmount[$l['amount']]['lines'][] = $l;
            }
        }
        $linked = 0;
        foreach ($byAmount as $group) {
            foreach (self::pairs($group['pix'], $group['lines'] ?? []) as [$pixId, $transactionId]) {
                $linked += $this->attach($pixId, $transactionId, $now) ? 1 : 0;
            }
        }
        return $linked;
    }

    /**
     * Pure pairing of one amount's Pix and lines (see link()).
     *
     * @param list<array{id:int,date:string,at:int}> $pix
     * @param list<array{id:int,date:string,pixHint:bool}> $lines
     * @return list<array{0:int,1:int}>
     */
    public static function pairs(array $pix, array $lines): array {
        if ($lines === []) {
            return [];
        }
        if (array_filter($lines, static fn (array $l): bool => $l['pixHint']) !== []) {
            $lines = array_values(array_filter($lines, static fn (array $l): bool => $l['pixHint']));
        }
        usort($pix, static fn (array $a, array $b): int => [$a['at'], $a['id']] <=> [$b['at'], $b['id']]);
        usort($lines, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        $out = [];
        $usedPix = [];
        $usedLines = [];
        // Rule 1: same date, equal counts.
        $pixByDate = [];
        $linesByDate = [];
        foreach ($pix as $p) {
            $pixByDate[$p['date']][] = $p;
        }
        foreach ($lines as $l) {
            $linesByDate[$l['date']][] = $l;
        }
        foreach ($pixByDate as $date => $ps) {
            $ls = $linesByDate[$date] ?? [];
            if (count($ls) !== count($ps)) {
                continue;
            }
            foreach ($ps as $i => $p) {
                $out[] = [$p['id'], $ls[$i]['id']];
                $usedPix[$p['id']] = true;
                $usedLines[$ls[$i]['id']] = true;
            }
        }
        // Rule 2: a unique candidate (same or next day) that no other Pix claims.
        $candidates = [];
        $claims = [];
        foreach ($pix as $p) {
            if (isset($usedPix[$p['id']])) {
                continue;
            }
            $next = (new DateTimeImmutable($p['date']))->modify('+1 day')->format('Y-m-d');
            foreach ($lines as $l) {
                if (!isset($usedLines[$l['id']]) && ($l['date'] === $p['date'] || $l['date'] === $next)) {
                    $candidates[$p['id']][] = $l['id'];
                    $claims[$l['id']] = ($claims[$l['id']] ?? 0) + 1;
                }
            }
        }
        foreach ($candidates as $pixId => $ids) {
            if (count($ids) === 1 && $claims[$ids[0]] === 1) {
                $out[] = [$pixId, $ids[0]];
            }
        }
        return $out;
    }

    /** @return list<array{id:int,date:string,at:int,amount:int}> */
    private function unlinkedPix(int $spaceId, int $accountId, int $since): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'booking_date', 'received_at', 'amount')->from('lfb_pix_received')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('bank_account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('transaction_id'))
            ->andWhere($q->expr()->gte('received_at', $q->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
            ->orderBy('booking_date', 'ASC')->addOrderBy('received_at', 'ASC')->addOrderBy('id', 'ASC')
            ->setMaxResults(self::PIX_LIMIT + 1);
        return array_map(static fn (array $r): array => ['id' => (int)$r['id'], 'date' => (string)$r['booking_date'],
            'at' => (int)$r['received_at'], 'amount' => (int)$r['amount']], $q->executeQuery()->fetchAllAssociative());
    }

    /**
     * Credit lines of the account on or after $fromDate with one of the amounts,
     * not yet tied to a Pix.
     *
     * @param list<int> $amounts
     * @return array{0:list<array{id:int,date:string,amount:int,pixHint:bool}>,1:?string} the lines, and
     *     the first date that may be incomplete when a read was cut (null when complete)
     */
    private function candidateLines(int $spaceId, int $accountId, string $fromDate, array $amounts): array {
        $out = [];
        $cut = null;
        foreach (array_chunk($amounts, 200) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('t.id', 't.booking_date', 't.amount_minor', 't.description')->from('lfb_transactions', 't')
                ->leftJoin('t', 'lfb_pix_received', 'p', $q->expr()->eq('p.transaction_id', 't.id'))
                ->where($q->expr()->eq('t.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('t.bank_account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->gte('t.booking_date', $q->createNamedParameter($fromDate)))
                ->andWhere($q->expr()->in('t.amount_minor', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($q->expr()->isNull('p.id'))
                ->orderBy('t.booking_date', 'ASC')->addOrderBy('t.id', 'ASC')
                ->setMaxResults(self::LINE_LIMIT + 1);
            $rows = $q->executeQuery()->fetchAllAssociative();
            if (count($rows) > self::LINE_LIMIT) {
                $last = (string)$rows[self::LINE_LIMIT]['booking_date'];
                $cut = $cut === null ? $last : min($cut, $last);
            }
            foreach ($rows as $r) {
                $out[] = ['id' => (int)$r['id'], 'date' => (string)$r['booking_date'], 'amount' => (int)$r['amount_minor'],
                    'pixHint' => stripos((string)$r['description'], 'pix') !== false];
            }
        }
        return [$out, $cut];
    }

    private function attach(int $pixId, int $transactionId, int $now): bool {
        $q = $this->db->getQueryBuilder();
        $q->update('lfb_pix_received')
            ->set('transaction_id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT))
            ->set('linked_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($pixId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('transaction_id'))
            // The line must still exist (a duplicate repair may remove it meanwhile).
            ->andWhere($q->createFunction('EXISTS (SELECT 1 FROM *PREFIX*lfb_transactions lt WHERE lt.id = '
                . $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT) . ')'));
        try {
            return $q->executeStatement() === 1;
        } catch (DbException $e) {
            if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return false; // A concurrent pass tied that line to another Pix.
            }
            throw $e;
        }
    }

    private function state(int $connectionId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_pix_poll')
            ->where($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    private function recordState(int $spaceId, int $connectionId, bool $ok, ?string $code): void {
        $now = $this->time->getTime();
        $q = $this->db->getQueryBuilder();
        $q->update('lfb_pix_poll')
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)));
        if ($ok) {
            $q->set('last_success_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->set('last_failure_code', $q->createNamedParameter(null))
                ->set('last_failure_at', $q->createNamedParameter(null, IQueryBuilder::PARAM_INT));
        } else {
            $q->set('last_failure_code', $q->createNamedParameter($code))
                ->set('last_failure_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT));
        }
        if ($q->executeStatement() === 1) {
            return;
        }
        $i = $this->db->getQueryBuilder();
        $i->insert('lfb_pix_poll')->values([
            'connection_id' => $i->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT),
            'space_id' => $i->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
            'last_success_at' => $i->createNamedParameter($ok ? $now : null, IQueryBuilder::PARAM_INT),
            'last_failure_code' => $i->createNamedParameter($ok ? null : $code),
            'last_failure_at' => $i->createNamedParameter($ok ? null : $now, IQueryBuilder::PARAM_INT),
            'updated_at' => $i->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ]);
        try {
            $i->executeStatement();
        } catch (DbException $e) {
            if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
        }
    }

    /** Calendar date of an instant for a connection's bank (BankCalendar). */
    public function localDate(int $timestamp, int $spaceId, int $connectionId): string {
        return $this->calendar()->dateOf($timestamp, $spaceId, $this->connections->executionContext($spaceId, $connectionId)?->providerId);
    }

    /** @return array<string,mixed> */
    private static function present(array $row, int $now): array {
        $linked = $row['transaction_id'] !== null;
        return ['id' => (int)$row['id'], 'endToEndId' => (string)$row['end_to_end_id'],
            'txid' => $row['txid'] === null ? null : (string)$row['txid'],
            'amountCents' => (int)$row['amount'], 'receivedAt' => (int)$row['received_at'],
            'bookingDate' => (string)$row['booking_date'],
            'payerName' => $row['payer_name'] === null ? null : (string)$row['payer_name'],
            'transactionId' => $linked ? (int)$row['transaction_id'] : null,
            'overdue' => !$linked && (int)$row['received_at'] < $now - self::OVERDUE_DAYS * 86400];
    }
}
