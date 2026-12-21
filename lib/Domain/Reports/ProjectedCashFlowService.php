<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\BusinessClock;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Read-only projected cash flow: what is expected to come in and go out, month
 * by month, from today on.
 *
 * Sources, each counted once:
 *  - open and partially settled payables/receivables (the canonical titles,
 *    including those created when a sales or purchase document is issued),
 *    by their due date, for their outstanding amount (amount minus paid);
 *  - optionally, draft sales and purchase documents (not yet titles), by their
 *    due date, for their total. Drafts are reported apart from titles so the
 *    forecast never passes them off as confirmed amounts;
 *  - optionally, scheduled occurrences of approved recurrences (titles and
 *    documents) not generated yet, by their due date, for the approved
 *    amount. They are reported apart as well. Once generated they become a
 *    title or a draft and are counted there instead, never twice.
 *
 * Items already past due on the reference date are reported as "overdue" and
 * are NOT folded into the projected balance: whether and when they will be
 * paid is unknown. The opening balance is the realized balance of the bank
 * accounts through the reference date. Only amounts in the book currency are
 * projected; other currencies are counted, never converted. Nothing is written.
 */
final class ProjectedCashFlowService {
    private const REPORTS_MODULE = 'librefinance_reports';
    private const OBLIGATIONS_MODULE = 'librefinance_obligations';
    private const INVOICING_MODULE = 'librefinance_invoicing';
    public const MAX_MONTHS = 24;
    public const MAX_ITEMS = 5000;
    /** Overdue rows listed for review (most recent first); their totals are always complete. */
    public const MAX_OVERDUE_ITEMS = 500;
    public const OVERDUE = 'overdue';

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private BusinessClock $clock) {}

    /** @return array<string,mixed> */
    public function projection(int $spaceId, string $asOf = '', int $months = 6, bool $includeDrafts = true,
        bool $includeScheduled = true): array {
        $this->finance->requireModuleCapability($spaceId, self::REPORTS_MODULE, 'reports.read');
        $this->finance->requireModuleCapability($spaceId, self::OBLIGATIONS_MODULE, 'obligations.read');
        $today = $this->clock->today($spaceId);
        if ($asOf === '') {
            $asOf = $today;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $asOf, new \DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $asOf) {
            throw new DomainException('invalid_date');
        }
        // Statuses and paid amounts are current, so a past reference date
        // would mix today's settlements with an older bank balance.
        if ($asOf < $today) {
            throw new DomainException('invalid_date');
        }
        if ($months < 1 || $months > self::MAX_MONTHS) {
            throw new DomainException('invalid_period');
        }
        $monthKeys = self::monthKeys($asOf, $months);
        $through = $day->modify('first day of this month')->modify('+' . $months . ' months')
            ->modify('-1 day')->format('Y-m-d');

        $documentsReadable = false;
        if ($includeDrafts || $includeScheduled) {
            try {
                $this->finance->requireModuleCapability($spaceId, self::INVOICING_MODULE, 'invoice.read');
                $documentsReadable = true;
            } catch (DomainException $e) {
                // Without the documents module (or the right to read it) the
                // projection still stands on titles alone, and says so.
                if (!in_array($e->getMessage(), ['module_disabled', 'module_not_found', 'permission_denied'], true)) {
                    throw $e;
                }
            }
        }
        $draftsAvailable = $includeDrafts && $documentsReadable;

        // Realized bank balance through the reference date: everything before the next day.
        $next = $day->modify('+1 day')->format('Y-m-d');
        $realized = $this->finance->cashFlow($spaceId, self::REPORTS_MODULE, $next, $next);
        $currency = (string)$realized['currency'];

        // Upcoming rows are fetched whole; overdue ones (possibly many stale
        // old titles or drafts) are summed in SQL and only the most recent listed.
        $rows = $this->titles($spaceId, $asOf, $through);
        $overdueRows = $this->titles($spaceId, '', $asOf, self::MAX_OVERDUE_ITEMS);
        $overdueTotals = $this->overdueTotals($spaceId, $asOf, 'lfob_obligations', 'amount_minor',
            'title', ['open', 'partial']);
        if ($draftsAvailable) {
            $rows = array_merge($rows, $this->drafts($spaceId, $asOf, $through));
            $overdueRows = array_merge($overdueRows, $this->drafts($spaceId, '', $asOf, self::MAX_OVERDUE_ITEMS));
            $overdueTotals = array_merge($overdueTotals, $this->overdueTotals($spaceId, $asOf, 'lfi_invoices',
                'total_minor', 'draft', ['draft']));
        }
        if ($includeScheduled) {
            $rows = array_merge($rows, $this->scheduledTitles($spaceId, $asOf, $through));
            if ($documentsReadable) {
                $rows = array_merge($rows, $this->scheduledDocuments($spaceId, $asOf, $through));
            }
        }
        if (count($rows) > self::MAX_ITEMS) {
            throw new DomainException('projection_scope_too_large');
        }
        $overdueListed = count($overdueRows);
        $rows = array_merge($rows, $overdueRows);
        $names = $this->contactNames($spaceId, array_values(array_unique(array_filter(
            array_map(static fn(array $r): ?int => $r['contactId'], $rows)))));
        foreach ($rows as &$row) {
            $row['contactName'] = $row['contactId'] !== null ? ($names[$row['contactId']] ?? null) : null;
        }
        unset($row);

        $result = self::aggregate($rows, $asOf, $monthKeys, (int)$realized['openingMinor'], $currency,
            $overdueTotals);
        $result['overdueItemsTruncated'] = $overdueListed < $result['overdue']['count'];
        return [
            'asOf' => $asOf,
            'through' => $through,
            'currency' => $currency,
            'currencyPrecision' => $realized['currencyPrecision'],
            'currencyMetadataVersion' => $realized['currencyMetadataVersion'],
            'includeDrafts' => $includeDrafts,
            'draftsAvailable' => $draftsAvailable,
            'includeScheduled' => $includeScheduled,
            'scheduledDocumentsAvailable' => $includeScheduled && $documentsReadable,
        ] + $result + [
            'basis' => $includeScheduled ? 'open_titles_drafts_and_scheduled_by_due_date' : 'open_titles_and_drafts_by_due_date',
            'isForecast' => true,
        ];
    }

    /** @return list<string> YYYY-MM keys starting at the reference month */
    public static function monthKeys(string $asOf, int $months): array {
        $first = new \DateTimeImmutable(substr($asOf, 0, 7) . '-01', new \DateTimeZone('UTC'));
        $keys = [];
        for ($i = 0; $i < $months; $i++) {
            $keys[] = $first->modify('+' . $i . ' months')->format('Y-m');
        }
        return $keys;
    }

    /**
     * Pure aggregation, kept apart from the reads so it can be tested alone.
     *
     * @param list<array{source:string,id:int,direction:string,reference:string,description:string,
     *     contactId:?int,contactName?:?string,dueOn:string,openMinor:int,currency:string}> $rows
     * @param list<string> $monthKeys
     * @param list<array{source:string,direction:string,currency:string,count:int,openMinor:int}>|null $overdueTotals
     *     Complete overdue totals computed apart; when given, overdue rows only feed the item list.
     * @return array<string,mixed>
     */
    public static function aggregate(array $rows, string $asOf, array $monthKeys, int $openingMinor,
        string $currency, ?array $overdueTotals = null): array {
        $empty = static fn(): array => ['receivableMinor' => 0, 'payableMinor' => 0,
            'draftReceivableMinor' => 0, 'draftPayableMinor' => 0,
            'scheduledReceivableMinor' => 0, 'scheduledPayableMinor' => 0, 'count' => 0];
        $buckets = [self::OVERDUE => $empty()];
        foreach ($monthKeys as $key) {
            $buckets[$key] = $empty();
        }
        $items = [];
        $otherCurrencyCount = 0;
        foreach ($rows as $row) {
            if ($row['openMinor'] <= 0) {
                continue;
            }
            if ($row['currency'] !== $currency) {
                $otherCurrencyCount++;
                continue;
            }
            $period = $row['dueOn'] < $asOf ? self::OVERDUE : substr($row['dueOn'], 0, 7);
            if (!isset($buckets[$period])) {
                continue;
            }
            $field = lcfirst(self::prefix($row['source'])
                . ($row['direction'] === 'receivable' ? 'Receivable' : 'Payable') . 'Minor');
            if ($period !== self::OVERDUE || $overdueTotals === null) {
                $buckets[$period][$field] = self::add($buckets[$period][$field], $row['openMinor']);
                $buckets[$period]['count']++;
            }
            $items[] = [
                'source' => $row['source'], 'id' => $row['id'], 'direction' => $row['direction'],
                'reference' => $row['reference'], 'description' => $row['description'],
                'contactId' => $row['contactId'], 'contactName' => $row['contactName'] ?? null,
                'dueOn' => $row['dueOn'], 'openMinor' => $row['openMinor'], 'period' => $period,
            ];
        }
        foreach ($overdueTotals ?? [] as $total) {
            if ($total['currency'] !== $currency || $total['openMinor'] <= 0) {
                continue;
            }
            $field = lcfirst(self::prefix($total['source'])
                . ($total['direction'] === 'receivable' ? 'Receivable' : 'Payable') . 'Minor');
            $buckets[self::OVERDUE][$field] = self::add($buckets[self::OVERDUE][$field], $total['openMinor']);
            $buckets[self::OVERDUE]['count'] += $total['count'];
        }
        usort($items, static fn(array $a, array $b): int =>
            [$a['dueOn'], $a['source'], $a['id']] <=> [$b['dueOn'], $b['source'], $b['id']]);

        $balance = $openingMinor;
        $inflow = 0;
        $outflow = 0;
        $months = [];
        foreach ($monthKeys as $key) {
            $b = $buckets[$key];
            $in = self::add(self::add($b['receivableMinor'], $b['draftReceivableMinor']), $b['scheduledReceivableMinor']);
            $out = self::add(self::add($b['payableMinor'], $b['draftPayableMinor']), $b['scheduledPayableMinor']);
            $net = self::add($in, -$out);
            $balance = self::add($balance, $net);
            $inflow = self::add($inflow, $in);
            $outflow = self::add($outflow, $out);
            $months[] = ['month' => $key] + $b + [
                'inflowMinor' => $in, 'outflowMinor' => $out, 'netMinor' => $net, 'balanceMinor' => $balance,
            ];
        }
        return [
            'openingMinor' => $openingMinor,
            'overdue' => $buckets[self::OVERDUE],
            'months' => $months,
            'inflowMinor' => $inflow,
            'outflowMinor' => $outflow,
            'closingMinor' => $balance,
            'otherCurrencyCount' => $otherCurrencyCount,
            'items' => $items,
        ];
    }

    private static function prefix(string $source): string {
        return match ($source) {
            'draft' => 'draft',
            'scheduled' => 'scheduled',
            default => '',
        };
    }

    /**
     * Occurrences of live title recurrences not generated yet (pending, or blocked and
     * waiting for a fix), current template version only, due inside the window.
     *
     * @return list<array<string,mixed>>
     */
    private function scheduledTitles(int $spaceId, string $from, string $through): array {
        $q = $this->db->getQueryBuilder();
        $q->select('o.id', 'o.template_id', 'o.template_version', 'o.occurrence_index', 'o.due_on',
                't.kind', 't.description', 't.contact_id', 't.amount_minor', 't.currency')
            ->from('lfob_rec_occurrences', 'o')
            ->innerJoin('o', 'lfob_rec_templates', 't', 't.id = o.template_id AND t.version = o.template_version')
            ->where($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('o.status', $q->createNamedParameter(['pending', 'blocked'],
                IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->eq('t.status', $q->createNamedParameter('active')))
            ->andWhere($q->expr()->eq('t.paused', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gte('o.due_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('o.due_on', $q->createNamedParameter($through)))
            ->orderBy('o.id', 'ASC')->setMaxResults(self::MAX_ITEMS + 1);
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $out[] = [
                'source' => 'scheduled', 'id' => (int)$r['id'],
                'direction' => $r['kind'] === 'payable' ? 'payable' : 'receivable',
                'reference' => sprintf('LF-REC-%d-V%d-%d', (int)$r['template_id'], (int)$r['template_version'],
                    (int)$r['occurrence_index']),
                'description' => (string)$r['description'],
                'contactId' => $r['contact_id'] === null ? null : (int)$r['contact_id'],
                'dueOn' => (string)$r['due_on'], 'openMinor' => (int)$r['amount_minor'],
                'currency' => (string)$r['currency'],
            ];
        }
        return $out;
    }

    /**
     * Occurrences of live document recurrences whose draft does not exist yet.
     *
     * @return list<array<string,mixed>>
     */
    private function scheduledDocuments(int $spaceId, string $from, string $through): array {
        $q = $this->db->getQueryBuilder();
        $q->select('o.id', 'o.template_id', 'o.occurrence_index', 'o.due_on', 'o.expected_total_minor',
                't.kind', 't.number_prefix', 't.contact_id', 't.currency')
            ->from('lfi_rec_occurrences', 'o')
            ->innerJoin('o', 'lfi_rec_templates', 't', 't.id = o.template_id')
            ->where($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('o.status', $q->createNamedParameter(['pending', 'claimed', 'blocked'],
                IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->eq('t.status', $q->createNamedParameter('active')))
            // A draft written by an interrupted run already counts as a draft, never twice.
            ->andWhere($q->expr()->isNull('o.invoice_id'))
            ->andWhere($q->expr()->gte('o.due_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('o.due_on', $q->createNamedParameter($through)))
            ->orderBy('o.id', 'ASC')->setMaxResults(self::MAX_ITEMS + 1);
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $out[] = [
                'source' => 'scheduled', 'id' => (int)$r['id'],
                'direction' => $r['kind'] === 'bill' ? 'payable' : 'receivable',
                'reference' => sprintf('%s-%d-%d', (string)$r['number_prefix'], (int)$r['template_id'],
                    (int)$r['occurrence_index']),
                'description' => '',
                'contactId' => $r['contact_id'] === null ? null : (int)$r['contact_id'],
                'dueOn' => (string)$r['due_on'], 'openMinor' => (int)$r['expected_total_minor'],
                'currency' => (string)$r['currency'],
            ];
        }
        return $out;
    }

    /** Exact integer addition; overflow is an error, never a float. */
    private static function add(int $a, int $b): int {
        if (($b > 0 && $a > PHP_INT_MAX - $b) || ($b < 0 && $a < PHP_INT_MIN - $b)) {
            throw new DomainException('money_overflow');
        }
        return $a + $b;
    }

    /** @return list<array<string,mixed>> */
    private function titles(int $spaceId, string $from, string $before, int $limit = self::MAX_ITEMS + 1): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'kind', 'reference', 'description', 'contact_id', 'amount_minor', 'paid_minor',
            'currency', 'due_on')
            ->from('lfob_obligations')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(['open', 'partial'],
                IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->gt('amount_minor', 'paid_minor'));
        $this->dueWindow($q, $from, $before, $limit);
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $out[] = [
                'source' => 'title', 'id' => (int)$r['id'],
                'direction' => $r['kind'] === 'payable' ? 'payable' : 'receivable',
                'reference' => (string)$r['reference'], 'description' => (string)$r['description'],
                'contactId' => $r['contact_id'] === null ? null : (int)$r['contact_id'],
                'dueOn' => (string)$r['due_on'],
                'openMinor' => (int)$r['amount_minor'] - (int)$r['paid_minor'],
                'currency' => (string)$r['currency'],
            ];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function drafts(int $spaceId, string $from, string $before, int $limit = self::MAX_ITEMS + 1): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'kind', 'number', 'contact_id', 'total_minor', 'paid_minor', 'currency', 'due_on')
            ->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('draft')))
            ->andWhere($q->expr()->gt('total_minor', 'paid_minor'));
        $this->dueWindow($q, $from, $before, $limit);
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $out[] = [
                'source' => 'draft', 'id' => (int)$r['id'],
                'direction' => $r['kind'] === 'bill' ? 'payable' : 'receivable',
                'reference' => (string)$r['number'], 'description' => '',
                'contactId' => $r['contact_id'] === null ? null : (int)$r['contact_id'],
                'dueOn' => (string)$r['due_on'],
                'openMinor' => (int)$r['total_minor'] - (int)$r['paid_minor'],
                'currency' => (string)$r['currency'],
            ];
        }
        return $out;
    }

    /**
     * Upcoming window [$from, $through] (inclusive, ascending) when $from is
     * given; otherwise the overdue window due_on < $before, most recent first.
     */
    private function dueWindow(IQueryBuilder $q, string $from, string $before, int $limit): void {
        if ($from !== '') {
            $q->andWhere($q->expr()->gte('due_on', $q->createNamedParameter($from)))
                ->andWhere($q->expr()->lte('due_on', $q->createNamedParameter($before)))
                ->orderBy('id', 'ASC');
        } else {
            $q->andWhere($q->expr()->lt('due_on', $q->createNamedParameter($before)))
                ->orderBy('due_on', 'DESC')->addOrderBy('id', 'DESC');
        }
        $q->setMaxResults($limit);
    }

    /**
     * Complete overdue totals by kind and currency, summed in SQL.
     *
     * @param list<string> $statuses
     * @return list<array{source:string,direction:string,currency:string,count:int,openMinor:int}>
     */
    private function overdueTotals(int $spaceId, string $asOf, string $table, string $amountColumn,
        string $source, array $statuses): array {
        $q = $this->db->getQueryBuilder();
        $q->select('kind', 'currency')
            ->selectAlias($q->func()->count('*'), 'n')
            ->selectAlias($q->createFunction('SUM(' . $amountColumn . ' - paid_minor)'), 'open_minor')
            ->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter($statuses, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->gt($amountColumn, 'paid_minor'))
            ->andWhere($q->expr()->lt('due_on', $q->createNamedParameter($asOf)))
            ->groupBy('kind', 'currency');
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $out[] = ['source' => $source,
                'direction' => in_array($r['kind'], ['payable', 'bill'], true) ? 'payable' : 'receivable',
                'currency' => (string)$r['currency'], 'count' => (int)$r['n'], 'openMinor' => (int)$r['open_minor']];
        }
        return $out;
    }

    /**
     * @param list<int> $ids
     * @return array<int,string>
     */
    private function contactNames(int $spaceId, array $ids): array {
        $names = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'name')->from('lf_contacts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
                $names[(int)$r['id']] = (string)$r['name'];
            }
        }
        return $names;
    }
}
