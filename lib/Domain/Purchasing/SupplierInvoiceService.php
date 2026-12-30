<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Purchasing;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\ModuleService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * Electronic invoices received from suppliers (docs/SUPPLIER-INVOICES.md). Importing keeps the file and creates
 * nothing in the books: a person reads it and asks for the draft bill, which is then reviewed and issued as any other.
 */
class SupplierInvoiceService {
    private const MODULE = 'librefinance_invoicing';
    private const PAGE = 50;
    private const CURRENCY = 'BRL';
    private const COLUMNS = ['id', 'access_key', 'model', 'series', 'number', 'issued_on', 'issuer_tax_id', 'issuer_name', 'total_minor',
        'cancelled_at', 'invoice_id', 'created_by', 'created_at'];

    public function __construct(private IDBConnection $db, private ModuleService $modules, private AccessService $access,
        private InvoiceService $invoices, private WriteService $write, private BusinessClock $clock, private IL10N $l) {}

    /** @return array{supplierInvoices:list<array<string,mixed>>,nextBeforeId:?int} */
    public function list(int $spaceId, int $beforeId): array {
        $this->require($spaceId, 'invoice.read');
        if ($beforeId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $q = $this->db->getQueryBuilder();
        $q->select(...self::COLUMNS)->from('lfi_received')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')->setMaxResults(self::PAGE + 1);
        if ($beforeId > 0) {
            $q->andWhere($q->expr()->lt('id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        $bills = $this->bills($spaceId, array_column($rows, 'invoice_id'));
        return ['supplierInvoices' => array_map(fn(array $row): array => $this->summary($row, $bills), $rows),
            'nextBeforeId' => $more ? (int)$rows[self::PAGE - 1]['id'] : null];
    }

    /** @return array<string,mixed> */
    public function detail(int $spaceId, int $id): array {
        $this->require($spaceId, 'invoice.read');
        return $this->describe($spaceId, $id);
    }

    /** @return array{name:string,content:string} */
    public function original(int $spaceId, int $id): array {
        $this->require($spaceId, 'invoice.read');
        $row = $this->row($spaceId, $id);
        return ['name' => $row['access_key'] . '-nfe.xml', 'content' => $this->bytes($row)];
    }

    /**
     * Keep one file. The same invoice is kept once: sending it again returns the one already there. A
     * cancellation event flags its invoice.
     *
     * @return array{result:'imported'|'existing'|'cancelled',supplierInvoice:array<string,mixed>}
     */
    public function import(int $spaceId, string $bytes): array {
        $this->require($spaceId, 'invoice.manage');
        $file = NfeXml::parse($bytes);
        if ($file['type'] === 'cancellation') {
            return ['result' => 'cancelled', 'supplierInvoice' => $this->cancel($spaceId, $file['key'], $bytes)];
        }
        if ($this->currency($spaceId) !== self::CURRENCY) {
            throw new DomainException('supplier_invoice_currency');
        }
        $known = $this->idOf($spaceId, $file['key']);
        if ($known === null) {
            // Two people sending the same file at once: the unique key keeps one, and both get it.
            $this->db->insertIgnoreConflict('lfi_received', ['space_id' => $spaceId, 'access_key' => $file['key'], 'model' => $file['model'],
                'series' => $file['series'], 'number' => $file['number'], 'issued_on' => $file['issuedOn'], 'issuer_tax_id' => $file['issuer']['taxId'],
                'issuer_name' => $file['issuer']['name'], 'total_minor' => $file['totalMinor'], 'original' => base64_encode($bytes),
                'original_hash' => hash('sha256', $bytes), 'created_by' => $this->access->uid(), 'created_at' => $this->clock->timestamp()]);
        }
        $id = $this->idOf($spaceId, $file['key']) ?? throw new DomainException('concurrent_change');
        return ['result' => $known === null ? 'imported' : 'existing', 'supplierInvoice' => $this->describe($spaceId, $id)];
    }

    /**
     * Create the draft bill a person asked for after reading the invoice. One at a time: another is possible only
     * when that draft was removed or that bill was cancelled.
     *
     * @return array<string,mixed>
     */
    public function bill(int $spaceId, int $id, int $contactId, string $number, string $dueOn): array {
        $this->require($spaceId, 'invoice.manage');
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->update('lfi_received')->set('space_id', 'space_id')->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->executeStatement();
            $row = $this->row($spaceId, $id);
            if ($row['cancelled_at'] !== null) {
                throw new DomainException('supplier_invoice_cancelled');
            }
            if (($this->bills($spaceId, [$row['invoice_id']])[(int)$row['invoice_id']]['status'] ?? 'cancelled') !== 'cancelled') {
                throw new DomainException('supplier_invoice_billed');
            }
            $file = NfeXml::parse($this->bytes($row));
            $bill = $this->invoices->create($spaceId, $number, 'bill', $contactId, (string)$row['issued_on'], $dueOn,
                array_map(static fn(array $line): array => $line + ['taxRuleId' => null], $this->lines($file)), 'BR');
            // The draft always asks for the money the supplier asks for.
            if ((int)$bill['totalMinor'] !== (int)$row['total_minor']) {
                throw new DomainException('supplier_invoice_inconsistent');
            }
            $this->write->update('lfi_received', ['invoice_id' => (int)$bill['id']], ['id' => $id, 'space_id' => $spaceId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        return $this->describe($spaceId, $id);
    }

    /** @return array<string,mixed> */
    private function cancel(int $spaceId, string $key, string $bytes): array {
        $id = $this->idOf($spaceId, $key) ?? throw new DomainException('supplier_invoice_not_found');
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_received')->set('cancelled_at', $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT))
            ->set('cancelled_by', $q->createNamedParameter($this->access->uid()))->set('cancel_original', $q->createNamedParameter(base64_encode($bytes)))
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('cancelled_at'))->executeStatement();
        return $this->describe($spaceId, $id);
    }

    /** @return array<string,mixed> */
    private function describe(int $spaceId, int $id): array {
        $row = $this->row($spaceId, $id);
        $file = NfeXml::parse($this->bytes($row));
        return [...$this->summary($row, $this->bills($spaceId, [$row['invoice_id']])), 'items' => $file['items'], 'installments' => $file['installments'],
            'lines' => $this->lines($file), 'contactId' => $this->supplier($spaceId, $file['issuer']['taxId']),
            'recipientTaxId' => $file['recipientTaxId'], 'forThisWorkspace' => $this->isOurs($spaceId, $file['recipientTaxId'])];
    }

    /** @return list<array{description:string,quantity:int,unitPriceMinor:int}> */
    private function lines(array $file): array {
        return SupplierInvoiceLines::of($file['items'], $file['totalMinor'], $this->l->t('Goods of invoice %1$s, series %2$s', [$file['number'], $file['series']]),
            $this->l->t('Freight, taxes and other amounts of the invoice'), InvoiceService::MAX_LINES);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<int,array{number:string,status:string}> $bills
     * @return array<string,mixed>
     */
    private function summary(array $row, array $bills): array {
        $bill = $bills[(int)$row['invoice_id']] ?? null;
        return ['id' => (int)$row['id'], 'accessKey' => (string)$row['access_key'], 'model' => (string)$row['model'], 'series' => (int)$row['series'],
            'number' => (int)$row['number'], 'issuedOn' => (string)$row['issued_on'], 'issuerTaxId' => (string)$row['issuer_tax_id'],
            'issuerName' => (string)$row['issuer_name'], 'totalMinor' => (int)$row['total_minor'], 'cancelled' => $row['cancelled_at'] !== null,
            'invoiceId' => $bill === null ? null : (int)$row['invoice_id'], 'invoiceNumber' => $bill['number'] ?? null, 'invoiceStatus' => $bill['status'] ?? null,
            'importedBy' => (string)$row['created_by'], 'importedAt' => (int)$row['created_at']];
    }

    /** @return array<int,array{number:string,status:string}> */
    private function bills(int $spaceId, array $ids): array {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'number', 'status')->from('lfi_invoices')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->neq('status', $q->createNamedParameter('removed'))); // an audited mark, no longer a bill
        $bills = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $bills[(int)$row['id']] = ['number' => (string)$row['number'], 'status' => (string)$row['status']];
        }
        return $bills;
    }

    /** The only active contact with this tax identifier; with two, a person has to choose. */
    private function supplier(int $spaceId, string $taxId): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_contacts')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->in('tax_id', $q->createNamedParameter([$taxId, self::punctuated($taxId)], IQueryBuilder::PARAM_STR_ARRAY)))->setMaxResults(2);
        $ids = $q->executeQuery()->fetchFirstColumn();
        return count($ids) === 1 ? (int)$ids[0] : null;
    }

    /** Whether the invoice names a company of this workspace; null when that cannot be told. */
    private function isOurs(int $spaceId, ?string $taxId): ?bool {
        $q = $this->db->getQueryBuilder();
        $q->select('tax_id')->from('lf_companies')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNotNull('tax_id'));
        $ours = array_map(static fn(mixed $value): string => (string)preg_replace('/[^0-9A-Z]/', '', (string)$value), $q->executeQuery()->fetchFirstColumn());
        return $taxId === null || $ours === [] ? null : in_array($taxId, $ours, true);
    }

    private static function punctuated(string $taxId): string {
        return strlen($taxId) === 11 ? (string)preg_replace('/^(.{3})(.{3})(.{3})(.{2})$/', '$1.$2.$3-$4', $taxId)
            : (string)preg_replace('/^(.{2})(.{3})(.{3})(.{4})(.{2})$/', '$1.$2.$3/$4-$5', $taxId);
    }

    private function idOf(int $spaceId, string $key): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lfi_received')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('access_key', $q->createNamedParameter($key)));
        $id = $q->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /** @return array<string,mixed> */
    private function row(int $spaceId, int $id): array {
        $q = $this->db->getQueryBuilder();
        $q->select(...self::COLUMNS)->addSelect('original', 'original_hash')->from('lfi_received')
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? throw new DomainException('supplier_invoice_not_found') : $row;
    }

    private function bytes(array $row): string {
        $bytes = base64_decode((string)$row['original'], true);
        if ($bytes === false || !hash_equals((string)$row['original_hash'], hash('sha256', $bytes))) {
            throw new DomainException('supplier_invoice_inconsistent');
        }
        return $bytes;
    }

    private function currency(int $spaceId): string {
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return (string)$q->executeQuery()->fetchOne();
    }

    private function require(int $spaceId, string $capability): void {
        $this->modules->requireEnabledForCapability($spaceId, self::MODULE, $capability);
        $this->access->requireFinancialCapability($spaceId, $capability);
    }
}
