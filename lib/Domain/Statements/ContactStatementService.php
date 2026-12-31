<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Statements;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Documents\DocumentSettingsService;
use OCA\LibreFinance\Domain\Documents\DocumentText;
use OCA\LibreFinance\Domain\Documents\IssuerSnapshotService;
use OCA\LibreFinance\Domain\Documents\PdfRenderer;
use OCA\LibreFinance\Domain\Mail\CustomerMailer;
use OCA\LibreFinance\Domain\Mail\MailLog;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Statement of account of one contact: what was billed, paid and is still open, as a customer (receivable) or as a
 * supplier (payable). Read only. It reads the payables and receivables of that contact and nothing else.
 */
final class ContactStatementService {
    private const OBLIGATIONS = 'librefinance_obligations';
    private const INVOICING = 'librefinance_invoicing';
    private const MAX_DOCUMENTS = 5000;
    /** Lines of one statement; a longer period is refused, never cut. */
    private const MAX_ENTRIES = 1000;

    public function __construct(
        private FinanceApi $finance,
        private AccessService $access,
        private IDBConnection $db,
        private DocumentSettingsService $documents,
        private IssuerSnapshotService $issuers,
        private PdfRenderer $renderer,
        private CustomerMailer $mailer,
        private MailLog $log,
    ) {}

