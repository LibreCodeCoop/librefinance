<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\LedgerService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Read-only financial statements (reports module, reports.read) in the
 * workspace functional currency: the statement of financial position at a
 * date, the income statement, the changes in equity and the cash
 * flow of a period.
 */
class FinancialStatementService {
    private const REPORTS_MODULE = 'librefinance_reports';
    public const MAX_PERIOD_DAYS = 3660;

    public function __construct(private FinanceApi $finance, private IDBConnection $db) {}

    /** @return array<string, mixed> */
    public function balanceSheet(int $spaceId, string $date): array {
        $this->finance->requireModuleCapability($spaceId, self::REPORTS_MODULE, 'reports.read');
        self::date($date);
        $currency = $this->currency($spaceId);
        $balances = $this->movements($spaceId, null, $date, false);
        $accounts = [];
        foreach ($this->accounts($spaceId) as $row) {
            $accounts[] = $row + ['balanceMinor' => $balances[$row['id']] ?? 0];
        }
        return $currency + ['date' => $date] + BalanceSheet::build($accounts);
    }

    /**
     * Movement of result accounts in [$from, $to], without year-end closing
     * journals (and their reversals): a closed year still shows its result.
     *
     * @return array<string, mixed>
     */
    public function incomeStatement(int $spaceId, string $from, string $to): array {
        $this->finance->requireModuleCapability($spaceId, self::REPORTS_MODULE, 'reports.read');
        self::period($from, $to);
        $currency = $this->currency($spaceId);
        $movements = $this->movements($spaceId, $from, $to, true);
        $accounts = [];
        foreach ($this->accounts($spaceId) as $row) {
            $accounts[] = $row + ['movementMinor' => $movements[$row['id']] ?? 0];
        }
        return $currency + ['from' => $from, 'to' => $to] + IncomeStatement::build($accounts);
    }

    /**
     * Equity accounts from their opening to their closing balance in [$from, $to].
     *
     * @return array<string, mixed>
     */
    public function equityChanges(int $spaceId, string $from, string $to): array {
        $this->finance->requireModuleCapability($spaceId, self::REPORTS_MODULE, 'reports.read');
        $start = self::period($from, $to);
        $currency = $this->currency($spaceId);
        $opening = $this->movements($spaceId, null, $start->modify('-1 day')->format('Y-m-d'), false);
        $all = $this->movements($spaceId, $from, $to, false);
        $other = $this->movements($spaceId, $from, $to, true);
        $accounts = [];
        foreach ($this->accounts($spaceId) as $row) {
            $id = $row['id'];
            $accounts[] = $row + ['openingMinor' => $opening[$id] ?? 0,
                'closingMinor' => ($all[$id] ?? 0) - ($other[$id] ?? 0), 'otherMinor' => $other[$id] ?? 0];
        }
        return $currency + ['from' => $from, 'to' => $to] + EquityChanges::build($accounts);
    }

    /**
     * Cash flow of [$from, $to] by the indirect method, without year-end
     * closing journals (they only move the result inside equity).
     *
     * @return array<string, mixed>
     */
    public function cashFlowStatement(int $spaceId, string $from, string $to): array {
        $this->finance->requireModuleCapability($spaceId, self::REPORTS_MODULE, 'reports.read');
        $start = self::period($from, $to);
        $currency = $this->currency($spaceId);
        $opening = $this->movements($spaceId, null, $start->modify('-1 day')->format('Y-m-d'), false);
        $movements = $this->movements($spaceId, $from, $to, true);
        $accounts = [];
        foreach ($this->accounts($spaceId) as $row) {
            $accounts[] = $row + ['openingMinor' => $opening[$row['id']] ?? 0, 'movementMinor' => $movements[$row['id']] ?? 0];
        }
        return $currency + ['from' => $from, 'to' => $to] + CashFlowStatement::build($accounts);
    }

    /** Validates an inclusive period and returns its first day. */
    private static function period(string $from, string $to): DateTimeImmutable {
        $start = self::date($from);
        $end = self::date($to);
        if ($end < $start || (int)$start->diff($end)->days >= self::MAX_PERIOD_DAYS) {
            throw new DomainException('invalid_period');
        }
        return $start;
    }

    private static function date(string $value): DateTimeImmutable {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
        return $date;
    }

    /** @return array{currency:string,currencyPrecision:int} */
    private function currency(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $currency = $q->executeQuery()->fetchOne();
        if ($currency === false) {
            throw new DomainException('space_not_found');
        }
        $meta = CurrencyMetadata::readMetadata((string)$currency);
        return ['currency' => (string)$currency, 'currencyPrecision' => (int)$meta['currencyPrecision']];
    }

    /** @return list<array{id:int,code:string,name:string,class:string,kind:string,parentId:?int,nature:?string,isCash:bool,activity:?string}> in code order */
    private function accounts(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'name', 'class', 'kind', 'parent_id', 'nature', 'is_bank', 'cash_flow_activity')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('code', 'ASC')->addOrderBy('id', 'ASC');
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $out[] = [
                'id' => (int)$row['id'],
                'code' => (string)$row['code'],
                'name' => (string)$row['name'],
                'class' => (string)$row['class'],
                'kind' => (string)$row['kind'],
                'parentId' => $row['parent_id'] === null ? null : (int)$row['parent_id'],
                'nature' => ($row['nature'] ?? null) === null || $row['nature'] === '' ? null : (string)$row['nature'],
                'isCash' => (bool)$row['is_bank'],
                'activity' => $row['cash_flow_activity'] === null ? null : (string)$row['cash_flow_activity'],
            ];
        }
        return $out;
    }

    /**
     * Functional sum per account of postings dated in [$from, $to] ($from null
     * = since the beginning), optionally without year-end closing journals.
     *
     * @return array<int, int>
     */
    private function movements(int $spaceId, ?string $from, string $to, bool $withoutClosing): array {
        $q = $this->db->getQueryBuilder();
        $q->select('p.account_id')->selectAlias($q->func()->sum('p.amount_minor'), 'total')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', $q->expr()->eq('j.id', 'p.journal_id'))
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($to)))
            ->groupBy('p.account_id');
        if ($from !== null) {
            $q->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter($from)));
        }
        if ($withoutClosing) {
            $closing = $this->closingJournalIds($spaceId);
            if ($closing !== []) {
                $q->andWhere($q->expr()->notIn('p.journal_id', $q->createNamedParameter($closing, IQueryBuilder::PARAM_INT_ARRAY)));
            }
        }
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $value = (string)$row['total'];
            if (preg_match('/^-?\d{1,18}$/D', $value) !== 1) {
                throw new DomainException('amount_out_of_range');
            }
            $out[(int)$row['account_id']] = (int)$value;
        }
        return $out;
    }

    /** Year-end closing journals of every year and their reversals. @return list<int> */
    private function closingJournalIds(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->like('external_key', $q->createNamedParameter(
                $this->db->escapeLikeParameter(LedgerService::CLOSING_KEY_PREFIX) . '%')));
        $ids = array_map('intval', $q->executeQuery()->fetchFirstColumn());
        if ($ids === []) {
            return [];
        }
        $r = $this->db->getQueryBuilder();
        $r->select('id')->from('lf_journals')
            ->where($r->expr()->eq('space_id', $r->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($r->expr()->in('reversed_journal_id', $r->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        return array_values(array_unique(array_merge($ids, array_map('intval', $r->executeQuery()->fetchFirstColumn()))));
    }
}
