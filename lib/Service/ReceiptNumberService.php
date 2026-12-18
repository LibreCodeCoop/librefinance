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
use OCP\IUserSession;

/**
 * Payment receipt numbers: one immutable number per posted journal, assigned by the server from a
 * per-workspace series inside the caller's transaction. Nobody types a number: the next one is taken
 * from the series row under a row lock, a number is never reused and a gap stays visible. The series
 * restarts every year (default) or runs forever; the workspace format renders it with literal text,
 * {year}, {yy} and {seq} or {seq:N} (zero padded to N digits). The rendered number is stored as it was
 * rendered, so a later format change never rewrites an assigned number.
 *
 * Numbers of earlier systems are recorded with assignImported (manager only, explicit sequence),
 * which also moves the series past them.
 */
final class ReceiptNumberService {
    public const DEFAULT_FORMAT = '{seq}';
    private const MAX_SEQ = 999999999999;
    private const FORMAT = '/\A(?:[A-Za-z0-9 ._#-]|\{year\}|\{yy\}|\{seq(?::(?:[1-9]|1[0-2]))?\})+\z/D';
    private const NO_RESET = '*';

    public function __construct(
        private AccessService $access,
        private IDBConnection $db,
        private IUserSession $session,
    ) {}

    /** @return array{format:string,yearlyReset:bool,inUse:bool} */
    public function settings(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        return $this->settingsView($spaceId);
    }

