<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\CustomFieldService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Sales by the value of an invoice field, such as the salesperson (docs/SALES-BY-FIELD.md).
 *
 * Invoiced, cancelled, open and overdue amounts belong to the issue date of the invoice. Received
 * amounts belong to the date of each payment; a reversal takes the amount back on its own date.
 */
final class SalesByFieldService {
    public const TYPES = ['select', 'contact', 'text', 'boolean'];
    private const MODULE = 'librefinance_invoicing';
    private const REPORTS_MODULE = 'librefinance_reports';
    private const MAX_INVOICES = 20_000;
    private const CHUNK = 500;

    public function __construct(
        private FinanceApi $finance,
        private CustomFieldService $fields,
        private LedgerQueryBudget $budget,
        private IDBConnection $db,
        private BusinessClock $clock,
    ) {}

    /** @return array<string,mixed> */
    public function summary(int $spaceId, int $fieldId, string $from, string $through): array {
        $field = $this->scope($spaceId, $fieldId, $from, $through);
        return $this->budget->run($spaceId, function () use ($spaceId, $field, $from, $through): array {
            $groups = SalesByField::groups($this->rows($spaceId, $field['id'], $from, $through));
            $names = $field['type'] === 'contact' ? $this->contacts($spaceId, array_column($groups, 'value')) : [];
            return ['fieldId' => $field['id'], 'fieldLabel' => $field['label'], 'from' => $from, 'through' => $through,
                'groups' => array_map(static fn(array $g): array => ['label' => is_int($g['value']) ? $names[$g['value']] ?? null
                    : (is_string($g['value']) ? $g['value'] : null)] + $g, $groups)];
        });
    }

    /**
     * The invoices behind the totals: all, those of one value, or those without a value.
     *
     * @param string $value JSON of the value, `null` for invoices without one; empty for all
     * @return array<string,mixed>
     */
    public function detail(int $spaceId, int $fieldId, string $from, string $through, string $value = '',
        int $afterId = 0, int $limit = 50, bool $export = false): array {
        $field = $this->scope($spaceId, $fieldId, $from, $through);
        if ($export) {
            $this->finance->requireModuleCapability($spaceId, self::REPORTS_MODULE, 'reports.export');
        }
        if ($afterId < 0 || $limit < 1 || $limit > ($export ? 250 : 50)) {
            throw new DomainException('invalid_cursor');
        }
        $wanted = $value === '' ? null : json_decode($value);
        if ($value !== '' && $wanted === null && $value !== 'null') {
            throw new DomainException('invalid_filter');
        }
        return $this->budget->run($spaceId, function () use ($spaceId, $field, $from, $through, $value, $wanted, $afterId, $limit): array {
            $rows = array_values(array_filter($this->rows($spaceId, $field['id'], $from, $through),
                static fn(array $row): bool => $row['invoiceId'] > $afterId && ($value === '' || $row['value'] === $wanted)));
            $page = array_slice($rows, 0, $limit);
            $names = $this->contacts($spaceId, [...array_column($page, 'contactId'),
                ...($field['type'] === 'contact' ? array_column($page, 'value') : [])]);
            return ['items' => array_map(static fn(array $row): array => $row + [
                'contactName' => $names[$row['contactId']] ?? null,
                'label' => is_int($row['value']) ? $names[$row['value']] ?? null : (is_string($row['value']) ? $row['value'] : null)], $page),
                'nextAfterId' => count($rows) > $limit ? $page[$limit - 1]['invoiceId'] : null];
        });
    }

