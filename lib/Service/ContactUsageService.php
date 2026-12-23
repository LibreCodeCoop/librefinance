<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * When each contact was last used: the latest of its documents, bills and
 * payments. The selection lists open with the contacts in use and leave the
 * others to the search, so nothing is archived or changed here.
 *
 * Cancelled documents and archived history do not count as use. A contact
 * registered by hand counts from its registration; an imported one does not,
 * because its registration date is only the day of the import. Documents dated
 * ahead are reported apart: they keep the contact in use without making it the
 * last one used.
 */
final class ContactUsageService {
    /** Years without use after which a contact leaves the opening list, unless the workspace sets another. */
    public const DEFAULT_YEARS = 2;
    public const MAX_YEARS = 10;
    private const NOT_USE = ['cancelled', 'archived'];

    public function __construct(private IDBConnection $db, private BusinessClock $clock) {}

    /** The workspace's setting: 1 to MAX_YEARS, 0 to always list every contact; anything else is the default. */
    public static function years(mixed $setting): int {
        return is_numeric($setting) && (int)$setting >= 0 && (int)$setting <= self::MAX_YEARS
            ? (int)$setting : self::DEFAULT_YEARS;
    }

    /**
     * The caller has already authorized the workspace and read these contacts in it.
     *
     * @param array<int,int> $registered contact id => registration time (epoch seconds)
     * @return array<int,array{on:?string,planned:bool}> last use (YYYY-MM-DD, never after today; null when
     *     never used) and whether a document is dated ahead
     */
    public function lastUsed(int $spaceId, array $registered): array {
        if ($registered === []) {
            return [];
        }
        $ids = array_keys($registered);
        $today = $this->clock->today($spaceId);
        $last = array_fill_keys($ids, ['on' => null, 'planned' => false]);
        $use = static function (int $id, string $date) use (&$last): void {
            if ($date !== '' && $date > ($last[$id]['on'] ?? '')) {
                $last[$id]['on'] = $date;
            }
        };
        $imported = $this->imported($spaceId, $ids);
        foreach ($registered as $id => $time) {
            if (!isset($imported[$id]) && $time > 0) {
                $use($id, $this->clock->dateOf($time, $spaceId));
            }
        }
        foreach ([
            $this->latest($spaceId, $ids, $today, 'lfi_invoices', 'issue_on'),
            $this->latest($spaceId, $ids, $today, 'lfob_obligations', 'issued_on'),
            $this->latest($spaceId, $ids, $today, 'lfi_invoices', 'effective_on', 'lfi_allocations', 'invoice_id', true),
            $this->latest($spaceId, $ids, $today, 'lfi_invoices', 'booking_date', 'lfi_hist_payments', 'invoice_id'),
            $this->latest($spaceId, $ids, $today, 'lfob_obligations', 'paid_on', 'lfob_settlements', 'obligation_id'),
        ] as $dates) {
            foreach ($dates as $id => [$past, $any]) {
                $use($id, $past);
                $last[$id]['planned'] = $last[$id]['planned'] || $any > $today;
            }
        }
        foreach ($this->paid($spaceId, $ids) as $id => $time) {
            $use($id, $this->clock->dateOf($time, $spaceId));
        }
        return $last;
    }

    /**
     * Latest date per contact in its documents, or in the payments of its documents.
     *
     * @param list<int> $ids
     * @return array<int,array{string,string}> the latest up to today ('' without one) and the latest of all
     */
    private function latest(int $spaceId, array $ids, string $today, string $documents, string $date,
        ?string $payments = null, string $reference = '', bool $journal = false): array {
        $q = $this->db->getQueryBuilder();
        $q->select('d.contact_id')->from($documents, 'd');
        $source = 'd';
        if ($payments !== null) {
            $q->innerJoin('d', $payments, 'p', 'p.' . $reference . ' = d.id AND p.space_id = d.space_id');
            $source = 'p';
        }
        if ($journal) {
            $q->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id');
            $source = 'j';
        }
        $column = $source . '.' . $date;
        $q->selectAlias($q->func()->max($column), 'latest')
            ->selectAlias($q->createFunction('MAX(CASE WHEN ' . $column . ' <= ' . $q->createNamedParameter($today)
                . ' THEN ' . $column . ' END)'), 'latest_past')
            ->where($q->expr()->eq('d.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('d.contact_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->notIn('d.status', $q->createNamedParameter(self::NOT_USE, IQueryBuilder::PARAM_STR_ARRAY)))
            ->groupBy('d.contact_id');
        $dates = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $dates[(int)$row['contact_id']] = [(string)$row['latest_past'], (string)$row['latest']];
        }
        return $dates;
    }

    /**
     * Payments sent through the bank, with or without a document.
     *
     * @param list<int> $ids
     * @return array<int,int>
     */
    private function paid(int $spaceId, array $ids): array {
        $q = $this->db->getQueryBuilder();
        $q->select('contact_id')->selectAlias($q->func()->max('paid_at'), 'last_at')
            ->from('lf_payment_batch_items')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('contact_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->isNotNull('paid_at'))
            ->groupBy('contact_id');
        $times = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $times[(int)$row['contact_id']] = (int)$row['last_at'];
        }
        return $times;
    }

    /**
     * @param list<int> $ids
     * @return array<int,true>
     */
    private function imported(int $spaceId, array $ids): array {
        $q = $this->db->getQueryBuilder();
        $q->selectDistinct('target_id')->from('lfm_records')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter('contact')))
            ->andWhere($q->expr()->in('target_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        $imported = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $imported[(int)$row['target_id']] = true;
        }
        return $imported;
    }
}
