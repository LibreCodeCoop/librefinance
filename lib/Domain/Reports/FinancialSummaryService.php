<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Domain\Invoicing\TaxCalculator;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\CategoryService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Read-only income, expense, income/expense, profit-and-loss and tax summaries
 * with drill-down and export, from authoritative records only.
 *
 * Two explicit, never-mixed sources (mixing them would double count a sale that
 * is both invoiced and banked):
 *  - ledger: posted revenue/expense postings of lf_journals (debit positive;
 *    income is the credit side). A posted reversal journal carries the
 *    opposite sign, so the net already contains it.
 *  - invoices: issued commercial documents of lfi_invoices (invoice = income,
 *    bill = expense), with the stored discount, tax and withholding evidence.
 *
 * Bases: accrual uses the journal date or the document issue date. Cash uses
 * journals that contain a bank posting (ledger) or the dated, posted and
 * unreversed settlement allocations (invoices). A document is recognized on
 * cash basis only when it is fully settled and the completing settlement falls
 * in the period; a partial settlement reports only the exact cash settled and
 * omits the component split (no proportional-rounding policy is invented).
 * Any document whose evidence is incomplete is counted and listed but its
 * values are omitted, never reported as zero. Amounts are integer minor units
 * serialized as decimal strings; currencies are never converted or mixed.
 */