    /** @return array<string,mixed> the field */
    private function scope(int $spaceId, int $fieldId, string $from, string $through): array {
        $this->finance->requireModuleCapability($spaceId, self::REPORTS_MODULE, 'reports.read');
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        foreach ([$from, $through] as $date) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                throw new DomainException('invalid_date');
            }
        }
        if ($from > $through) {
            throw new DomainException('invalid_period');
        }
        foreach ($this->fields->list($spaceId, 'invoice')['fields'] as $field) {
            if ($field['id'] === $fieldId && in_array($field['type'], self::TYPES, true)) {
                return $field;
            }
        }
        throw new DomainException('custom_field_not_found');
    }

    /** @return list<array<string,mixed>> by invoice id */
    private function rows(int $spaceId, int $fieldId, string $from, string $through): array {
        $received = $this->received($spaceId, $from, $through);
        $invoices = $this->invoices($spaceId, $fieldId, static fn(IQueryBuilder $q): string => (string)$q->expr()->andX(
            $q->expr()->gte('i.issue_on', $q->createNamedParameter($from)),
            $q->expr()->lte('i.issue_on', $q->createNamedParameter($through))));
        // Payments of the period may belong to invoices of an earlier one.
        foreach (array_chunk(array_keys(array_diff_key($received, $invoices)), self::CHUNK) as $ids) {
            $invoices += $this->invoices($spaceId, $fieldId, static fn(IQueryBuilder $q): string => (string)$q->expr()->in('i.id',
                $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        }
        ksort($invoices);
        $today = $this->clock->today($spaceId);
        return array_map(static fn(array $invoice): array => SalesByField::row($invoice, $received[$invoice['id']] ?? 0, $from, $through, $today),
            array_values($invoices));
    }

    /**
     * @param callable(IQueryBuilder):string $condition
     * @return array<int,array<string,mixed>>
     */
    private function invoices(int $spaceId, int $fieldId, callable $condition): array {
        $q = $this->db->getQueryBuilder();
        $q->select('i.id', 'i.number', 'i.contact_id', 'i.currency', 'i.status', 'i.issue_on', 'i.due_on', 'i.total_minor',
            'i.paid_minor', 'v.value_json')
            ->from('lfi_invoices', 'i')
            ->leftJoin('i', 'lf_custom_values', 'v', $q->expr()->andX(
                $q->expr()->eq('v.entity_id', 'i.id'), $q->expr()->eq('v.space_id', 'i.space_id'),
                $q->expr()->eq('v.entity_kind', $q->createNamedParameter('invoice')),
                $q->expr()->eq('v.field_id', $q->createNamedParameter($fieldId, IQueryBuilder::PARAM_INT))))
            ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('i.kind', $q->createNamedParameter('invoice')))
            // Neither drafts nor removed or archived documents are sales.
            ->andWhere($q->expr()->in('i.status', $q->createNamedParameter(['issued', 'partially_paid', 'paid', 'cancelled'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($condition($q))->setMaxResults(self::MAX_INVOICES + 1);
        $invoices = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $value = $row['value_json'] === null ? null : json_decode((string)$row['value_json'], true);
            $invoices[(int)$row['id']] = ['id' => (int)$row['id'], 'number' => (string)$row['number'],
                'contactId' => $row['contact_id'] === null ? null : (int)$row['contact_id'], 'currency' => (string)$row['currency'],
                'status' => (string)$row['status'], 'issueOn' => (string)$row['issue_on'], 'dueOn' => (string)$row['due_on'],
                'totalMinor' => (int)$row['total_minor'], 'paidMinor' => (int)$row['paid_minor'],
                'value' => $value === '' ? null : $value];
        }
        if (count($invoices) > self::MAX_INVOICES) {
            throw new DomainException('report_scope_too_large');
        }
        return $invoices;
    }

    /** @return array<int,int> received in the period by invoice, less what was reversed in it */
    private function received(int $spaceId, string $from, string $through): array {
        $received = [];
        // Live payments, and payments later reversed: both count on the date of their entry.
        foreach ([['lfi_allocations', 'journal_id', 1], ['lfi_allocation_reversals', 'journal_id', 1],
            ['lfi_allocation_reversals', 'reversal_journal_id', -1]] as [$table, $journal, $sign]) {
            $q = $this->sum($spaceId, $table);
            $q->innerJoin('p', 'lf_journals', 'j', $q->expr()->andX(
                $q->expr()->eq('j.id', 'p.' . $journal), $q->expr()->eq('j.space_id', 'p.space_id')))
                ->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter($from)))
                ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($through)));
            if ($table === 'lfi_allocation_reversals') {
                // 0: only unlinked, so the money was never of this invoice.
                $q->andWhere($q->expr()->gt('p.reversal_journal_id', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
            }
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $received[(int)$row['invoice_id']] = ($received[(int)$row['invoice_id']] ?? 0) + $sign * (int)$row['amount'];
            }
        }
        $q = $this->sum($spaceId, 'lfi_hist_payments');
        $q->andWhere($q->expr()->gte('p.booking_date', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('p.booking_date', $q->createNamedParameter($through)));
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $received[(int)$row['invoice_id']] = ($received[(int)$row['invoice_id']] ?? 0) + (int)$row['amount'];
        }
        return array_filter($received);
    }

    private function sum(int $spaceId, string $table): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        return $q->select('p.invoice_id')->selectAlias($q->func()->sum('p.amount_minor'), 'amount')->from($table, 'p')
            ->innerJoin('p', 'lfi_invoices', 'i', $q->expr()->andX(
                $q->expr()->eq('i.id', 'p.invoice_id'), $q->expr()->eq('i.space_id', 'p.space_id')))
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('i.kind', $q->createNamedParameter('invoice')))->groupBy('p.invoice_id');
    }

    /**
     * @param array<array-key,mixed> $ids
     * @return array<int,string>
     */
    private function contacts(int $spaceId, array $ids): array {
        $names = [];
        foreach (array_chunk(array_values(array_unique(array_filter($ids, is_int(...)))), self::CHUNK) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'name')->from('lf_contacts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $names[(int)$row['id']] = (string)$row['name'];
            }
        }
        return $names;
    }
}
