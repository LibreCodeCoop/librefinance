<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Projects;

use DomainException;
use OCA\LibreFinance\Domain\Reports\FinancialSummaryService;
use OCA\LibreFinance\Domain\Reports\LedgerQueryBudget;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * What each value of a dimension, such as a project, invoiced, received, earned and cost.
 *
 * Revenue and expense are the postings of the ledger. A posting belongs to the values it was allocated to
 * when it was posted; otherwise, when it recognizes, pays or reverses a divided document, to the values of
 * that document in the same proportions; otherwise to none. So the values plus the unassigned rest always
 * add up to the income and expense summary of the same period.
 */
final class ProjectMarginService {
    private const REPORTS = 'librefinance_reports';
    private const INVOICING = 'librefinance_invoicing';
    private const CHUNK = 500;
    private const MAX_DOCUMENTS = 20000;
    private const MAX_DAYS = 3660;

    public function __construct(
        private FinanceApi $finance,
        private FinancialSummaryService $summaries,
        private LedgerQueryBudget $budget,
        private IDBConnection $db,
    ) {}

    /** @return array<string,mixed> */
    public function margins(int $spaceId, int $definitionId, string $from, string $through): array {
        $this->finance->requireModuleCapability($spaceId, self::REPORTS, 'reports.read');
        // Documents only for who may read them; the ledger part stays available.
        $documents = true;
        try {
            $this->finance->requireModuleCapability($spaceId, self::INVOICING, 'invoice.read');
        } catch (DomainException $e) {
            if (!in_array($e->getMessage(), ['module_disabled', 'permission_denied', 'module_not_found'], true)) {
                throw $e;
            }
            $documents = false;
        }
        $currency = $this->finance->currency($spaceId, self::REPORTS);
        return $this->budget->run($spaceId, function () use ($spaceId, $definitionId, $from, $through, $documents, $currency): array {
            $cells = $this->summaries->dimensionCells($spaceId, $definitionId, $from, $through);
            if ((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($through))->days > self::MAX_DAYS) {
                throw new DomainException('invalid_period');
            }
            $rows = [];
            $add = static function (int $value, string $column, int $amount) use (&$rows): void {
                $rows[$value][$column] = ($rows[$value][$column] ?? 0) + $amount;
            };
            $others = [];
            foreach ($cells as $cell) {
                if ($cell['currency'] !== $currency) {
                    $others[$cell['currency']] = true;
                    continue;
                }
                $add($cell['valueId'] ?? 0, $cell['direction'], (int)$cell[$cell['direction'] . 'Minor']);
            }
            $splits = $this->splits($spaceId, $definitionId);
            foreach ($this->documentPostings($spaceId, $definitionId, array_keys($splits), $from, $through, $currency) as $posting) {
                foreach (DocumentSplit::divide($posting['amount'], $splits[$posting['invoiceId']]) as $value => $amount) {
                    $add($value, $posting['direction'], $amount);
                }
                $add(0, $posting['direction'], -$posting['amount']);
            }
            if ($documents) {
                $this->invoiced($spaceId, $splits, $from, $through, $currency, $add);
                $this->received($spaceId, $splits, $from, $through, $currency, $add);
            }
            return ['definitionId' => $definitionId, 'from' => $from, 'through' => $through, 'currency' => $currency,
                'documentsAvailable' => $documents, 'otherCurrencies' => array_keys($others)]
                + $this->present($spaceId, $definitionId, $rows, $documents);
        });
    }

    /**
     * @param array<int,array<string,int>> $rows by value, 0 for what belongs to none
     * @return array<string,mixed>
     */
    private function present(int $spaceId, int $definitionId, array $rows, bool $documents): array {
        $labels = $this->labels($spaceId, $definitionId);
        $view = static function (array $row) use ($documents): array {
            $revenue = $row['income'] ?? 0;
            // Work without a single cost entry has unknown costs, not costs of zero: no margin is claimed.
            $cost = $row['expense'] ?? null;
            return ['invoicedMinor' => $documents ? $row['invoiced'] ?? 0 : null, 'receivedMinor' => $documents ? $row['received'] ?? 0 : null,
                'revenueMinor' => $revenue, 'expenseMinor' => $cost, 'marginMinor' => $cost === null ? null : $revenue - $cost];
        };
        $values = [];
        $total = [];
        foreach ($rows as $value => $row) {
            foreach ($row as $column => $amount) {
                $total[$column] = ($total[$column] ?? 0) + $amount;
            }
            if ($value !== 0) {
                $values[] = ['valueId' => $value, 'label' => $labels[$value] ?? ''] + $view($row);
            }
        }
        usort($values, static fn(array $a, array $b): int => [$a['label'], $a['valueId']] <=> [$b['label'], $b['valueId']]);
        return ['values' => $values, 'unassigned' => $view($rows[0] ?? []), 'total' => $view($total)];
    }

