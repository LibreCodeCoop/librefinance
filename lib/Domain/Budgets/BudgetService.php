<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Budgets;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\TaxCalculator;
use OCA\LibreFinance\Domain\Reports\FinancialSummaryService;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\CategoryService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * Yearly budgets by month and category, optionally divided by the values of one dimension.
 *
 * A budget is a plan: it posts nothing and blocks nothing. Drafts can change; an approved budget never does.
 * To change it, a new draft becomes its next version, and approving that one replaces the former, which is
 * kept. Actual amounts are read from the financial summary, so both always agree.
 */
final class BudgetService {
    private const MODULE = 'librefinance_reports';
    private const MONTHS = 12;
    private const MAX_LINES = 6000;

    public function __construct(
        private FinanceApi $finance,
        private FinancialSummaryService $summaries,
        private CategoryService $categories,
        private WriteService $write,
        private IDBConnection $db,
        private IUserSession $session,
        private BusinessClock $clock,
    ) {}

    /** @return array{budgets:list<array<string,mixed>>} newest year first, then newest version */
    public function list(int $spaceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.read');
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_budgets')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('first_month', 'DESC')->addOrderBy('dimension_id', 'ASC')->addOrderBy('version', 'DESC')->setMaxResults(500);
        return ['budgets' => array_map(self::present(...), $q->executeQuery()->fetchAllAssociative())];
    }

    /** @return array<string,mixed> */
    public function show(int $spaceId, int $budgetId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.read');
        return $this->withLines($spaceId, $this->row($spaceId, $budgetId));
    }