    /** @return array{format:string,yearlyReset:bool,inUse:bool} */
    public function configure(int $spaceId, string $format, bool $yearlyReset): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.configure');
        self::validateFormat($format);
        $uid = $this->uid();
        $this->db->beginTransaction();
        try {
            $this->lockFormat($spaceId);
            $current = $this->format($spaceId);
            // The reset rule decides the series key; changing it after a number exists would restart or
            // merge series, so it is fixed once the first number is assigned. The text format is not.
            if ($current['yearlyReset'] !== $yearlyReset && $this->inUse($spaceId)) {
                throw new DomainException('receipt_series_in_use');
            }
            $values = ['format' => $format, 'yearly_reset' => $yearlyReset ? 1 : 0,
                'updated_by' => $uid, 'updated_at' => time()];
            // The row exists and is locked (lockFormat): payments wait for this change, and this change waits
            // for payments in flight, so a number is never assigned under a reset rule being replaced.
            $q = $this->db->getQueryBuilder();
            $q->update('lf_receipt_formats')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            foreach ($values as $column => $value) {
                $q->set($column, $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT
                    : IQueryBuilder::PARAM_STR));
            }
            $q->executeStatement();
            $view = $this->settingsView($spaceId);
            $this->db->commit();
            return $view;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Assign the next number of the series to a posted journal (idempotent: a journal that already has a
     * number returns it unchanged). Joins the caller's transaction when there is one.
     *
     * @return array{journalId:int,number:string,seq:int,period:string,origin:string}
     */
    public function assignNext(int $spaceId, int $journalId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $uid = $this->uid();
        $this->db->beginTransaction();
        try {
            // Every assignment of the workspace waits on the format row first, so the journal check below sees
            // a number another request committed meanwhile (and reads no snapshot taken before the lock).
            $this->lockFormat($spaceId);
            $existing = $this->byJournal($spaceId, $journalId);
            if ($existing !== null) {
                $this->db->commit();
                return $existing;
            }
            $date = $this->postedJournalDate($spaceId, $journalId);
            $format = $this->format($spaceId);
            $period = $format['yearlyReset'] ? substr($date, 0, 4) : self::NO_RESET;
            $this->ensureSeries($spaceId, $period);
            $q = $this->db->getQueryBuilder();
            $q->update('lf_receipt_series')
                ->set('next_seq', $q->createFunction('next_seq + 1'))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('period', $q->createNamedParameter($period)));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('concurrent_change');
            }
            $s = $this->db->getQueryBuilder();
            $s->select('next_seq')->from('lf_receipt_series')
                ->where($s->expr()->eq('space_id', $s->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($s->expr()->eq('period', $s->createNamedParameter($period)));
            $seq = (int)$s->executeQuery()->fetchOne() - 1;
            if ($seq < 1 || $seq > self::MAX_SEQ) {
                throw new DomainException('receipt_series_exhausted');
            }
            $view = $this->insertNumber($spaceId, $journalId, $period, $seq,
                self::render($format['format'], $seq, $date), 'assigned', $uid);
            $this->db->commit();
            return $view;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Record the number an earlier system gave to a payment (migration). The sequence is explicit and
     * belongs to the series of the journal date; the series moves past it. An exact repeat is a replay;
     * another number for the same journal, or the same sequence on another journal, is a conflict.
     *
     * @return array{journalId:int,number:string,seq:int,period:string,origin:string}
     */
    public function assignImported(int $spaceId, int $journalId, int $seq): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.configure');
        if ($seq < 1 || $seq > self::MAX_SEQ) {
            throw new DomainException('invalid_receipt_sequence');
        }
        $uid = $this->uid();
        $this->db->beginTransaction();
        try {
            // Serialized with every other assignment of the workspace before any read (see assignNext()).
            $this->lockFormat($spaceId);
            $date = $this->postedJournalDate($spaceId, $journalId);
            $format = $this->format($spaceId);
            $period = $format['yearlyReset'] ? substr($date, 0, 4) : self::NO_RESET;
            $existing = $this->byJournal($spaceId, $journalId);
            if ($existing !== null) {
                if ($existing['period'] !== $period || $existing['seq'] !== $seq) {
                    throw new DomainException('receipt_number_conflict');
                }
                $this->db->commit();
                return $existing;
            }
            if ($this->seqTaken($spaceId, $period, $seq)) {
                throw new DomainException('receipt_number_conflict');
            }
            $this->ensureSeries($spaceId, $period);
            $q = $this->db->getQueryBuilder();
            $q->update('lf_receipt_series')
                ->set('next_seq', $q->createNamedParameter($seq + 1, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('period', $q->createNamedParameter($period)))
                ->andWhere($q->expr()->lte('next_seq', $q->createNamedParameter($seq, IQueryBuilder::PARAM_INT)));
            $q->executeStatement();
            try {
                $view = $this->insertNumber($spaceId, $journalId, $period, $seq,
                    self::render($format['format'], $seq, $date), 'imported', $uid);
            } catch (\OCP\DB\Exception $e) {
                if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    throw new DomainException('receipt_number_conflict');
                }
                throw $e;
            }
            $this->db->commit();
            return $view;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Number of one journal, or null (read capability). */
    public function forJournal(int $spaceId, int $journalId): ?string {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        return $this->byJournal($spaceId, $journalId)['number'] ?? null;
    }

    /**
     * Numbers of many journals, keyed by journal id (journals without a number are absent).
     *
     * @param list<int> $journalIds
     * @return array<int,string>
     */
    public function forJournals(int $spaceId, array $journalIds): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $journalIds))), 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('journal_id', 'number')->from('lf_receipt_numbers')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('journal_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $out[(int)$row['journal_id']] = (string)$row['number'];
            }
        }
        return $out;
    }

    public static function validateFormat(string $format): void {
        if (strlen($format) > 64 || !preg_match(self::FORMAT, $format)
            || preg_match_all('/\{seq(?::[0-9]+)?\}/', $format) !== 1) {
            throw new DomainException('invalid_receipt_format');
        }
        // The longest number the series can produce must fit too, or a later payment would fail.
        self::render($format, self::MAX_SEQ, '9999-12-31');
    }

    /** Render a number; $date is the journal date (YYYY-MM-DD). */
    public static function render(string $format, int $seq, string $date): string {
        $year = substr($date, 0, 4);
        $out = preg_replace_callback('/\{(year|yy|seq)(?::([0-9]+))?\}/', static function (array $m) use ($seq, $year): string {
            return match ($m[1]) {
                'year' => $year,
                'yy' => substr($year, 2, 2),
                default => isset($m[2]) && $m[2] !== '' ? str_pad((string)$seq, (int)$m[2], '0', STR_PAD_LEFT)
                    : (string)$seq,
            };
        }, $format);
        if ($out === null || $out === '' || strlen($out) > 64) {
            throw new DomainException('invalid_receipt_format');
        }
        return $out;
    }

    /**
     * Make sure the workspace format row exists (default values) and lock it for this transaction: payments and
     * configuration changes of one workspace are serialized on it.
     */
    private function lockFormat(int $spaceId): void {
        $this->db->insertIgnoreConflict('lf_receipt_formats', ['space_id' => $spaceId,
            'format' => self::DEFAULT_FORMAT, 'yearly_reset' => 1, 'updated_by' => '', 'updated_at' => 0]);
        $q = $this->db->getQueryBuilder();
        $q->update('lf_receipt_formats')
            ->set('space_id', 'space_id')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
    }

    /** @return array{format:string,yearlyReset:bool,inUse:bool} */
    private function settingsView(int $spaceId): array {
        return $this->format($spaceId) + ['inUse' => $this->inUse($spaceId)];
    }

    /** @return array{format:string,yearlyReset:bool} */
    private function format(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('format', 'yearly_reset')->from('lf_receipt_formats')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            return ['format' => self::DEFAULT_FORMAT, 'yearlyReset' => true];
        }
        return ['format' => (string)$row['format'], 'yearlyReset' => (int)$row['yearly_reset'] === 1];
    }

    private function inUse(int $spaceId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_receipt_numbers')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    private function postedJournalDate(int $spaceId, int $journalId): string {
        $q = $this->db->getQueryBuilder();
        $q->select('effective_on', 'status')->from('lf_journals')
            ->where($q->expr()->eq('id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('journal_not_found');
        }
        if ((string)$row['status'] !== 'posted') {
            throw new DomainException('journal_not_available');
        }
        return (string)$row['effective_on'];
    }

    /** Create the series row once; it starts after any sequence already recorded for the period. */
    private function ensureSeries(int $spaceId, string $period): void {
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->max('seq'))->from('lf_receipt_numbers')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('period', $q->createNamedParameter($period)));
        $max = (int)$q->executeQuery()->fetchOne();
        $this->db->insertIgnoreConflict('lf_receipt_series',
            ['space_id' => $spaceId, 'period' => $period, 'next_seq' => $max + 1]);
    }

    private function seqTaken(int $spaceId, string $period, int $seq): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_receipt_numbers')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('period', $q->createNamedParameter($period)))
            ->andWhere($q->expr()->eq('seq', $q->createNamedParameter($seq, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** @return array{journalId:int,number:string,seq:int,period:string,origin:string}|null */
    private function byJournal(int $spaceId, int $journalId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('journal_id', 'number', 'seq', 'period', 'origin')->from('lf_receipt_numbers')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : self::view($row);
    }

    /** @return array{journalId:int,number:string,seq:int,period:string,origin:string} */
    private function insertNumber(int $spaceId, int $journalId, string $period, int $seq, string $number,
        string $origin, string $uid): array {
        $q = $this->db->getQueryBuilder();
        $q->insert('lf_receipt_numbers')->values([
            'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
            'journal_id' => $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT),
            'period' => $q->createNamedParameter($period),
            'seq' => $q->createNamedParameter($seq, IQueryBuilder::PARAM_INT),
            'number' => $q->createNamedParameter($number),
            'origin' => $q->createNamedParameter($origin),
            'created_by' => $q->createNamedParameter($uid),
            'created_at' => $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
        ])->executeStatement();
        return self::view(['journal_id' => $journalId, 'number' => $number, 'seq' => $seq,
            'period' => $period, 'origin' => $origin]);
    }

    /**
     * @param array<string,mixed> $row
     * @return array{journalId:int,number:string,seq:int,period:string,origin:string}
     */
    private static function view(array $row): array {
        return ['journalId' => (int)$row['journal_id'], 'number' => (string)$row['number'],
            'seq' => (int)$row['seq'], 'period' => (string)$row['period'], 'origin' => (string)$row['origin']];
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
