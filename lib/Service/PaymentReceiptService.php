<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Non-fiscal receipt of a recorded payment, for a small printer (docs/RECEIPTS.md).
 *
 * Everything printed is read here from the posted journal; the browser only lays it out. Printing
 * writes one row that numbers the prints and never touches a journal, a document or a balance.
 */
final class PaymentReceiptService {
    public const PAPERS = [58, 80];
    private const LAYOUTS = 'lf_receipt_layouts';
    private const PRINTS = 'lf_receipt_prints';
    private const DOCUMENTS = ['hidden', 'short'];

    public function __construct(
        private AccessService $access,
        private LedgerService $ledger,
        private ReceiptNumberService $numbers,
        private WriteService $writer,
        private IDBConnection $db,
        private BusinessClock $clock,
    ) {}

    /** @return array{paperMm:int,showLogo:bool,customerDocument:string,footer:?string} */
    public function settings(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        return $this->layout($spaceId);
    }

    /** @return array{paperMm:int,showLogo:bool,customerDocument:string,footer:?string} */
    public function configure(int $spaceId, int $paperMm, bool $showLogo, string $customerDocument, ?string $footer): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.configure');
        $footer = self::footer($paperMm, $customerDocument, $footer);
        $values = ['paper_mm' => $paperMm, 'show_logo' => $showLogo ? 1 : 0, 'customer_document' => $customerDocument,
            'footer' => $footer, 'updated_by' => $this->access->uid(), 'updated_at' => $this->clock->timestamp()];
        $this->db->insertIgnoreConflict(self::LAYOUTS, ['space_id' => $spaceId] + $values);
        $this->writer->update(self::LAYOUTS, $values, ['space_id' => $spaceId]);
        return $this->layout($spaceId);
    }

    /**
     * What the receipt of a payment says. Reading it prints nothing.
     *
     * @return array<string,mixed>
     */
    public function receipt(int $spaceId, int $journalId): array {
        // LedgerService requires ledger.read before it looks for the journal.
        $journal = $this->ledger->journal($spaceId, $journalId);
        if ($journal['reversed_journal_id'] !== null) {
            throw new DomainException('receipt_not_payment');
        }
        [$minor, $currency] = $this->cash($spaceId, $journalId);
        $layout = $this->layout($spaceId);
        $party = $this->party($spaceId, $journalId);
        $method = $journal['payment_method_id'] === null ? null
            : $this->column('lf_payment_methods', 'name', $spaceId, (int)$journal['payment_method_id']);
        return [
            'journalId' => $journalId, 'number' => $this->numbers->forJournal($spaceId, $journalId),
            'direction' => $minor > 0 ? 'received' : 'paid', 'amountMinor' => abs($minor), 'currency' => $currency,
            'paidOn' => (string)$journal['effective_on'], 'description' => (string)$journal['memo'],
            'paymentMethod' => $method, 'documentNumber' => $party['document'], 'partyName' => $party['name'],
            'partyDocument' => $layout['customerDocument'] === 'short' ? self::shortDocument($party['taxId']) : null,
            'reversed' => $this->reversed($spaceId, $journalId), 'issuer' => $this->issuer($spaceId, $layout['showLogo']),
            'layout' => $layout, 'prints' => $this->printed($spaceId, $journalId),
        ];
    }

    /**
     * Number the next print. Only the first one is not a copy.
     *
     * @return array{printNo:int,copy:bool}
     */
    public function print(int $spaceId, int $journalId): array {
        $this->receipt($spaceId, $journalId);
        for ($attempt = 1; ; $attempt++) {
            $next = $this->printed($spaceId, $journalId) + 1;
            try {
                $this->writer->insert(self::PRINTS, ['space_id' => $spaceId, 'journal_id' => $journalId, 'print_no' => $next,
                    'printed_by' => $this->access->uid(), 'printed_at' => $this->clock->timestamp()]);
                return ['printNo' => $next, 'copy' => $next > 1];
            } catch (DbException $e) {
                // Two simultaneous prints ask for the same number: the later one takes the next.
                if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION || $attempt >= 5) {
                    throw $e;
                }
            }
        }
    }

    /** Validate the layout and return the footer as it is stored. */
    public static function footer(int $paperMm, string $customerDocument, ?string $footer): ?string {
        $footer = trim((string)$footer);
        if (!in_array($paperMm, self::PAPERS, true) || !in_array($customerDocument, self::DOCUMENTS, true)
            || mb_strlen($footer) > 200) {
            throw new DomainException('invalid_receipt_layout');
        }
        return $footer === '' ? null : $footer;
    }

    /** Enough to tell two customers apart, not enough to identify one: the last four characters. */
    public static function shortDocument(?string $document): ?string {
        $clean = preg_replace('/[^A-Za-z0-9]/', '', (string)$document) ?? '';
        return strlen($clean) < 8 ? null : '***' . substr($clean, -4);
    }

    /** @return array{paperMm:int,showLogo:bool,customerDocument:string,footer:?string} */
    private function layout(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::LAYOUTS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? ['paperMm' => 80, 'showLogo' => true, 'customerDocument' => 'hidden', 'footer' => null]
            : ['paperMm' => (int)$row['paper_mm'], 'showLogo' => (int)$row['show_logo'] === 1,
                'customerDocument' => (string)$row['customer_document'],
                'footer' => $row['footer'] === null ? null : (string)$row['footer']];
    }

    /**
     * Money that entered (positive) or left the own accounts. A transfer between them, or an entry
     * that never touched them, is not a payment.
     *
     * @return array{int,string}
     */
    private function cash(int $spaceId, int $journalId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('p.amount_minor', 'p.currency')->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.is_bank', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        $rows = $q->executeQuery()->fetchAllAssociative();
        $minor = array_sum(array_map(static fn(array $r): int => (int)$r['amount_minor'], $rows));
        if ($minor === 0) {
            throw new DomainException('receipt_not_payment');
        }
        return [$minor, (string)$rows[0]['currency']];
    }

    private function reversed(int $spaceId, int $journalId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('reversed_journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchOne() !== false;
    }

    /**
     * Who paid or was paid, from the document or the bill this payment settled.
     *
     * @return array{name:?string,taxId:?string,document:?string}
     */
    private function party(int $spaceId, int $journalId): array {
        $none = ['name' => null, 'taxId' => null, 'document' => null];
        $invoiceId = DocumentJournals::of($this->db, $spaceId, [$journalId])[$journalId]['invoiceId'] ?? null;
        $q = $this->db->getQueryBuilder();
        $q->select('c.name', 'c.tax_id');
        if ($invoiceId !== null) {
            $q->addSelect('d.number')->from('lfi_invoices', 'd')
                ->where($q->expr()->eq('d.id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        } else {
            $q->selectAlias('d.reference', 'number')->from('lfob_settlements', 's')
                ->innerJoin('s', 'lfob_obligations', 'd', 'd.id = s.obligation_id AND d.space_id = s.space_id')
                ->where($q->expr()->eq('s.journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        }
        $q->leftJoin('d', 'lf_contacts', 'c', 'c.id = d.contact_id AND c.space_id = d.space_id')
            ->andWhere($q->expr()->eq('d.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? $none : ['name' => $row['name'] === null ? null : (string)$row['name'],
            'taxId' => $row['tax_id'] === null ? null : (string)$row['tax_id'], 'document' => (string)$row['number']];
    }

    /**
     * The first active company of the workspace, or the workspace itself.
     *
     * @return array{name:string,taxId:?string,logoCompanyId:?int}
     */
    private function issuer(int $spaceId, bool $showLogo): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'legal_name', 'trade_name', 'tax_id', 'logo_version')->from('lf_companies')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->orderBy('id', 'ASC')->setMaxResults(1);
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            $s = $this->db->getQueryBuilder();
            $s->select('name')->from('lf_spaces')
                ->where($s->expr()->eq('id', $s->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            return ['name' => (string)$s->executeQuery()->fetchOne(), 'taxId' => null, 'logoCompanyId' => null];
        }
        $trade = trim((string)$row['trade_name']);
        return ['name' => $trade === '' ? (string)$row['legal_name'] : $trade,
            'taxId' => $row['tax_id'] === null || $row['tax_id'] === '' ? null : (string)$row['tax_id'],
            'logoCompanyId' => $showLogo && !empty($row['logo_version']) ? (int)$row['id'] : null];
    }

    private function printed(int $spaceId, int $journalId): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->max('print_no'))->from(self::PRINTS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    }

    private function column(string $table, string $column, int $spaceId, int $id): ?string {
        $q = $this->db->getQueryBuilder();
        $q->select($column)->from($table)
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $value = $q->executeQuery()->fetchOne();
        return $value === false ? null : (string)$value;
    }
}