    /** @return array<string,mixed> */
    public function statement(int $spaceId, int $contactId, string $direction, string $from, string $through): array {
        $this->finance->requireModuleCapability($spaceId, self::OBLIGATIONS, 'obligations.read');
        $this->finance->requireModuleCapability($spaceId, self::OBLIGATIONS, 'contacts.read');
        if (!in_array($direction, ['receivable', 'payable'], true)) {
            throw new DomainException('invalid_kind');
        }
        foreach ([$from, $through] as $date) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                throw new DomainException('invalid_date');
            }
        }
        if ($from > $through) {
            throw new DomainException('invalid_period');
        }
        $contact = $this->contact($spaceId, $contactId);
        $documents = $this->obligations($spaceId, $contactId, $direction, $through);
        $accounts = StatementCalculator::accounts($documents, $this->payments($spaceId, $documents), $from, $through);
        if (array_sum(array_map(static fn(array $a): int => count($a['entries']) + count($a['open']), $accounts)) > self::MAX_ENTRIES) {
            throw new DomainException('statement_too_large');
        }
        foreach ($accounts as &$account) {
            $account = ['currency' => $account['currency'], 'currencyPrecision' => CurrencyMetadata::precision($account['currency'])] + $account;
        }
        unset($account);
        return ['contactId' => $contactId, 'contactName' => $contact['name'], 'recipient' => $contact['email'], 'direction' => $direction,
            'from' => $from, 'through' => $through, 'accounts' => $accounts];
    }

    /** @return array{content:string,name:string} */
    public function pdf(int $spaceId, int $contactId, string $direction, string $from, string $through, ?string $language): array {
        $this->finance->requireModuleCapability($spaceId, self::OBLIGATIONS, 'reports.export');
        $statement = $this->statement($spaceId, $contactId, $direction, $from, $through);
        return $this->render($spaceId, $statement, $this->language($spaceId, $contactId, $language));
    }

    /** @return array{mails:list<array<string,mixed>>} */
    public function mails(int $spaceId, int $contactId): array {
        $this->finance->requireModuleCapability($spaceId, self::INVOICING, 'invoice.read');
        $this->contact($spaceId, $contactId);
        return ['mails' => $this->log->history($spaceId, 'contact_id', $contactId, 'statement')];
    }

    /**
     * Send the statement as a PDF to the contact's registered address. The same request key never sends twice.
     *
     * @return array<string,mixed> the history entry
     */
    public function send(int $spaceId, int $contactId, string $direction, string $from, string $through, ?string $language,
        string $requestKey): array {
        $this->finance->requireModuleCapability($spaceId, self::INVOICING, 'invoice.manage');
        $this->finance->requireModuleCapability($spaceId, self::OBLIGATIONS, 'reports.export');
        if (preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D', $requestKey) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
        $statement = $this->statement($spaceId, $contactId, $direction, $from, $through);
        $to = $this->mailer->address($statement['recipient']);
        $key = 'statement:' . $contactId . ':' . $requestKey;
        $stored = $this->log->byKey($spaceId, $key);
        if ($stored !== null) {
            return MailLog::row($stored);
        }
        $this->log->requireManualRoom($spaceId, $contactId);
        $language = $this->language($spaceId, $contactId, $language);
        $file = $this->render($spaceId, $statement, $language);
        $issuer = $this->issuer($spaceId);
        $emails = array_values(array_filter($issuer['contact'], static fn(string $text): bool => str_contains($text, '@')));
        $message = ['language' => $language, 'footer' => $issuer['name']] + StatementTemplate::message($statement, $issuer['name'], $language);
        $id = $this->log->claim($spaceId, $contactId, null, 'statement', $key, $this->access->uid());
        if ($id !== null) {
            $this->log->describe($id, $to, $message, $file['name']);
            try {
                $this->mailer->send($to, $message, $emails[0] ?? null, $file + ['type' => 'application/pdf'], false);
                $this->log->finish($id, 'sent', null);
            } catch (DomainException $e) {
                $this->log->finish($id, 'failed', $e->getMessage());
            }
        }
        return MailLog::row($this->log->byKey($spaceId, $key) ?? throw new DomainException('invoice_concurrent_change'));
    }

    /** @param array<string,mixed> $statement @return array{content:string,name:string} */
    private function render(int $spaceId, array $statement, string $language): array {
        $issuer = $this->issuer($spaceId);
        $title = StatementTemplate::word($language, 'title');
        $name = trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', (string)iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $statement['contactName'])), '-');
        return ['content' => $this->renderer->render(StatementTemplate::html($statement, $issuer,
            $this->issuers->logoDataUri($spaceId, $issuer['logo'] ?? null), $language), $title . ' ' . $statement['contactName'],
            StatementTemplate::word($language, 'page')),
            'name' => StatementTemplate::word($language, 'file') . '-' . ($name === '' ? $statement['contactId'] : $name) . '-' . $statement['through'] . '.pdf'];
    }

    /** @return array{name:string,address:list<string>,contact:list<string>,logo?:?string} */
    private function issuer(int $spaceId): array {
        $issuer = $this->issuers->current($spaceId);
        if ($issuer !== null) {
            return $issuer;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('name')->from('lf_spaces')->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return ['name' => (string)$q->executeQuery()->fetchOne(), 'address' => [], 'contact' => []];
    }

    private function language(int $spaceId, int $contactId, ?string $language): string {
        return DocumentText::requireLanguage($language ?? $this->documents->contactLanguage($spaceId, $contactId)
            ?? $this->documents->read($spaceId)['language']);
    }

    /** @return array{name:string,email:?string} */
    private function contact(int $spaceId, int $contactId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('name', 'email')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('contact_not_found');
        }
        return ['name' => (string)$row['name'], 'email' => ((string)$row['email']) === '' ? null : (string)$row['email']];
    }

    /**
     * Titles of the contact that count. A cancelled one never had a payment and is not owed.
     *
     * @return list<array<string,mixed>>
     */
    private function obligations(int $spaceId, int $contactId, string $direction, string $through): array {
        $q = $this->db->getQueryBuilder();
        $q->select('o.id', 'o.reference', 'o.description', 'o.currency', 'o.amount_minor', 'o.paid_minor', 'o.issued_on', 'o.due_on')
            ->selectAlias('i.id', 'invoice_id')->selectAlias('i.number', 'invoice_number')
            ->from('lfob_obligations', 'o')
            ->leftJoin('o', 'lf_invoice_obligation_links', 'l', $q->expr()->andX($q->expr()->eq('l.obligation_id', 'o.id'), $q->expr()->eq('l.space_id', 'o.space_id')))
            ->leftJoin('l', 'lfi_invoices', 'i', $q->expr()->andX($q->expr()->eq('i.id', 'l.invoice_id'), $q->expr()->eq('i.space_id', 'l.space_id')))
            ->where($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('o.contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('o.kind', $q->createNamedParameter($direction)))
            ->andWhere($q->expr()->neq('o.status', $q->createNamedParameter('cancelled')))
            ->andWhere($q->expr()->lte('o.issued_on', $q->createNamedParameter($through)))
            ->orderBy('o.id', 'ASC')->setMaxResults(self::MAX_DOCUMENTS + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        if (count($rows) > self::MAX_DOCUMENTS) {
            throw new DomainException('statement_too_large');
        }
        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'invoiceId' => $r['invoice_id'] === null ? null : (int)$r['invoice_id'],
            'number' => (string)($r['invoice_number'] ?? $r['reference']), 'description' => (string)$r['description'], 'currency' => (string)$r['currency'],
            'issuedOn' => (string)$r['issued_on'], 'dueOn' => (string)$r['due_on'], 'amountMinor' => (int)$r['amount_minor'],
            'paidMinor' => (int)$r['paid_minor']], $rows);
    }

    /**
     * Every dated payment of the documents: settlements recorded here and the source payments of imported ones.
     *
     * @param list<array<string,mixed>> $documents
     * @return array<int,list<array{on:string,amountMinor:int}>>
     */
    private function payments(int $spaceId, array $documents): array {
        $out = [];
        $byInvoice = array_column(array_filter($documents, static fn(array $d): bool => $d['invoiceId'] !== null), 'id', 'invoiceId');
        foreach ([['lfob_settlements', 'obligation_id', 'paid_on', array_combine(array_column($documents, 'id'), array_column($documents, 'id'))],
            ['lfi_hist_payments', 'invoice_id', 'booking_date', $byInvoice]] as [$table, $column, $date, $ids]) {
            foreach (array_chunk(array_keys($ids), 500) as $chunk) {
                $q = $this->db->getQueryBuilder();
                $q->select($column, $date, 'amount_minor')->from($table)
                    ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->in($column, $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                    ->orderBy('id', 'ASC');
                foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                    $out[$ids[(int)$row[$column]]][] = ['on' => (string)$row[$date], 'amountMinor' => (int)$row['amount_minor']];
                }
            }
        }
        return $out;
    }
}