final class FinancialSummaryService {
    private const REPORTS_MODULE = 'librefinance_reports';
    private const INVOICING_MODULE = 'librefinance_invoicing';
    public const REPORTS = ['income', 'expense', 'income_expense', 'profit_loss', 'tax'];
    private const PAGE_SIZE = 50;
    private const EXPORT_PAGE_SIZE = 250;
    private const CHUNK = 500;
    private const MAX_SCAN = 20000;
    private const MAX_GROUPS = 2000;
    private const JOURNAL_CATEGORY = 'COALESCE(j.category_id, jai.category_id, jri.category_id)';
    /** Row identifiers of accrued documents' payments, above any posting and exact in JavaScript. */
    private const ACCRUED_ID = 4_000_000_000_000_000;

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private LedgerQueryBudget $budget, private CategoryService $categories) {}

    /** @return array<string,mixed> */
    public function summary(int $spaceId, string $report, string $from, string $through, string $basis = 'accrual',
        string $source = '', int $categoryId = 0, string $currency = '', int $partyId = 0): array {
        $scope = $this->scope($spaceId, $report, $from, $through, $basis, $source, $categoryId, $currency, $partyId, false);
        return $this->budget->run($spaceId, fn(): array => $this->stableSummary($scope));
    }

    /** @return array<string,mixed> */
    public function detail(int $spaceId, string $report, string $from, string $through, string $basis = 'accrual',
        string $source = '', int $categoryId = 0, string $currency = '', int $partyId = 0,
        string $snapshot = '', int $afterId = 0, int $limit = self::PAGE_SIZE, bool $export = false): array {
        $scope = $this->scope($spaceId, $report, $from, $through, $basis, $source, $categoryId, $currency, $partyId, $export);
        if ($afterId < 0 || ($snapshot !== '' && !preg_match('/^[0-9a-f]{64}$/D', $snapshot))
            || ($afterId > 0 && $snapshot === '') || ($export && $snapshot === '')) {
            throw new DomainException('invalid_cursor');
        }
        $max = $export ? self::EXPORT_PAGE_SIZE : self::PAGE_SIZE;
        if ($limit < 1 || $limit > $max) {
            throw new DomainException('invalid_limit');
        }
        return $this->budget->run($spaceId, function () use ($scope, $snapshot, $afterId, $limit): array {
            if ($scope['source'] === 'invoices') {
                // Documents: one full classification at most (the first page); a continuation
                // is validated by a constant number of aggregate revision queries, so the cost of
                // an export is pages x page-size, not pages x scope.
                $summary = $snapshot === '' ? $this->readSummary($scope) : $this->tokenSummary($scope, $snapshot);
                [$rows, $next] = $this->documentRows($scope, $afterId, $limit);
                $this->verifyToken($scope, (string)$summary['snapshot']);
            } else {
                $summary = $this->readSummary($scope);
                if ($snapshot !== '' && !hash_equals((string)$summary['snapshot'], $snapshot)) {
                    throw new DomainException('ledger_report_changed');
                }
                [$rows, $next] = $this->ledgerRows($scope, $afterId, $limit);
                // Re-read after the page: every provider (including SQLite, where the
                // budget opens no read transaction) must describe one database state.
                $after = $this->readSummary($scope);
                if (!hash_equals((string)$summary['snapshot'], (string)$after['snapshot'])
                    || $summary['rowCount'] !== $after['rowCount']) {
                    throw new DomainException('ledger_report_changed');
                }
            }
            $this->authorize($scope);
            return [
                'report' => $scope['report'], 'source' => $scope['source'], 'basis' => $scope['basis'],
                'from' => $scope['from'], 'through' => $scope['through'],
                'snapshot' => $summary['snapshot'], 'rowCount' => $summary['rowCount'],
                'limited' => $summary['limited'], 'limitations' => $summary['limitations'],
                'rows' => $rows, 'nextAfterId' => $next,
            ];
        });
    }

    /**
     * Revenue and expense of the ledger by category, month and value of one dimension, on the accrual basis.
     *
     * The rows are the postings of summary(), each divided by its allocations to that dimension, and what was
     * never allocated comes with a null value. A posting is allocated in full or not at all, so for each
     * category and month the values and the unallocated rest add up exactly to summary().
     *
     * @return list<array{currency:string,month:string,categoryId:int,valueId:?int,direction:string,incomeMinor:string,expenseMinor:string}>
     */
    public function byDimension(int $spaceId, int $definitionId, string $from, string $through): array {
        return $this->budget->run($spaceId, fn(): array => $this->dimensionCells($spaceId, $definitionId, $from, $through));
    }

    /**
     * byDimension() for a caller that already runs inside the read budget.
     *
     * @return list<array{currency:string,month:string,categoryId:int,valueId:?int,direction:string,incomeMinor:string,expenseMinor:string}>
     */
    public function dimensionCells(int $spaceId, int $definitionId, string $from, string $through): array {
        $scope = $this->scope($spaceId, 'income_expense', $from, $through, 'accrual', 'ledger', 0, '', 0, false);
        $this->requireRow('lf_dim_defs', $spaceId, $definitionId, 'dimension_definition_not_found');
        // One statement reads one state of the ledger, whatever is posted meanwhile.
        $q = $this->db->getQueryBuilder();
        $month = $q->createFunction('SUBSTR(j.effective_on, 1, 7)');
        $category = $q->createFunction('COALESCE(' . self::JOURNAL_CATEGORY . ', 0)');
        $value = $q->createFunction('COALESCE(pa.value_id, 0)');
        $q->select('p.currency', 'a.class')->selectAlias($month, 'month')->selectAlias($category, 'category_id')
            ->selectAlias($value, 'value_id')
            ->selectAlias($q->createFunction('SUM(COALESCE(pa.amount_minor, p.amount_minor))'), 'total');
        $this->ledgerBase($q, $scope);
        $q->leftJoin('p', 'lf_posting_allocations', 'pa', 'pa.posting_id = p.id AND pa.space_id = p.space_id AND pa.definition_id = '
                . $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT))
            ->groupBy('p.currency', 'a.class')->addGroupBy($month)->addGroupBy($category)->addGroupBy($value)
            ->setMaxResults(self::MAX_GROUPS + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        if (count($rows) > self::MAX_GROUPS) {
            throw new DomainException('summary_scope_too_large');
        }
        $this->authorize($scope);
        return array_map(static function (array $row): array {
            $total = self::integer($row['total']);
            $income = $row['class'] === 'revenue';
            return ['currency' => (string)$row['currency'], 'month' => (string)$row['month'],
                'direction' => $income ? 'income' : 'expense',
                'categoryId' => (int)$row['category_id'], 'valueId' => (int)$row['value_id'] === 0 ? null : (int)$row['value_id'],
                'incomeMinor' => (string)($income ? self::negate($total) : 0), 'expenseMinor' => (string)($income ? 0 : $total)];
        }, $rows);
    }

    /** @return array<string,mixed> */
    private function scope(int $spaceId, string $report, string $from, string $through, string $basis,
        string $source, int $categoryId, string $currency, int $partyId, bool $export): array {
        if (!in_array($report, self::REPORTS, true)) {
            throw new DomainException('invalid_report');
        }
        if (!in_array($basis, ['accrual', 'cash'], true)) {
            throw new DomainException('invalid_basis');
        }
        if ($source === '') {
            $source = $report === 'tax' ? 'invoices' : 'ledger';
        }
        if (!in_array($source, ['ledger', 'invoices'], true) || ($report === 'tax' && $source !== 'invoices')) {
            throw new DomainException('invalid_source');
        }
        $scope = ['spaceId' => $spaceId, 'report' => $report, 'from' => $from, 'through' => $through,
            'basis' => $basis, 'source' => $source, 'categoryId' => $categoryId, 'partyId' => $partyId,
            'currency' => $currency, 'export' => $export];
        $this->authorize($scope);
        self::date($from);
        self::date($through);
        if ($through < $from) {
            throw new DomainException('invalid_period');
        }
        if ($currency !== '' && !preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new DomainException('invalid_currency');
        }
        if ($categoryId < 0 || $partyId < 0) {
            throw new DomainException('invalid_filter');
        }
        if (($categoryId > 0 && $source !== 'ledger') || ($partyId > 0 && $source !== 'invoices')) {
            throw new DomainException('unsupported_filter');
        }
        if ($categoryId > 0) {
            $this->requireRow('lf_categories', $spaceId, $categoryId, 'category_not_found');
        }
        if ($partyId > 0) {
            $this->requireRow('lf_contacts', $spaceId, $partyId, 'contact_not_found');
        }
        $scope['balanceSheetCategories'] = $source === 'invoices' && $report !== 'tax'
            ? $this->categories->balanceSheetCategoryIds($spaceId) : [];
        return $scope;
    }

    private function authorize(array $scope): void {
        $this->finance->requireModuleCapability($scope['spaceId'], self::REPORTS_MODULE,
            $scope['export'] ? 'reports.export' : 'reports.read');
        if ($scope['source'] === 'invoices') {
            $this->finance->requireModuleCapability($scope['spaceId'], self::INVOICING_MODULE, 'invoice.read');
        }
    }

    private function requireRow(string $table, int $spaceId, int $id, string $error): void {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException($error);
        }
    }

    /** @return array<string,mixed> */
    private function readSummary(array $scope): array {
        if ($scope['source'] === 'ledger') {
            $state = $this->ledgerState($scope);
            $this->authorize($scope);
            return self::present($scope, $state['agg'], $state['buckets']);
        }
        // A settlement committed between the header read and the allocation read changes the
        // revision, so a mixed state is retried and never reported.
        for ($attempt = 0;; ++$attempt) {
            $before = $this->revision($scope);
            $state = $this->documentState($scope);
            $after = $this->revision($scope);
            if (hash_equals($before, $after)) {
                break;
            }
            if ($attempt >= 2) {
                throw new DomainException('ledger_report_changed');
            }
        }
        $this->authorize($scope);
        $summary = self::present($scope, $state['agg'], $state['buckets']);
        $summary['snapshot'] = self::token($scope, $after, (int)$summary['rowCount'], self::flags($state['agg']));
        return $summary;
    }

    /** @return array<string,mixed> */
    private function stableSummary(array $scope): array {
        if ($scope['source'] === 'invoices') {
            return $this->readSummary($scope);
        }
        $previous = $this->readSummary($scope);
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $next = $this->readSummary($scope);
            if (hash_equals((string)$previous['snapshot'], (string)$next['snapshot'])) {
                return $next;
            }
            $previous = $next;
        }
        throw new DomainException('ledger_report_changed');
    }

    /**
     * Opaque document snapshot: a digest of the scope and of constant-size aggregates of every
     * input a row can depend on, followed by the row count and limitation flags it was issued for.
     *
     * @param array<string,mixed> $scope
     */
    private static function token(array $scope, string $revision, int $rowCount, int $flags): string {
        $payload = sprintf('%08x%01x', $rowCount, $flags);
        $digest = substr(hash('sha256', json_encode(['v' => 3, $scope['spaceId'], $scope['report'], $scope['source'],
            $scope['basis'], $scope['from'], $scope['through'], $scope['currency'], $scope['partyId'],
            $scope['balanceSheetCategories'], $revision, $payload], JSON_THROW_ON_ERROR)), 0, 55);
        return $digest . $payload;
    }

    /** @param array<string,array<string,mixed>> $agg */
    private static function flags(array $agg): int {
        $flags = 0;
        foreach ($agg as $a) {
            $flags |= ($a['partial'] > 0 ? 1 : 0) | ($a['unavailable'] > 0 ? 2 : 0) | ($a['cancelled'] > 0 ? 4 : 0);
        }
        return $flags;
    }

    /** @return array<string,mixed> */
    private function tokenSummary(array $scope, string $token): array {
        $this->verifyToken($scope, $token);
        $rowCount = (int)hexdec(substr($token, 55, 8));
        $flags = (int)hexdec(substr($token, 63, 1));
        $limitations = $scope['basis'] === 'cash' ? ['undated_historical_settlements_not_included'] : [];
        foreach ([1 => 'partial_settlement_components_omitted', 2 => 'evidence_unavailable_values_omitted',
            4 => 'cancelled_documents_excluded'] as $bit => $code) {
            if (($flags & $bit) !== 0) {
                $limitations[] = $code;
            }
        }
        sort($limitations);
        return ['snapshot' => $token, 'rowCount' => $rowCount, 'limited' => $limitations !== [],
            'limitations' => $limitations];
    }

    private function verifyToken(array $scope, string $token): void {
        $rowCount = (int)hexdec(substr($token, 55, 8));
        $flags = (int)hexdec(substr($token, 63, 1));
        if (!hash_equals(self::token($scope, $this->revision($scope), $rowCount, $flags), $token)) {
            throw new DomainException('ledger_report_changed');
        }
    }

    /**
     * Constant number of aggregate statements, independent of the scope size: document count,
     * identities, optimistic versions and statuses; settlement allocations and their journal
     * states; posted reversal journals. Any settlement, reversal or status change alters it.
     */
    private function revision(array $scope): string {
        $q = $this->db->getQueryBuilder();
        $q->select($q->createFunction('COUNT(i.id) AS c'), $q->createFunction('COALESCE(SUM(i.id), 0) AS s'),
            $q->createFunction('COALESCE(SUM(i.version), 0) AS v'),
            $q->createFunction("COALESCE(SUM(CASE WHEN i.status = 'issued' THEN i.id ELSE 0 END), 0) AS s1"),
            $q->createFunction("COALESCE(SUM(CASE WHEN i.status = 'partially_paid' THEN i.id ELSE 0 END), 0) AS s2"),
            $q->createFunction("COALESCE(SUM(CASE WHEN i.status = 'paid' THEN i.id ELSE 0 END), 0) AS s3"),
            $q->createFunction("COALESCE(SUM(CASE WHEN i.status = 'cancelled' THEN i.id ELSE 0 END), 0) AS s4"));
        $this->documentFilter($q, $scope, 0, true);
        $docs = $q->executeQuery()->fetchAssociative();
        $a = $this->db->getQueryBuilder();
        $a->select($a->createFunction('COUNT(al.id) AS c'), $a->createFunction('COALESCE(SUM(al.id), 0) AS s'),
            $a->createFunction("COALESCE(SUM(CASE WHEN aj.status = 'posted' THEN 1 ELSE 0 END), 0) AS p"))
            ->from('lfi_allocations', 'al')
            ->innerJoin('al', 'lf_journals', 'aj', 'aj.id = al.journal_id AND aj.space_id = al.space_id')
            ->where($a->expr()->eq('al.space_id', $a->createNamedParameter($scope['spaceId'], IQueryBuilder::PARAM_INT)));
        $allocations = $a->executeQuery()->fetchAssociative();
        $r = $this->db->getQueryBuilder();
        $r->select($r->createFunction('COUNT(id) AS c'), $r->createFunction('COALESCE(SUM(id), 0) AS s'))
            ->from('lf_journals')
            ->where($r->expr()->eq('space_id', $r->createNamedParameter($scope['spaceId'], IQueryBuilder::PARAM_INT)))
            ->andWhere($r->expr()->eq('status', $r->createNamedParameter('posted')))
            ->andWhere($r->expr()->isNotNull('reversed_journal_id'));
        $reversals = $r->executeQuery()->fetchAssociative();
        return hash('sha256', json_encode([$docs, $allocations, $reversals], JSON_THROW_ON_ERROR));
    }

    /** @return array{agg:array<string,array<string,mixed>>,buckets:array<string,array<string,int>>} */
    private function ledgerState(array $scope): array {
        $result = $this->ledgerGroups($scope, false);
        if ($scope['basis'] === 'cash') {
            $result = array_merge($result, $this->ledgerGroups($scope, true));
        }
        if (count($result) > self::MAX_GROUPS) {
            throw new DomainException('summary_scope_too_large');
        }
        $agg = [];
        $buckets = [];
        foreach ($result as $row) {
            $currency = (string)$row['currency'];
            $agg[$currency] ??= self::emptyAggregate();
            $total = self::integer($row['total']);
            $isIncome = $row['class'] === 'revenue';
            $amount = $isIncome ? self::negate($total) : $total;
            $agg[$currency][$isIncome ? 'income' : 'expense'] = self::add(
                $agg[$currency][$isIncome ? 'income' : 'expense'], $amount);
            $agg[$currency]['rows'] += self::integer($row['row_count']);
            $agg[$currency]['reversalRows'] += self::integer($row['reversal_count']);
            self::bucket($buckets, $currency, (string)$row['month'], (int)$row['category_id'],
                $isIncome ? 'income' : 'expense', $amount, self::integer($row['row_count']));
        }
        return ['agg' => $agg, 'buckets' => $buckets];
    }

    /**
     * @param bool $accrued the payments of accrued documents instead of the postings themselves
     * @return list<array<string,mixed>>
     */
    private function ledgerGroups(array $scope, bool $accrued): array {
        $q = $this->db->getQueryBuilder();
        $month = $q->createFunction('SUBSTR(j.effective_on, 1, 7)');
        $category = $q->createFunction('COALESCE(' . ($accrued ? 'p.category_id' : self::JOURNAL_CATEGORY) . ', 0)');
        $currency = $accrued ? 'a.currency' : 'p.currency';
        $q->select($currency, 'a.class')
            ->selectAlias($month, 'month')
            ->selectAlias($category, 'category_id')
            ->selectAlias($q->createFunction('COUNT(p.id)'), 'row_count')
            ->selectAlias($q->createFunction('SUM(p.' . ($accrued ? 'realized_minor' : 'amount_minor') . ')'), 'total')
            ->selectAlias($q->createFunction('SUM(CASE WHEN j.reversed_journal_id IS NOT NULL THEN 1 ELSE 0 END)'), 'reversal_count');
        $accrued ? $this->accrualBase($q, $scope) : $this->ledgerBase($q, $scope);
        $q->groupBy($currency, 'a.class')->addGroupBy($month)->addGroupBy($category);
        try {
            return $q->executeQuery()->fetchAllAssociative();
        } catch (\OCP\DB\Exception $e) {
            if (str_contains(strtolower($e->getMessage()), 'integer overflow')) {
                throw new DomainException('money_overflow', previous: $e);
            }
            throw $e;
        }
    }

    private function ledgerBase(IQueryBuilder $q, array $scope): void {
        $q->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($scope['spaceId'], IQueryBuilder::PARAM_INT)));
        // The journal that pays a document has no category of its own: it belongs to the category of the
        // document, and so do both journals of a reversed payment. A history row with reversal journal 0 was
        // only unlinked and says nothing about its movement. Each journal pays at most one document, so
        // these joins never repeat a posting.
        $q->leftJoin('j', 'lfi_allocations', 'ja', 'ja.journal_id = j.id AND ja.space_id = j.space_id')
            ->leftJoin('ja', 'lfi_invoices', 'jai', 'jai.id = ja.invoice_id AND jai.space_id = ja.space_id')
            ->leftJoin('j', 'lfi_allocation_reversals', 'jr', 'jr.space_id = j.space_id AND jr.reversal_journal_id > 0'
                . ' AND (jr.reversal_journal_id = j.id OR jr.journal_id = j.id)')
            ->leftJoin('jr', 'lfi_invoices', 'jri', 'jri.id = jr.invoice_id AND jri.space_id = jr.space_id');
        $this->ledgerFilter($q, $scope, $q->createFunction(self::JOURNAL_CATEGORY), 'p.currency');
        if ($scope['basis'] === 'cash') {
            // Realized only: the journal must move a bank/cash account.
            $q->andWhere('EXISTS (SELECT 1 FROM *PREFIX*lf_postings bp INNER JOIN *PREFIX*lf_accounts ba'
                . ' ON ba.id = bp.account_id AND ba.space_id = bp.space_id'
                . ' WHERE bp.journal_id = j.id AND bp.space_id = j.space_id AND ba.is_bank = '
                . $q->createNamedParameter(1, IQueryBuilder::PARAM_INT) . ')');
        }
    }

    /**
     * Cash basis of documents posted on the accrual basis: their payments clear a receivable or payable,
     * so the revenue or expense each one realizes comes from lf_accrual_payments.
     */
    private function accrualBase(IQueryBuilder $q, array $scope): void {
        $q->from('lf_accrual_payments', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.result_account_id AND a.space_id = p.space_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($scope['spaceId'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->neq('p.realized_minor', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
        $this->ledgerFilter($q, $scope, 'p.category_id', 'a.currency');
    }

    private function ledgerFilter(IQueryBuilder $q, array $scope, string|\OCP\DB\QueryBuilder\IQueryFunction $category, string $currency): void {
        $q->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter($scope['from'])))
            ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($scope['through'])))
            ->andWhere($q->expr()->in('a.class', $q->createNamedParameter(
                match ($scope['report']) {
                    'income' => ['revenue'], 'expense' => ['expense'], default => ['revenue', 'expense'],
                }, IQueryBuilder::PARAM_STR_ARRAY)));
        if ($scope['currency'] !== '') {
            $q->andWhere($q->expr()->eq($currency, $q->createNamedParameter($scope['currency'])));
        }
        if ($scope['categoryId'] > 0) {
            $q->andWhere($q->expr()->eq($category,
                $q->createNamedParameter($scope['categoryId'], IQueryBuilder::PARAM_INT)));
        }
    }

    /**
     * Postings first and then, on the cash basis, the payments of accrued documents, whose identifiers
     * start at ACCRUED_ID so one cursor walks both.
     *
     * @return array{0:list<array<string,mixed>>,1:?int}
     */
    private function ledgerRows(array $scope, int $afterId, int $limit): array {
        if ($afterId >= self::ACCRUED_ID) {
            return $this->ledgerPage($scope, $afterId, $limit, true);
        }
        [$rows, $next] = $this->ledgerPage($scope, $afterId, $limit, false);
        if ($next === null && $scope['basis'] === 'cash') {
            if (count($rows) === $limit) {
                [$more] = $this->ledgerPage($scope, self::ACCRUED_ID, 1, true);
                return [$rows, $more === [] ? null : self::ACCRUED_ID];
            }
            [$accrued, $next] = $this->ledgerPage($scope, self::ACCRUED_ID, $limit - count($rows), true);
            $rows = array_merge($rows, $accrued);
        }
        return [$rows, $next];
    }

    /** @return array{0:list<array<string,mixed>>,1:?int} */
    private function ledgerPage(array $scope, int $afterId, int $limit, bool $accrued): array {
        $offset = $accrued ? self::ACCRUED_ID : 0;
        $q = $this->db->getQueryBuilder();
        $q->select('p.id', 'p.journal_id', $accrued ? 'a.currency' : 'p.currency', 'j.effective_on', 'j.memo', 'j.reversed_journal_id',
            'a.code', 'a.class')->selectAlias('a.id', 'account_id')
            ->selectAlias($accrued ? 'p.realized_minor' : 'p.amount_minor', 'amount_minor')
            ->selectAlias($accrued ? 'p.category_id' : $q->createFunction(self::JOURNAL_CATEGORY), 'category_id');
        $accrued ? $this->accrualBase($q, $scope) : $this->ledgerBase($q, $scope);
        $q->andWhere($q->expr()->gt('p.id', $q->createNamedParameter($afterId - $offset, IQueryBuilder::PARAM_INT)))
            ->orderBy('p.id', 'ASC')->setMaxResults($limit + 1);
        $raw = $q->executeQuery()->fetchAllAssociative();
        $more = count($raw) > $limit;
        $rows = [];
        foreach (array_slice($raw, 0, $limit) as $row) {
            $amount = self::integer($row['amount_minor']);
            $income = $row['class'] === 'revenue';
            $rows[] = self::row([
                'id' => $offset + (int)$row['id'], 'kind' => 'posting', 'date' => (string)$row['effective_on'],
                'currency' => (string)$row['currency'], 'direction' => $income ? 'income' : 'expense',
                'evidence' => 'complete',
                'amountMinor' => (string)($income ? self::negate($amount) : $amount),
                'journalId' => (int)$row['journal_id'], 'accountId' => (int)$row['account_id'],
                'accountCode' => (string)$row['code'],
                'categoryId' => $row['category_id'] === null ? null : (int)$row['category_id'],
                'memo' => (string)$row['memo'],
                'reversedJournalId' => $row['reversed_journal_id'] === null ? null : (int)$row['reversed_journal_id'],
            ]);
        }
        return [$rows, $more && $rows !== [] ? (int)end($rows)['id'] : null];
    }

    /** @return array{agg:array<string,array<string,mixed>>,buckets:array<string,array<string,int>>} */
    private function documentState(array $scope): array {
        $agg = [];
        $buckets = [];
        $afterId = 0;
        $scanned = 0;
        do {
            $rows = $this->documentQuery($scope, $afterId, self::CHUNK, true)->executeQuery()->fetchAllAssociative();
            $scanned += count($rows);
            if ($scanned > self::MAX_SCAN) {
                throw new DomainException('summary_scope_too_large');
            }
            foreach ($this->classify($rows, $scope) as $item) {
                $this->accumulate($agg, $buckets, $item);
            }
            if (count($buckets) > self::MAX_GROUPS * 4) {
                throw new DomainException('summary_scope_too_large');
            }
            if ($rows !== []) {
                $afterId = (int)end($rows)['id'];
            }
        } while (count($rows) === self::CHUNK);
        return ['agg' => $agg, 'buckets' => $buckets];
    }

    private function documentQuery(array $scope, int $afterId, int $limit, bool $withCancelled): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->select('i.id', 'i.number', 'i.kind', 'i.status', 'i.contact_id', 'i.currency', 'i.issue_on',
            'i.subtotal_minor', 'i.tax_minor', 'i.withheld_minor', 'i.total_minor', 'i.paid_minor');
        $this->documentFilter($q, $scope, $afterId, $withCancelled);
        return $q->orderBy('i.id', 'ASC')->setMaxResults($limit);
    }

    private function documentFilter(IQueryBuilder $q, array $scope, int $afterId, bool $withCancelled): void {
        $statuses = ['issued', 'partially_paid', 'paid'];
        if ($withCancelled && $scope['basis'] === 'accrual') {
            $statuses[] = 'cancelled';
        }
        $q->from('lfi_invoices', 'i')
            ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($scope['spaceId'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('i.id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('i.status', $q->createNamedParameter($statuses, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->in('i.kind', $q->createNamedParameter(
                match ($scope['report']) {
                    'income' => ['invoice'], 'expense' => ['bill'], default => ['invoice', 'bill'],
                }, IQueryBuilder::PARAM_STR_ARRAY)));
        // Like the ledger source: member capital, advances and other balance sheet
        // categories are neither revenue nor expense. Their taxes still count.
        if ($scope['balanceSheetCategories'] !== []) {
            $q->andWhere($q->expr()->orX($q->expr()->isNull('i.category_id'), $q->expr()->notIn('i.category_id',
                $q->createNamedParameter($scope['balanceSheetCategories'], IQueryBuilder::PARAM_INT_ARRAY))));
        }
        if ($scope['currency'] !== '') {
            $q->andWhere($q->expr()->eq('i.currency', $q->createNamedParameter($scope['currency'])));
        }
        if ($scope['partyId'] > 0) {
            $q->andWhere($q->expr()->eq('i.contact_id',
                $q->createNamedParameter($scope['partyId'], IQueryBuilder::PARAM_INT)));
        }
        if ($scope['basis'] === 'accrual') {
            $q->andWhere($q->expr()->gte('i.issue_on', $q->createNamedParameter($scope['from'])))
                ->andWhere($q->expr()->lte('i.issue_on', $q->createNamedParameter($scope['through'])));
        } else {
            $q->andWhere('EXISTS (SELECT 1 FROM *PREFIX*lfi_allocations al INNER JOIN *PREFIX*lf_journals aj'
                . ' ON aj.id = al.journal_id AND aj.space_id = al.space_id'
                . ' WHERE al.invoice_id = i.id AND al.space_id = i.space_id AND aj.status = '
                . $q->createNamedParameter('posted') . ' AND aj.effective_on >= '
                . $q->createNamedParameter($scope['from']) . ' AND aj.effective_on <= '
                . $q->createNamedParameter($scope['through']) . ')');
        }
    }

    /** @return array{0:list<array<string,mixed>>,1:?int} */
    private function documentRows(array $scope, int $afterId, int $limit): array {
        $raw = $this->documentQuery($scope, $afterId, $limit + 1, false)->executeQuery()->fetchAllAssociative();
        $more = count($raw) > $limit;
        $page = array_slice($raw, 0, $limit);
        $rows = [];
        foreach ($this->classify($page, $scope) as $item) {
            $ok = $item['evidence'] === 'complete';
            $rows[] = self::row([
                'id' => $item['id'], 'kind' => $item['documentKind'],
                'date' => $item['recognizedOn'] ?? $item['settledOn'] ?? $item['issueOn'],
                'issueOn' => $item['issueOn'], 'currency' => $item['currency'],
                'direction' => $item['direction'], 'evidence' => $item['evidence'],
                'unavailableReason' => $item['reason'],
                'amountMinor' => $ok ? (string)$item['base'] : null,
                'discountMinor' => $ok ? (string)$item['discount'] : null,
                'taxMinor' => $ok ? (string)$item['tax'] : null,
                'withheldMinor' => $ok ? (string)$item['withheld'] : null,
                'totalMinor' => $ok ? (string)$item['total'] : null,
                'settledMinor' => $item['settled'] === null ? null : (string)$item['settled'],
                'documentNumber' => $item['number'], 'documentStatus' => $item['status'],
                'contactId' => $item['contactId'],
                'taxComponents' => $ok && $scope['report'] === 'tax' ? $item['components'] : [],
            ]);
        }
        return [$rows, $more && $page !== [] ? (int)end($page)['id'] : null];
    }

    /**
     * @param list<array<string,mixed>> $docs
     * @return list<array<string,mixed>>
     */
    private function classify(array $docs, array $scope): array {
        if ($docs === []) {
            return [];
        }
        $ids = array_map(static fn(array $d): int => (int)$d['id'], $docs);
        $lines = $this->lines($scope['spaceId'], $ids);
        $cash = $scope['basis'] === 'cash';
        $allocations = $cash ? $this->allocations($scope['spaceId'], $ids) : [];
        $historical = $cash ? $this->historical($scope['spaceId'], $ids) : [];
        $items = [];
        foreach ($docs as $doc) {
            $id = (int)$doc['id'];
            $item = [
                'id' => $id, 'number' => (string)$doc['number'], 'documentKind' => (string)$doc['kind'],
                'direction' => $doc['kind'] === 'invoice' ? 'income' : 'expense',
                'status' => (string)$doc['status'], 'contactId' => $doc['contact_id'] === null ? null : (int)$doc['contact_id'],
                'currency' => (string)$doc['currency'], 'issueOn' => (string)$doc['issue_on'],
                'recognizedOn' => null, 'settledOn' => null, 'evidence' => 'complete', 'reason' => null,
                'discount' => 0, 'base' => 0, 'tax' => 0, 'withheld' => 0, 'total' => 0,
                'settled' => null, 'components' => [], 'sales' => $doc['kind'] === 'invoice',
            ];
            if ($doc['status'] === 'cancelled') {
                $item['evidence'] = 'cancelled_excluded';
                $items[] = $item;
                continue;
            }
            $evidence = self::reconcile($doc, $lines[$id] ?? []);
            if ($evidence === null) {
                $items[] = self::unavailable($item, 'line_evidence_mismatch');
                continue;
            }
            $item = array_replace($item, [
                'discount' => $evidence['discount'], 'base' => (int)$doc['subtotal_minor'],
                'tax' => (int)$doc['tax_minor'], 'withheld' => (int)$doc['withheld_minor'],
                'total' => (int)$doc['total_minor'], 'components' => $evidence['components'],
            ]);
            if (!$cash) {
                $item['recognizedOn'] = $item['issueOn'];
                $items[] = $item;
                continue;
            }
            $items[] = $this->settle($item, $doc, $allocations[$id] ?? [], isset($historical[$id]), $scope);
        }
        return $items;
    }

    /**
     * @param array<string,mixed> $item
     * @param list<array{amount:int,date:string,reversed:bool}> $allocations
     * @return array<string,mixed>
     */
    private function settle(array $item, array $doc, array $allocations, bool $historical, array $scope): array {
        if ($historical) {
            return self::unavailable($item, 'historical_settlement_evidence');
        }
        $sum = 0;
        $inPeriod = 0;
        $completed = '';
        $settledOn = null;
        foreach ($allocations as $allocation) {
            if ($allocation['reversed']) {
                return self::unavailable($item, 'settlement_reversed');
            }
            $sum = self::add($sum, $allocation['amount']);
            if ($allocation['date'] >= $scope['from'] && $allocation['date'] <= $scope['through']) {
                $inPeriod = self::add($inPeriod, $allocation['amount']);
                $settledOn = $settledOn === null ? $allocation['date'] : max($settledOn, $allocation['date']);
            }
            $completed = max($completed, $allocation['date']);
        }
        if ($allocations === [] || $sum !== (int)$doc['paid_minor']) {
            return self::unavailable($item, 'settlement_evidence_incomplete');
        }
        $item['settled'] = $inPeriod;
        $item['settledOn'] = $settledOn;
        if ($sum === (int)$doc['total_minor'] && $completed >= $scope['from'] && $completed <= $scope['through']) {
            $item['recognizedOn'] = $completed;
            return $item;
        }
        // Partial (or completed after the period): only exact cash is known.
        $item['evidence'] = 'partial_settlement';
        $item['reason'] = 'partial_settlement_components_omitted';
        return $item;
    }

    /** @return array<string,mixed> */
    private static function unavailable(array $item, string $reason): array {
        $item['evidence'] = 'evidence_unavailable';
        $item['reason'] = $reason;
        $item['settled'] = null;
        return $item;
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @return array{discount:int,components:list<array<string,mixed>>}|null
     */
    private static function reconcile(array $doc, array $lines): ?array {
        if ($lines === []) {
            return null;
        }
        $sums = ['base_minor' => 0, 'tax_minor' => 0, 'withheld_minor' => 0, 'total_minor' => 0];
        $discount = 0;
        $components = [];
        foreach ($lines as $line) {
            $line = TaxCalculator::reconcileLine($line);
            if ($line === null) {
                return null;
            }
            $discount += $line['discountMinor'];
            foreach ($line['components'] as $component) {
                $components[] = $component;
            }
        }
        foreach ($lines as $line) {
            foreach ($sums as $key => $_) {
                $sums[$key] += (int)$line[$key];
            }
        }
        return $sums['base_minor'] === (int)$doc['subtotal_minor'] && $sums['tax_minor'] === (int)$doc['tax_minor']
            && $sums['withheld_minor'] === (int)$doc['withheld_minor'] && $sums['total_minor'] === (int)$doc['total_minor']
            ? ['discount' => $discount, 'components' => $components] : null;
    }

    /**
     * @param list<int> $ids
     * @return array<int,list<array<string,mixed>>>
     */
    private function lines(int $spaceId, array $ids): array {
        $q = $this->db->getQueryBuilder();
        $q->select('invoice_id', 'quantity', 'unit_price_minor', 'tax_snapshot', 'base_minor', 'tax_minor',
            'withheld_minor', 'total_minor')->from('lfi_invoice_lines')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('invoice_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('invoice_id', 'ASC')->addOrderBy('line_no', 'ASC');
        $result = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $result[(int)$row['invoice_id']][] = $row;
        }
        return $result;
    }

    /**
     * @param list<int> $ids
     * @return array<int,list<array{amount:int,date:string,reversed:bool}>>
     */
    private function allocations(int $spaceId, array $ids): array {
        $q = $this->db->getQueryBuilder();
        $q->select('a.invoice_id', 'a.amount_minor', 'a.journal_id', 'j.effective_on', 'j.status')
            ->from('lfi_allocations', 'a')
            ->innerJoin('a', 'lf_journals', 'j', 'j.id = a.journal_id AND j.space_id = a.space_id')
            ->where($q->expr()->eq('a.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('a.invoice_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('a.id', 'ASC');
        $raw = $q->executeQuery()->fetchAllAssociative();
        $reversed = [];
        foreach (array_chunk(array_values(array_unique(array_map(
            static fn(array $r): int => (int)$r['journal_id'], $raw))), self::CHUNK) as $journalIds) {
            $r = $this->db->getQueryBuilder();
            $r->select('reversed_journal_id')->from('lf_journals')
                ->where($r->expr()->eq('space_id', $r->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($r->expr()->eq('status', $r->createNamedParameter('posted')))
                ->andWhere($r->expr()->in('reversed_journal_id',
                    $r->createNamedParameter($journalIds, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($r->executeQuery()->fetchAll(\PDO::FETCH_COLUMN) as $journalId) {
                $reversed[(int)$journalId] = true;
            }
        }
        $result = [];
        foreach ($raw as $row) {
            $result[(int)$row['invoice_id']][] = [
                'amount' => self::integer($row['amount_minor']), 'date' => (string)$row['effective_on'],
                'reversed' => $row['status'] !== 'posted' || isset($reversed[(int)$row['journal_id']]),
            ];
        }
        return $result;
    }

    /**
     * Imported bills with historical paid evidence have undated settlements.
     *
     * @param list<int> $ids
     * @return array<int,true>
     */
    private function historical(int $spaceId, array $ids): array {
        $q = $this->db->getQueryBuilder();
        $q->select('invoice_id')->from('lfi_bill_origins')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('source_paid_minor', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('invoice_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        $result = [];
        foreach ($q->executeQuery()->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $result[(int)$id] = true;
        }
        return $result;
    }

    /**
     * @param array<string,array<string,mixed>> $agg
     * @param array<string,array<string,int>> $buckets
     * @param array<string,mixed> $item
     */
    private function accumulate(array &$agg, array &$buckets, array $item): void {
        $currency = $item['currency'];
        $agg[$currency] ??= self::emptyAggregate();
        $a = &$agg[$currency];
        if ($item['evidence'] === 'cancelled_excluded') {
            ++$a['cancelled'];
            return;
        }
        ++$a['rows'];
        ++$a['dirRows'][$item['direction']];
        if ($item['evidence'] === 'evidence_unavailable') {
            ++$a['unavailable'];
            ++$a['dirUnverified'][$item['direction']];
            return;
        }
        $a['settled'] = self::add($a['settled'], (int)($item['settled'] ?? 0));
        if ($item['evidence'] === 'partial_settlement') {
            ++$a['partial'];
            ++$a['dirUnverified'][$item['direction']];
            return;
        }
        $a[$item['direction']] = self::add($a[$item['direction']], $item['base']);
        foreach (['discount', 'tax', 'withheld', 'total'] as $key) {
            $a[$key] = self::add($a[$key], $item[$key]);
        }
        self::bucket($buckets, $currency, substr((string)$item['recognizedOn'], 0, 7), 0,
            $item['direction'], $item['base'], 1);
        $direction = $item['sales'] ? 'sales' : 'purchases';
        $counted = [];
        foreach ($item['components'] as $component) {
            $key = implode('|', [$direction, $component['kind'], $component['code'] ?? '',
                $component['rateBps'], $component['inclusive'] ? 1 : 0]);
            $a['taxLines'][$key] ??= ['direction' => $direction, 'kind' => $component['kind'],
                'code' => $component['code'], 'rateBps' => $component['rateBps'],
                'inclusive' => $component['inclusive'], 'count' => 0, 'taxableBaseMinor' => 0, 'amountMinor' => 0];
            if (!isset($counted[$key])) {
                // One contributing document counts once per tax group.
                $counted[$key] = true;
                ++$a['taxLines'][$key]['count'];
            }
            $a['taxLines'][$key]['taxableBaseMinor'] = self::add(
                $a['taxLines'][$key]['taxableBaseMinor'], $component['taxableBaseMinor']);
            $a['taxLines'][$key]['amountMinor'] = self::add(
                $a['taxLines'][$key]['amountMinor'], $component['amountMinor']);
        }
        unset($a);
    }

    /**
     * Pure presentation of aggregated facts: exact decimal strings, explicit
     * limitations and a deterministic snapshot. No equivalence is ever claimed.
     *
     * @param array<string,mixed> $scope
     * @param array<string,array<string,mixed>> $agg
     * @param array<string,array<string,int>> $buckets
     * @return array<string,mixed>
     */
    public static function present(array $scope, array $agg, array $buckets, string $fingerprint = ''): array {
        ksort($agg);
        $report = $scope['report'];
        $ledger = $scope['source'] === 'ledger';
        $currencies = [];
        $rowCount = 0;
        $limitations = $ledger ? ['ledger_source_has_no_discount_tax_or_withholding'] : [];
        if ($scope['basis'] === 'cash') {
            $limitations[] = $ledger ? 'cash_basis_is_journals_with_bank_posting'
                : 'undated_historical_settlements_not_included';
        }
        foreach ($agg as $currency => $a) {
            $rowCount += $a['rows'];
            // Unavailable evidence is not zero: amounts exist only when at least one
            // document contributed verified values (a verified net zero still prints "0").
            $verified = $ledger || ($a['rows'] - $a['unavailable'] - $a['partial']) > 0;
            $settledKnown = ($a['rows'] - $a['unavailable']) > 0;
            $out = ['currency' => $currency, 'currencyPrecision' => CurrencyMetadata::precision($currency),
                'rowCount' => $a['rows']];
            if ($report !== 'tax' && $verified) {
                // Evidence is judged per direction: a direction whose only records are
                // unavailable or partial is omitted, while a direction with no records is a true zero.
                $directionOk = static fn(string $d): bool => $ledger || $a['dirRows'][$d] === 0
                    || $a['dirRows'][$d] - $a['dirUnverified'][$d] > 0;
                $incomeOk = $directionOk('income');
                $expenseOk = $directionOk('expense');
                if ($report !== 'expense' && $incomeOk) {
                    $out['incomeMinor'] = (string)$a['income'];
                }
                if ($report !== 'income' && $expenseOk) {
                    $out['expenseMinor'] = (string)$a['expense'];
                }
                if (($report === 'income_expense' || $report === 'profit_loss') && $incomeOk && $expenseOk) {
                    $out['resultMinor'] = (string)self::add($a['income'], self::negate($a['expense']));
                }
            }
            if ($ledger) {
                $out['reversalRowCount'] = $a['reversalRows'];
            } else {
                if ($verified) {
                    foreach (['discount', 'tax', 'withheld', 'total'] as $key) {
                        $out[$key . 'Minor'] = (string)$a[$key];
                    }
                }
                $out['partialCount'] = $a['partial'];
                $out['unavailableCount'] = $a['unavailable'];
                $out['excludedCancelledCount'] = $a['cancelled'];
                if ($scope['basis'] === 'cash' && $settledKnown) {
                    $out['settledMinor'] = (string)$a['settled'];
                }
                foreach (['partial' => 'partial_settlement_components_omitted',
                    'unavailable' => 'evidence_unavailable_values_omitted',
                    'cancelled' => 'cancelled_documents_excluded'] as $key => $code) {
                    if ($a[$key] > 0) {
                        $limitations[] = $code;
                    }
                }
            }
            if ($report === 'tax' && $verified) {
                $lines = $a['taxLines'];
                ksort($lines);
                $sums = ['salesTax' => 0, 'purchaseTax' => 0, 'salesWht' => 0, 'purchaseWht' => 0];
                $out['taxLines'] = [];
                foreach ($lines as $line) {
                    $withholding = $line['kind'] === 'withholding';
                    $slot = ($line['direction'] === 'sales' ? 'sales' : 'purchase') . ($withholding ? 'Wht' : 'Tax');
                    $sums[$slot] = self::add($sums[$slot], $line['amountMinor']);
                    $out['taxLines'][] = ['direction' => $line['direction'], 'kind' => $line['kind'],
                        'code' => $line['code'], 'rateBps' => $line['rateBps'], 'inclusive' => $line['inclusive'],
                        'documentCount' => $line['count'],
                        'taxableBaseMinor' => (string)$line['taxableBaseMinor'],
                        'amountMinor' => (string)$line['amountMinor']];
                }
                // Evidence is judged per direction: totals of a direction whose records are
                // all unavailable or partial are omitted; a direction without records is a true zero.
                $salesOk = $ledger || $a['dirRows']['income'] === 0
                    || $a['dirRows']['income'] - $a['dirUnverified']['income'] > 0;
                $purchasesOk = $ledger || $a['dirRows']['expense'] === 0
                    || $a['dirRows']['expense'] - $a['dirUnverified']['expense'] > 0;
                if ($salesOk) {
                    $out['outputTaxMinor'] = (string)$sums['salesTax'];
                    $out['withholdingOnSalesMinor'] = (string)$sums['salesWht'];
                }
                if ($purchasesOk) {
                    $out['inputTaxMinor'] = (string)$sums['purchaseTax'];
                    $out['withholdingOnPurchasesMinor'] = (string)$sums['purchaseWht'];
                }
                if ($salesOk && $purchasesOk) {
                    $out['netTaxMinor'] = (string)self::add($sums['salesTax'], self::negate($sums['purchaseTax']));
                }
            }
            $currencies[] = $out;
        }
        $breakdown = [];
        if ($report !== 'tax') {
            foreach ($buckets as $key => $cell) {
                [$currency, $month, $category] = explode('|', $key);
                $breakdown[] = ['currency' => $currency, 'month' => $month, 'categoryId' => (int)$category,
                    'incomeMinor' => (string)($cell['income'] ?? 0), 'expenseMinor' => (string)($cell['expense'] ?? 0),
                    'rowCount' => $cell['rows']];
            }
            usort($breakdown, static fn(array $x, array $y): int => [$x['currency'], $x['month'], $x['categoryId']]
                <=> [$y['currency'], $y['month'], $y['categoryId']]);
        }
        $limitations = array_values(array_unique($limitations));
        sort($limitations);
        $result = [
            'report' => $report, 'source' => $scope['source'], 'basis' => $scope['basis'],
            'from' => $scope['from'], 'through' => $scope['through'],
            'categoryId' => $scope['categoryId'], 'partyId' => $scope['partyId'],
            'currencyFilter' => $scope['currency'],
            'equivalence' => 'not_claimed', 'limited' => $limitations !== [], 'limitations' => $limitations,
            'rowCount' => $rowCount, 'currencies' => $currencies, 'breakdown' => $breakdown,
        ];
        // The row fingerprint covers every field a drill-down page or export row can
        // carry (status, number, contact, evidence), so a change between pages is a 409.
        $payload = ['version' => 1, 'spaceId' => $scope['spaceId'], 'summary' => $result];
        if ($fingerprint !== '') {
            $payload['rows'] = $fingerprint;
        }
        $result['snapshot'] = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        return $result;
    }

    /** @return array<string,mixed> */
    private static function emptyAggregate(): array {
        return ['income' => 0, 'expense' => 0, 'rows' => 0, 'reversalRows' => 0, 'discount' => 0, 'tax' => 0,
            'withheld' => 0, 'total' => 0, 'settled' => 0, 'partial' => 0, 'unavailable' => 0, 'cancelled' => 0,
            'dirRows' => ['income' => 0, 'expense' => 0], 'dirUnverified' => ['income' => 0, 'expense' => 0],
            'taxLines' => []];
    }

    /** @param array<string,array<string,int>> $buckets */
    private static function bucket(array &$buckets, string $currency, string $month, int $category,
        string $direction, int $amount, int $rows): void {
        $key = $currency . '|' . $month . '|' . $category;
        $buckets[$key] ??= ['income' => 0, 'expense' => 0, 'rows' => 0];
        $buckets[$key][$direction] = self::add($buckets[$key][$direction], $amount);
        $buckets[$key]['rows'] += $rows;
        if (count($buckets) > self::MAX_GROUPS) {
            throw new DomainException('summary_scope_too_large');
        }
    }

    /**
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private static function row(array $values): array {
        return $values + ['issueOn' => null, 'unavailableReason' => null, 'amountMinor' => null, 'discountMinor' => null,
            'taxMinor' => null, 'withheldMinor' => null, 'totalMinor' => null, 'settledMinor' => null,
            'journalId' => null, 'accountId' => null, 'accountCode' => null, 'categoryId' => null, 'memo' => null,
            'reversedJournalId' => null, 'documentNumber' => null, 'documentStatus' => null,
            'contactId' => null, 'taxComponents' => []];
    }

    private static function date(string $value): void {
        if (!preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)) {
            throw new DomainException('invalid_date');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
    }

    private static function integer(mixed $value): int {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || !preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value)
            || filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw new DomainException('money_overflow');
        }
        return (int)$value;
    }

    private static function negate(int $value): int {
        if ($value === PHP_INT_MIN) {
            throw new DomainException('money_overflow');
        }
        return -$value;
    }

    private static function add(int $left, int $right): int {
        if (($right > 0 && $left > PHP_INT_MAX - $right)
            || ($right < 0 && $left < PHP_INT_MIN - $right)) {
            throw new DomainException('money_overflow');
        }
        return $left + $right;
    }
}