    /**
     * Start a draft: empty, from the approved budget of the same year (its next version), or from the approved
     * budget or the actual amounts of the year before.
     *
     * @param string $copyFrom '', current, previous_budget or previous_actual
     * @return array<string,mixed>
     */
    public function create(int $spaceId, string $firstMonth, string $label, int $dimensionId, int $warnPercent, string $copyFrom): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.manage');
        $months = self::months($firstMonth);
        [$label, $warnPercent] = [self::label($label), self::percent($warnPercent)];
        if (!in_array($copyFrom, ['', 'current', 'previous_budget', 'previous_actual'], true)) {
            throw new DomainException('invalid_budget_copy');
        }
        if ($dimensionId !== 0) {
            $this->requireDimension($spaceId, $dimensionId);
        }
        $currency = $this->finance->currency($spaceId, self::MODULE);
        $lines = $this->copied($spaceId, $months, $dimensionId, $currency, $copyFrom);
        $series = $firstMonth . ':' . $dimensionId;
        $this->db->beginTransaction();
        try {
            if ($this->byState($spaceId, 'draft:' . $series) !== null) {
                throw new DomainException('budget_draft_exists');
            }
            $q = $this->db->getQueryBuilder();
            $q->select($q->func()->max('version'))->from('lf_budgets')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('first_month', $q->createNamedParameter($firstMonth)))
                ->andWhere($q->expr()->eq('dimension_id', $q->createNamedParameter($dimensionId, IQueryBuilder::PARAM_INT)));
            $this->write->insert('lf_budgets', ['space_id' => $spaceId, 'first_month' => $firstMonth, 'dimension_id' => $dimensionId,
                'version' => (int)$q->executeQuery()->fetchOne() + 1, 'status' => 'draft', 'state_key' => 'draft:' . $series,
                'label' => $label, 'currency' => $currency, 'warn_percent' => $warnPercent, 'revision' => 1,
                'created_by' => $this->uid(), 'created_at' => time()]);
            $budgetId = (int)$this->db->lastInsertId('*PREFIX*lf_budgets');
            $this->store($spaceId, $budgetId, $lines);
            $this->audit($spaceId, $budgetId, 'budget.created');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            // Two people started the same draft: the second sees the first one's.
            throw self::duplicate($e) ? new DomainException('budget_draft_exists', previous: $e) : $e;
        }
        return $this->show($spaceId, $budgetId);
    }

    /**
     * Change a draft. A line with a null amount removes the budget of that month.
     *
     * @param list<array<string,mixed>> $lines
     * @return array<string,mixed>
     */
    public function update(int $spaceId, int $budgetId, int $expectedRevision, string $label, int $warnPercent, array $lines): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.manage');
        [$label, $warnPercent] = [self::label($label), self::percent($warnPercent)];
        if (count($lines) > self::MAX_LINES) {
            throw new DomainException('budget_too_large');
        }
        $this->db->beginTransaction();
        try {
            $budget = $this->change($spaceId, $budgetId, $expectedRevision, ['label' => $label, 'warn_percent' => $warnPercent]);
            $lines = $this->validLines($spaceId, $budget, $lines);
            foreach (array_unique(array_column($lines, 'categoryId')) as $categoryId) {
                // A category that a budget names cannot be deleted meanwhile.
                $this->categories->lockRow($spaceId, $categoryId);
            }
            foreach ($lines as $line) {
                $q = $this->db->getQueryBuilder();
                $q->delete('lf_budget_lines')
                    ->where($q->expr()->eq('budget_id', $q->createNamedParameter($budgetId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('category_id', $q->createNamedParameter($line['categoryId'], IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('value_id', $q->createNamedParameter($line['valueId'] ?? 0, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('month', $q->createNamedParameter($line['month'])))
                    ->executeStatement();
            }
            $this->store($spaceId, $budgetId, array_values(array_filter($lines, static fn(array $l): bool => $l['amountMinor'] !== null)));
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->show($spaceId, $budgetId);
    }

    /** @return array<string,mixed> */
    public function approve(int $spaceId, int $budgetId, int $expectedRevision): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.manage');
        $this->db->beginTransaction();
        try {
            $budget = $this->row($spaceId, $budgetId);
            if ($this->lines($spaceId, $budgetId) === []) {
                throw new DomainException('budget_empty');
            }
            $series = $budget['first_month'] . ':' . $budget['dimension_id'];
            $current = $this->byState($spaceId, 'approved:' . $series);
            if ($current !== null) {
                $this->write->update('lf_budgets', ['status' => 'replaced', 'state_key' => null], ['id' => $current, 'space_id' => $spaceId]);
            }
            $this->change($spaceId, $budgetId, $expectedRevision, ['status' => 'approved', 'state_key' => 'approved:' . $series,
                'approved_by' => $this->uid(), 'approved_at' => time()]);
            $this->audit($spaceId, $budgetId, 'budget.approved');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw self::duplicate($e) ? new DomainException('concurrent_change', previous: $e) : $e;
        }
        return $this->show($spaceId, $budgetId);
    }

    /** @return array{id:int,deleted:bool} */
    public function delete(int $spaceId, int $budgetId, int $expectedRevision): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.manage');
        $this->db->beginTransaction();
        try {
            $this->change($spaceId, $budgetId, $expectedRevision, []);
            foreach (['lf_budget_lines' => 'budget_id', 'lf_budgets' => 'id'] as $table => $column) {
                $q = $this->db->getQueryBuilder();
                $q->delete($table)
                    ->where($q->expr()->eq($column, $q->createNamedParameter($budgetId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
            }
            $this->audit($spaceId, $budgetId, 'budget.deleted');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['id' => $budgetId, 'deleted' => true];
    }

    /**
     * The budget beside what happened. On the cash basis there is no division by dimension: the entries that
     * settle a document do not carry one.
     *
     * Open bills are shown only on the cash basis. There a bill is either still open or already paid, never
     * both; on the accrual basis it may be in the ledger since it was issued and would count twice.
     *
     * @return array<string,mixed>
     */
    public function comparison(int $spaceId, int $budgetId, string $basis): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.read');
        $budget = $this->row($spaceId, $budgetId);
        $months = self::months((string)$budget['first_month']);
        $actuals = $this->actuals($spaceId, $months, (int)$budget['dimension_id'], $basis);
        $currency = (string)$budget['currency'];
        $committed = $basis === 'cash' ? $this->committed($spaceId, $currency) : null;
        $kinds = $this->kinds($spaceId);
        $lines = array_map(static fn(array $l): array => $l + ['direction' => $kinds[$l['categoryId']] ?? 'expense'],
            $this->lines($spaceId, $budgetId));
        return ['budget' => self::present($budget), 'basis' => $basis, 'months' => $months,
            'otherCurrencies' => array_values(array_unique(array_column(array_filter($actuals,
                static fn(array $a): bool => $a['currency'] !== $currency), 'currency')))]
            + BudgetComparison::build($months, $lines, array_values(array_filter($actuals,
                static fn(array $a): bool => $a['currency'] === $currency)), (int)$budget['warn_percent'],
                $committed === null ? null : array_values(array_filter($committed, static fn(array $c): bool => in_array($c['month'], $months, true))));
    }

    /**
     * What confirming a draft bill does to the approved budget, to show before it is confirmed. It blocks
     * nothing: who confirms decides. Null when there is nothing to compare: not a draft bill, no category,
     * no approved budget of that month, or a person who may not read what is open.
     *
     * @return array{effect:null|array<string,mixed>}
     */
    public function effect(int $spaceId, int $invoiceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.read');
        $this->finance->requireModuleCapability($spaceId, 'librefinance_invoicing', 'invoice.read');
        $q = $this->db->getQueryBuilder();
        $q->select('kind', 'status', 'currency', 'category_id', 'due_on', 'total_minor')->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $bill = $q->executeQuery()->fetchAssociative() ?: throw new DomainException('invoice_not_found');
        $categoryId = (int)$bill['category_id'];
        if ($bill['kind'] !== 'bill' || $bill['status'] !== 'draft' || $categoryId === 0) {
            return ['effect' => null];
        }
        // The month in which the open bill will be counted.
        $month = max(substr($this->clock->today($spaceId), 0, 7), substr((string)$bill['due_on'], 0, 7));
        $currency = (string)$bill['currency'];
        $budget = $this->approvedFor($spaceId, $month, $currency);
        $committed = $budget === null ? null : $this->committed($spaceId, $currency);
        if ($budget === null || $committed === null) {
            return ['effect' => null];
        }
        $sum = static fn(array $items): int => array_sum(array_column(array_filter($items, static fn(array $i): bool =>
            $i['direction'] === 'expense' && $i['categoryId'] === $categoryId && $i['month'] === $month), 'amountMinor'));
        $planned = array_filter($this->lines($spaceId, (int)$budget['id']),
            static fn(array $l): bool => $l['categoryId'] === $categoryId && $l['month'] === $month);
        $actuals = array_filter($this->actuals($spaceId, [$month], 0, 'cash'), static fn(array $a): bool => $a['currency'] === $currency);
        return ['effect' => ['budgetId' => (int)$budget['id'], 'label' => (string)$budget['label'], 'month' => $month,
            'categoryId' => $categoryId, 'currency' => $currency]
            + BudgetComparison::effect($planned === [] ? null : array_values($planned)[0]['amountMinor'], $sum($actuals), $sum($committed),
                (int)$bill['total_minor'], (int)$budget['warn_percent'])];
    }

    /**
     * The approved budget by category that includes a month; the one that starts last when two do.
     *
     * @return null|array<string,mixed>
     */
    private function approvedFor(int $spaceId, string $month, string $currency): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_budgets')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('approved')))
            ->andWhere($q->expr()->eq('dimension_id', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('currency', $q->createNamedParameter($currency)))
            ->andWhere($q->expr()->lte('first_month', $q->createNamedParameter($month)))
            ->andWhere($q->expr()->gt('first_month', $q->createNamedParameter(
                (new \DateTimeImmutable($month . '-01'))->modify('-' . self::MONTHS . ' months')->format('Y-m'))))
            ->orderBy('first_month', 'DESC')->setMaxResults(1);
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /**
     * What is still open of the payables and receivables, by category and month of the due date. An overdue
     * one counts in the current month, because its money did not move in the month that passed. Null when the
     * person may not read them.
     *
     * @return null|list<array{direction:string,categoryId:int,valueId:null,month:string,amountMinor:int}>
     */
    private function committed(int $spaceId, string $currency): ?array {
        try {
            $this->finance->requireModuleCapability($spaceId, 'librefinance_obligations', 'obligations.read');
        } catch (DomainException $e) {
            if (in_array($e->getMessage(), ['module_disabled', 'module_not_found', 'permission_denied'], true)) {
                return null;
            }
            throw $e;
        }
        $q = $this->db->getQueryBuilder();
        // An open bill is classified by the document that created it.
        $q->select('o.kind', 'o.due_on', 'i.category_id')
            ->selectAlias($q->createFunction('SUM(o.amount_minor - o.paid_minor)'), 'open_minor')
            ->from('lfob_obligations', 'o')
            ->leftJoin('o', 'lf_invoice_obligation_links', 'l', 'l.obligation_id = o.id AND l.space_id = o.space_id')
            ->leftJoin('l', 'lfi_invoices', 'i', 'i.id = l.invoice_id AND i.space_id = l.space_id')
            ->where($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('o.currency', $q->createNamedParameter($currency)))
            ->andWhere($q->expr()->in('o.status', $q->createNamedParameter(['open', 'partial'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->groupBy('o.kind', 'o.due_on', 'i.category_id');
        $current = substr($this->clock->today($spaceId), 0, 7);
        return array_map(static fn(array $row): array => ['direction' => $row['kind'] === 'receivable' ? 'income' : 'expense',
            'categoryId' => (int)$row['category_id'], 'valueId' => null, 'month' => max($current, substr((string)$row['due_on'], 0, 7)),
            'amountMinor' => (int)$row['open_minor']], $q->executeQuery()->fetchAllAssociative());
    }

    /**
     * @param list<string> $months
     * @return list<array{currency:string,direction:string,categoryId:int,valueId:?int,month:string,amountMinor:int}>
     */
    private function actuals(int $spaceId, array $months, int $dimensionId, string $basis): array {
        $from = $months[0] . '-01';
        $through = (new \DateTimeImmutable($months[count($months) - 1] . '-01'))->format('Y-m-t');
        if ($dimensionId !== 0 && $basis !== 'accrual') {
            throw new DomainException('budget_dimension_basis');
        }
        $cells = $dimensionId === 0
            ? $this->summaries->summary($spaceId, 'income_expense', $from, $through, $basis, 'ledger')['breakdown']
            : $this->summaries->byDimension($spaceId, $dimensionId, $from, $through);
        $actuals = [];
        foreach ($cells as $cell) {
            foreach (['income', 'expense'] as $direction) {
                $amount = (int)$cell[$direction . 'Minor'];
                if ($amount !== 0) {
                    $actuals[] = ['currency' => $cell['currency'], 'direction' => $direction, 'categoryId' => $cell['categoryId'],
                        'valueId' => $cell['valueId'] ?? null, 'month' => $cell['month'], 'amountMinor' => $amount];
                }
            }
        }
        return $actuals;
    }

    /**
     * @param list<string> $months
     * @return list<array{categoryId:int,valueId:?int,month:string,amountMinor:int}>
     */
    private function copied(int $spaceId, array $months, int $dimensionId, string $currency, string $copyFrom): array {
        if ($copyFrom === '') {
            return [];
        }
        $before = self::months((new \DateTimeImmutable($months[0] . '-01'))->modify('-1 year')->format('Y-m'));
        $source = $copyFrom === 'current' ? $months : $before;
        if ($copyFrom === 'previous_actual') {
            // Only what can be planned: with a category that can still be used, of its own direction, above zero.
            $usable = $this->usable($spaceId);
            $kinds = $this->kinds($spaceId);
            $lines = array_values(array_filter($this->actuals($spaceId, $before, $dimensionId, 'accrual'),
                static fn(array $a): bool => $a['currency'] === $currency && $a['amountMinor'] > 0 && isset($usable[$a['categoryId']])
                    && $kinds[$a['categoryId']] === $a['direction'] && ($dimensionId === 0 || $a['valueId'] !== null)));
        } else {
            $id = $this->byState($spaceId, 'approved:' . $source[0] . ':' . $dimensionId);
            $lines = $id === null ? [] : $this->lines($spaceId, $id);
        }
        if ($lines === []) {
            throw new DomainException('budget_copy_empty');
        }
        $target = array_combine($source, $months);
        return array_map(static fn(array $l): array => ['categoryId' => $l['categoryId'], 'valueId' => $l['valueId'],
            'month' => $target[$l['month']], 'amountMinor' => $l['amountMinor']], $lines);
    }

    /**
     * @param array<string,mixed> $budget
     * @param list<mixed> $lines
     * @return list<array{categoryId:int,valueId:?int,month:string,amountMinor:?int}>
     */
    private function validLines(int $spaceId, array $budget, array $lines): array {
        $months = self::months((string)$budget['first_month']);
        $dimensionId = (int)$budget['dimension_id'];
        $usable = $this->usable($spaceId);
        $values = $dimensionId === 0 ? [] : $this->values($spaceId, $dimensionId);
        $valid = [];
        foreach ($lines as $line) {
            if (!is_array($line) || !is_int($line['categoryId'] ?? null) || !in_array($line['month'] ?? null, $months, true)
                || !array_key_exists('amountMinor', $line)
                || ($line['amountMinor'] !== null && (!is_int($line['amountMinor']) || $line['amountMinor'] < 0
                    || $line['amountMinor'] > TaxCalculator::MAX_MINOR))) {
                throw new DomainException('invalid_budget_line');
            }
            $valueId = $line['valueId'] ?? null;
            // Removing never fails: the category or value may have been archived since.
            if ($line['amountMinor'] !== null && !isset($usable[$line['categoryId']])) {
                throw new DomainException('budget_category_incompatible');
            }
            if (($dimensionId === 0) !== ($valueId === null) || ($valueId !== null && !isset($values[$valueId]))) {
                throw new DomainException('budget_value_incompatible');
            }
            $key = $line['categoryId'] . '|' . $valueId . '|' . $line['month'];
            if (isset($valid[$key])) {
                throw new DomainException('invalid_budget_line');
            }
            $valid[$key] = ['categoryId' => $line['categoryId'], 'valueId' => $valueId, 'month' => $line['month'],
                'amountMinor' => $line['amountMinor']];
        }
        return array_values($valid);
    }

    /** @return array<int,true> categories that a revenue or expense entry can use now */
    private function usable(int $spaceId): array {
        $usable = [];
        $outside = array_fill_keys($this->categories->balanceSheetCategoryIds($spaceId), true);
        foreach (array_keys($this->kinds($spaceId)) as $id) {
            try {
                if (!isset($outside[$id])) {
                    $this->categories->resolveForPosting($spaceId, $id);
                    $usable[$id] = true;
                }
            } catch (DomainException) {
                // Archived, a group or without an account: nothing can be posted with it.
            }
        }
        return $usable;
    }

    /** @return array<int,string> income or expense by category */
    private function kinds(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'kind')->from('lf_categories')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $kinds = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $kinds[(int)$row['id']] = (string)$row['kind'];
        }
        return $kinds;
    }

    private function requireDimension(int $spaceId, int $dimensionId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('status')->from('lf_dim_defs')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($dimensionId, IQueryBuilder::PARAM_INT)));
        $status = $q->executeQuery()->fetchOne();
        if ($status === false) {
            throw new DomainException('dimension_definition_not_found');
        }
        if ($status !== 'active') {
            throw new DomainException('dimension_definition_archived');
        }
    }

    /** @return array<int,true> */
    private function values(int $spaceId, int $dimensionId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_dim_values')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('definition_id', $q->createNamedParameter($dimensionId, IQueryBuilder::PARAM_INT)));
        return array_fill_keys(array_map('intval', $q->executeQuery()->fetchAll(\PDO::FETCH_COLUMN)), true);
    }

    /** @return array<string,mixed> */
    private function row(int $spaceId, int $budgetId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_budgets')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($budgetId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: throw new DomainException('budget_not_found');
    }

    private function byState(int $spaceId, string $state): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_budgets')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('state_key', $q->createNamedParameter($state)));
        $id = $q->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /** @return list<array{categoryId:int,valueId:?int,month:string,amountMinor:int}> */
    private function lines(int $spaceId, int $budgetId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('category_id', 'value_id', 'month', 'amount_minor')->from('lf_budget_lines')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('budget_id', $q->createNamedParameter($budgetId, IQueryBuilder::PARAM_INT)))
            ->orderBy('category_id', 'ASC')->addOrderBy('value_id', 'ASC')->addOrderBy('month', 'ASC');
        return array_map(static fn(array $r): array => ['categoryId' => (int)$r['category_id'],
            'valueId' => (int)$r['value_id'] === 0 ? null : (int)$r['value_id'], 'month' => (string)$r['month'],
            'amountMinor' => (int)$r['amount_minor']], $q->executeQuery()->fetchAllAssociative());
    }

    /**
     * Change a draft of the revision the caller read, so nobody's change is lost and an approved one is safe.
     *
     * @param array<string,int|string> $values
     * @return array<string,mixed> the draft as it was
     */
    private function change(int $spaceId, int $budgetId, int $expectedRevision, array $values): array {
        $budget = $this->row($spaceId, $budgetId);
        if ($budget['status'] !== 'draft') {
            throw new DomainException('budget_approved');
        }
        $q = $this->db->getQueryBuilder();
        $q->update('lf_budgets')->set('revision', $q->createNamedParameter($expectedRevision + 1, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($budgetId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('draft')))
            ->andWhere($q->expr()->eq('revision', $q->createNamedParameter($expectedRevision, IQueryBuilder::PARAM_INT)));
        foreach ($values as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
        }
        if ($q->executeStatement() !== 1) {
            throw new DomainException('concurrent_change');
        }
        return $budget;
    }

    /** @param list<array{categoryId:int,valueId:?int,month:string,amountMinor:?int}> $lines */
    private function store(int $spaceId, int $budgetId, array $lines): void {
        foreach ($lines as $line) {
            $this->write->insert('lf_budget_lines', ['space_id' => $spaceId, 'budget_id' => $budgetId,
                'category_id' => $line['categoryId'], 'value_id' => $line['valueId'] ?? 0, 'month' => $line['month'],
                'amount_minor' => (int)$line['amountMinor']]);
        }
    }

    private function audit(int $spaceId, int $budgetId, string $action): void {
        $this->write->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->uid(), 'action' => $action,
            'entity' => 'budget', 'entity_id' => $budgetId, 'occurred_at' => time()]);
    }

    private function uid(): string {
        return $this->session->getUser()?->getUID() ?? throw new DomainException('authentication_required');
    }

    /**
     * @param array<string,mixed> $budget
     * @return array<string,mixed>
     */
    private function withLines(int $spaceId, array $budget): array {
        return self::present($budget) + ['months' => self::months((string)$budget['first_month']),
            'lines' => $this->lines($spaceId, (int)$budget['id'])];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{id:int,firstMonth:string,dimensionId:?int,version:int,status:string,label:string,currency:string,warnPercent:int,revision:int,createdBy:string,createdAt:int,approvedBy:?string,approvedAt:?int}
     */
    private static function present(array $row): array {
        return ['id' => (int)$row['id'], 'firstMonth' => (string)$row['first_month'],
            'dimensionId' => (int)$row['dimension_id'] === 0 ? null : (int)$row['dimension_id'], 'version' => (int)$row['version'],
            'status' => (string)$row['status'], 'label' => (string)$row['label'], 'currency' => (string)$row['currency'],
            'warnPercent' => (int)$row['warn_percent'], 'revision' => (int)$row['revision'],
            'createdBy' => (string)$row['created_by'], 'createdAt' => (int)$row['created_at'],
            'approvedBy' => $row['approved_by'] === null ? null : (string)$row['approved_by'],
            'approvedAt' => $row['approved_at'] === null ? null : (int)$row['approved_at']];
    }

    /** @return list<string> */
    private static function months(string $first): array {
        if (preg_match('/^2[0-9]{3}-(0[1-9]|1[0-2])$/D', $first) !== 1) {
            throw new DomainException('invalid_budget_month');
        }
        $start = new \DateTimeImmutable($first . '-01');
        return array_map(static fn(int $i): string => $start->modify('+' . $i . ' months')->format('Y-m'), range(0, self::MONTHS - 1));
    }

    private static function label(string $label): string {
        $label = trim($label);
        if ($label === '' || preg_match('//u', $label) !== 1 || mb_strlen($label) > 120 || preg_match('/[\x00-\x1F\x7F]/', $label) === 1) {
            throw new DomainException('invalid_label');
        }
        return $label;
    }

    private static function percent(int $percent): int {
        return $percent >= 1 && $percent <= 100 ? $percent : throw new DomainException('invalid_budget_warning');
    }

    private static function duplicate(\Throwable $e): bool {
        return $e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
    }
}