    /** @return array<int,array<int,int>> amount by value of each divided document */
    private function splits(int $spaceId, int $definitionId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('invoice_id', 'value_id', 'amount_minor')->from('lfi_dim_splits')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('definition_id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(self::MAX_DOCUMENTS + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        if (count($rows) > self::MAX_DOCUMENTS) {
            throw new DomainException('summary_scope_too_large');
        }
        $splits = [];
        foreach ($rows as $row) {
            $splits[(int)$row['invoice_id']][(int)$row['value_id']] = (int)$row['amount_minor'];
        }
        return $splits;
    }

    /**
     * Revenue and expense that these documents recognized, paid or reversed and that was not allocated when
     * it was posted. The journal names its document in its claim; a reversal follows the journal it reverses.
     *
     * @param list<int> $invoiceIds
     * @return list<array{invoiceId:int,direction:string,amount:int}>
     */
    private function documentPostings(int $spaceId, int $definitionId, array $invoiceIds, string $from, string $through, string $currency): array {
        $found = [];
        foreach (array_chunk($invoiceIds, self::CHUNK) as $ids) {
            $references = [];
            foreach ($ids as $id) {
                foreach (['invoice', 'accrual', 'credit'] as $kind) {
                    $references[$kind . ':' . $id] = $id;
                }
            }
            foreach (['id', 'reversed_journal_id'] as $column) {
                $q = $this->db->getQueryBuilder();
                $q->select('c.reference', 'a.class')->selectAlias($q->createFunction('SUM(p.amount_minor)'), 'total')
                    ->from('lf_journal_claims', 'c')
                    ->innerJoin('c', 'lf_journals', 'j', 'j.' . $column . ' = c.journal_id AND j.space_id = c.space_id')
                    ->innerJoin('j', 'lf_postings', 'p', 'p.journal_id = j.id AND p.space_id = j.space_id')
                    ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
                    ->leftJoin('p', 'lf_posting_allocations', 'pa', 'pa.posting_id = p.id AND pa.space_id = p.space_id AND pa.definition_id = '
                        . $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT))
                    ->where($q->expr()->eq('c.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('c.module_id', $q->createNamedParameter(self::INVOICING)))
                    ->andWhere($q->expr()->eq('c.account_id', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->in('c.reference', $q->createNamedParameter(array_keys($references), IQueryBuilder::PARAM_STR_ARRAY)))
                    ->andWhere($q->expr()->isNull('pa.id'))
                    ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
                    ->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter($from)))
                    ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($through)))
                    ->andWhere($q->expr()->eq('p.currency', $q->createNamedParameter($currency)))
                    ->andWhere($q->expr()->in('a.class', $q->createNamedParameter(['revenue', 'expense'], IQueryBuilder::PARAM_STR_ARRAY)))
                    ->groupBy('c.reference', 'a.class');
                foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                    $income = $row['class'] === 'revenue';
                    $found[] = ['invoiceId' => $references[(string)$row['reference']], 'direction' => $income ? 'income' : 'expense',
                        'amount' => $income ? -(int)$row['total'] : (int)$row['total']];
                }
            }
        }
        return $found;
    }

    /**
     * Totals of the sales issued in the period, tax included.
     *
     * @param array<int,array<int,int>> $splits
     * @param \Closure(int,string,int):void $add
     */
    private function invoiced(int $spaceId, array $splits, string $from, string $through, string $currency, \Closure $add): void {
        $scope = function (IQueryBuilder $q) use ($spaceId, $from, $through, $currency): void {
            $q->from('lfi_invoices', 'i')
                ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('i.kind', $q->createNamedParameter('invoice')))
                ->andWhere($q->expr()->eq('i.currency', $q->createNamedParameter($currency)))
                ->andWhere($q->expr()->in('i.status', $q->createNamedParameter(['issued', 'partially_paid', 'paid'], IQueryBuilder::PARAM_STR_ARRAY)))
                ->andWhere($q->expr()->gte('i.issue_on', $q->createNamedParameter($from)))
                ->andWhere($q->expr()->lte('i.issue_on', $q->createNamedParameter($through)));
        };
        $q = $this->db->getQueryBuilder();
        $q->select($q->createFunction('COALESCE(SUM(i.total_minor), 0)'));
        $scope($q);
        $add(0, 'invoiced', (int)$q->executeQuery()->fetchOne());
        foreach (array_chunk(array_keys($splits), self::CHUNK) as $ids) {
            $q = $this->db->getQueryBuilder();
            $q->select('i.id', 'i.total_minor');
            $scope($q);
            $q->andWhere($q->expr()->in('i.id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                foreach ($splits[(int)$row['id']] as $value => $amount) {
                    $add($value, 'invoiced', $amount);
                }
                $add(0, 'invoiced', -(int)$row['total_minor']);
            }
        }
    }

    /**
     * Money received for sales in the period, by the date of each payment and of each reversal.
     *
     * @param array<int,array<int,int>> $splits
     * @param \Closure(int,string,int):void $add
     */
    private function received(int $spaceId, array $splits, string $from, string $through, string $currency, \Closure $add): void {
        // What was paid until a day includes payments reversed later, and takes each reversal on its own day.
        $sources = [['lfi_allocations', 'journal_id', 1], ['lfi_allocation_reversals', 'journal_id', 1],
            ['lfi_allocation_reversals', 'reversal_journal_id', -1]];
        $read = function (?array $ids, bool $before) use ($spaceId, $sources, $from, $through, $currency): array {
            $paid = [];
            foreach ($sources as [$table, $column, $sign]) {
                $q = $this->db->getQueryBuilder();
                $q->selectAlias($q->createFunction('SUM(l.amount_minor)'), 'total')->from($table, 'l')
                    ->innerJoin('l', 'lfi_invoices', 'i', 'i.id = l.invoice_id AND i.space_id = l.space_id')
                    ->innerJoin('l', 'lf_journals', 'j', 'j.id = l.' . $column . ' AND j.space_id = l.space_id')
                    ->where($q->expr()->eq('l.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('i.kind', $q->createNamedParameter('invoice')))
                    ->andWhere($q->expr()->eq('i.currency', $q->createNamedParameter($currency)))
                    ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($through)));
                if ($table === 'lfi_allocation_reversals') {
                    // Only unlinked: the money never belonged to the document.
                    $q->andWhere($q->expr()->gt('l.reversal_journal_id', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
                }
                if ($before) {
                    $q->andWhere($q->expr()->lt('j.effective_on', $q->createNamedParameter($from)));
                } elseif ($ids === null) {
                    $q->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter($from)));
                }
                if ($ids === null) {
                    $paid[0] = ($paid[0] ?? 0) + $sign * (int)$q->executeQuery()->fetchOne();
                    continue;
                }
                $q->addSelect('l.invoice_id')->groupBy('l.invoice_id')
                    ->andWhere($q->expr()->in('l.invoice_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
                foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                    $id = (int)$row['invoice_id'];
                    $paid[$id] = ($paid[$id] ?? 0) + $sign * (int)$row['total'];
                }
            }
            return $paid;
        };
        $add(0, 'received', $read(null, false)[0]);
        foreach (array_chunk(array_keys($splits), self::CHUNK) as $ids) {
            $before = $read($ids, true);
            // The difference of two running totals: payments of several periods add up to the division itself.
            foreach ($read($ids, false) as $id => $until) {
                $start = $before[$id] ?? 0;
                $was = DocumentSplit::divide($start, $splits[$id]);
                foreach (DocumentSplit::divide($until, $splits[$id]) as $value => $amount) {
                    $add($value, 'received', $amount - $was[$value]);
                }
                $add(0, 'received', $start - $until);
            }
        }
    }

    /** @return array<int,string> */
    private function labels(int $spaceId, int $definitionId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'label')->from('lf_dim_values')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('definition_id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)));
        return array_column($q->executeQuery()->fetchAllAssociative(), 'label', 'id');
    }
}
