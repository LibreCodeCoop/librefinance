<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Documents;

use DomainException;
use OCA\LibreFinance\Domain\Banking\ChargeService;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\FileStoreService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;

/**
 * Customer PDF of a sales invoice. A draft can only be previewed, with a visible mark, and nothing is kept. An
 * issued invoice gets numbered versions whose bytes are stored once and never replaced: when something printed
 * changed (a payment, a cancellation, the language), a new version is added and the older ones stay readable.
 *
 * Nothing here posts, settles, changes the invoice or issues a tax document.
 */
class InvoicePdfService {
    private const MODULE = 'librefinance_invoicing';
    private const ISSUED = ['issued', 'partially_paid', 'paid', 'cancelled'];
    /** Versions one invoice may have; each needs a change of what is printed. */
    private const MAX_VERSIONS = 200;

    public function __construct(
        private FinanceApi $finance,
        private AccessService $access,
        private InvoiceService $invoices,
        private ChargeService $charges,
        private DocumentSettingsService $settings,
        private IssuerSnapshotService $issuers,
        private PdfRenderer $renderer,
        private FileStoreService $files,
        private WriteService $writer,
        private IAppData $appData,
        private IDBConnection $db,
    ) {}

    /** @return array{versions:list<array<string,mixed>>,language:string,contactLanguage:?string} */
    public function versions(int $spaceId, int $invoiceId): array {
        $invoice = $this->invoices->show($spaceId, $invoiceId)['invoice'];
        $this->requireSale($invoice);
        $own = $this->settings->contactLanguage($spaceId, (int)$invoice['contact_id']);
        return ['versions' => array_map(static fn(array $row): array => self::row($row, $invoice), $this->rows($spaceId, $invoiceId)),
            'language' => $own ?? $this->settings->read($spaceId)['language'], 'contactLanguage' => $own];
    }

    /** @return array{content:string,name:string} a marked preview of a draft; nothing is stored */
    public function preview(int $spaceId, int $invoiceId, ?string $language): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $detail = $this->invoices->show($spaceId, $invoiceId);
        $this->requireSale($detail['invoice']);
        if ($detail['invoice']['status'] !== 'draft') {
            throw new DomainException('invoice_not_draft');
        }
        $issuer = $this->issuers->current($spaceId) ?? ['name' => $this->spaceName($spaceId), 'address' => [], 'contact' => [], 'logo' => null];
        $model = $this->model($spaceId, $detail, $issuer, $this->liveCustomer($spaceId, (int)$detail['invoice']['contact_id']),
            $language, null, null);
        return ['content' => $this->print($spaceId, $model, $issuer['logo']), 'name' => self::fileName($model)];
    }

    /**
     * The PDF of an issued invoice as it is now. When nothing printed changed since the last version, that version
     * is returned (created is false) instead of a new one.
     *
     * @return array{version:array<string,mixed>,created:bool,warnings:list<string>}
     */
    public function issue(int $spaceId, int $invoiceId, ?string $language, ?string $notes, ?string $footer): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $uid = $this->access->uid();
        $detail = $this->invoices->show($spaceId, $invoiceId);
        $invoice = $detail['invoice'];
        $this->requireSale($invoice);
        if (!in_array($invoice['status'], self::ISSUED, true)) {
            throw new DomainException('invoice_not_issued');
        }
        $issuer = $this->issuers->capture($spaceId, $invoiceId, IssuerSnapshotService::WITH_FIRST_PDF, $uid);
        if ($issuer === null) {
            throw new DomainException('invoice_pdf_issuer_required');
        }
        $party = $this->invoices->partySnapshot($spaceId, $invoiceId);
        // Imported documents have no verified customer snapshot: their PDF shows the customer as it is now.
        $customer = $party['snapshot'] ?? $this->liveCustomer($spaceId, (int)$invoice['contact_id']);
        $model = $this->model($spaceId, $detail, $issuer, $customer, $language, $notes, $footer);
        $hash = hash('sha256', json_encode([$model, $issuer['logo'] ?? null],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $warnings = PdfRenderer::canPrint(json_encode($model, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ? [] : ['unsupported_characters'];
        $rows = $this->rows($spaceId, $invoiceId);
        if ($rows !== [] && hash_equals((string)$rows[0]['model_hash'], $hash)) {
            return ['version' => self::row($rows[0], $invoice), 'created' => false, 'warnings' => $warnings];
        }
        if (count($rows) >= self::MAX_VERSIONS) {
            throw new DomainException('invoice_pdf_limit');
        }
        $version = $rows === [] ? 1 : (int)$rows[0]['version'] + 1;
        $model['version'] = $version;
        $content = $this->print($spaceId, $model, $issuer['logo'] ?? null);
        $contentHash = hash('sha256', $content);
        // The bytes go under their own hash before the row names them: a lost race or a failed insert leaves an
        // unused file, never a version without its bytes or one whose bytes were replaced.
        $folder = $this->folder($spaceId, true);
        if (!$folder->fileExists($contentHash)) {
            $folder->newFile($contentHash, $content);
        }
        try {
            $this->writer->insert('lfi_invoice_pdfs', ['space_id' => $spaceId, 'invoice_id' => $invoiceId, 'version' => $version,
                'language' => $model['language'], 'document_status' => (string)$invoice['status'], 'paid_minor' => $model['totals']['paidMinor'],
                'model_hash' => $hash, 'content_hash' => $contentHash, 'byte_size' => strlen($content), 'created_by' => $uid,
                'created_at' => time()]);
        } catch (DbException $e) {
            if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            throw new DomainException('invoice_concurrent_change', previous: $e);
        }
        $this->writer->insert('lfi_audit', ['space_id' => $spaceId, 'invoice_id' => $invoiceId, 'action' => 'invoice.pdf_created',
            'actor_uid' => $uid, 'occurred_at' => time()]);
        return ['version' => self::row($this->rows($spaceId, $invoiceId)[0], $invoice), 'created' => true, 'warnings' => $warnings];
    }

    /** @return array{content:string,name:string} */
    public function download(int $spaceId, int $invoiceId, int $version): array {
        $invoice = $this->invoice($spaceId, $invoiceId);
        return $this->stored($spaceId, $invoiceId, (string)$invoice['number'], $version);
    }

    /**
     * Copy one version to the workspace's Nextcloud folder (file layout "sales_invoice"), written as the caller
     * and linked to the invoice as evidence.
     *
     * @return array{path:string,evidence:array<string,mixed>}
     */
    public function saveToFiles(int $spaceId, int $invoiceId, int $version): array {
        $file = $this->download($spaceId, $invoiceId, $version);
        return $this->files->storeSalesInvoice($spaceId, $invoiceId, 'v' . $version, $file['content']);
    }

    /**
     * The document to send with a message: the last version when it still says how the invoice is, or a new one.
     *
     * @return array{content:string,name:string}
     */
    public function forSending(int $spaceId, int $invoiceId, ?string $language): array {
        $list = $this->versions($spaceId, $invoiceId);
        $last = $list['versions'][0] ?? null;
        $version = $last !== null && !$last['outdated'] && $last['language'] === ($language ?? $list['language']) ? $last['version']
            : $this->issue($spaceId, $invoiceId, $language, null, null)['version']['version'];
        return $this->download($spaceId, $invoiceId, $version);
    }

    /** The last version of an invoice that is not cancelled, or null. @return ?array{content:string,name:string} */
    public function latest(int $spaceId, int $invoiceId): ?array {
        $last = $this->versions($spaceId, $invoiceId)['versions'][0] ?? null;
        try {
            return $last === null || $last['documentStatus'] === 'cancelled' ? null : $this->download($spaceId, $invoiceId, $last['version']);
        } catch (DomainException) {
            return null; // the file is gone; the message says everything that matters
        }
    }

    /** Who signs the messages about an invoice, and where answers go. @return array{name:string,email:?string} */
    public function issuer(int $spaceId, int $invoiceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $identity = $this->issuers->find($spaceId, $invoiceId) ?? $this->issuers->current($spaceId);
        $emails = array_values(array_filter($identity['contact'] ?? [], static fn(string $text): bool => str_contains($text, '@')));
        return ['name' => $identity['name'] ?? $this->spaceName($spaceId), 'email' => $emails[0] ?? null];
    }

    /** How to pay an open invoice, as plain text; empty when there is nothing to say. @param array<string,mixed> $invoice */
    public function paymentText(int $spaceId, array $invoice, string $language): string {
        if (!in_array($invoice['status'], ['issued', 'partially_paid'], true)) {
            return '';
        }
        return InvoicePdfTemplate::paymentText($this->payment($spaceId, $invoice, $this->settings->read($spaceId)['bank']), $language,
            static fn(int $minor): string => DocumentText::money($minor, (string)$invoice['currency'],
                CurrencyMetadata::precision((string)$invoice['currency']), $language));
    }

    /**
     * The latest version a customer may download, by invoice id. A version made before the invoice was cancelled
     * lacks the mark, so it is no longer offered. The caller (the portal) has checked the grant and the documents.
     *
     * @param array<int,string> $statuses current status by invoice id
     * @return array<int,int>
     */
    public function portalVersions(int $spaceId, array $statuses): array {
        $out = [];
        foreach (array_chunk(array_keys($statuses), 500) as $ids) {
            $q = $this->db->getQueryBuilder();
            $q->select('invoice_id', 'version', 'document_status')->from('lfi_invoice_pdfs')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('invoice_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
                ->orderBy('version', 'ASC');
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $id = (int)$row['invoice_id'];
                if (($statuses[$id] === 'cancelled') === ($row['document_status'] === 'cancelled')) {
                    $out[$id] = (int)$row['version'];
                } else {
                    unset($out[$id]);
                }
            }
        }
        return $out;
    }

    /** @return array{content:string,name:string} for the portal, after its own checks */
    public function portalDownload(int $spaceId, int $invoiceId, string $number, string $status): array {
        $version = $this->portalVersions($spaceId, [$invoiceId => $status])[$invoiceId] ?? throw new DomainException('invoice_pdf_not_found');
        return $this->stored($spaceId, $invoiceId, $number, $version);
    }

    /** @return array{content:string,name:string} */
    private function stored(int $spaceId, int $invoiceId, string $number, int $version): array {
        $q = $this->db->getQueryBuilder();
        $q->select('content_hash', 'language')->from('lfi_invoice_pdfs')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('version', $q->createNamedParameter($version, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('invoice_pdf_not_found');
        }
        try {
            $content = $this->folder($spaceId)->getFile((string)$row['content_hash'])->getContent();
        } catch (NotFoundException) {
            throw new DomainException('invoice_pdf_unavailable');
        }
        if (!hash_equals((string)$row['content_hash'], hash('sha256', $content))) {
            throw new DomainException('invoice_pdf_unavailable');
        }
        return ['content' => $content, 'name' => self::fileName(['language' => (string)$row['language'], 'number' => $number,
            'status' => 'issued', 'version' => $version])];
    }

    /** @param array<string,mixed> $model */
    private function print(int $spaceId, array $model, ?string $logo): string {
        $language = (string)$model['language'];
        return $this->renderer->render(InvoicePdfTemplate::html($model, $this->issuers->logoDataUri($spaceId, $logo)),
            InvoicePdfTemplate::word($language, 'title') . ' ' . $model['number'], InvoicePdfTemplate::word($language, 'page'));
    }

    /**
     * Everything the PDF prints, taken from the stored document (never recalculated).
     *
     * @param array<string,mixed> $detail InvoiceService::show()
     * @param array<string,mixed> $issuer
     * @param array<string,mixed> $customer contact identity (ContactProfile::snapshot shape)
     * @return array<string,mixed>
     */
    private function model(int $spaceId, array $detail, array $issuer, array $customer, ?string $language,
        ?string $notes, ?string $footer): array {
        $invoice = $detail['invoice'];
        $settings = $this->settings->read($spaceId);
        $language = DocumentText::requireLanguage($language
            ?? $this->settings->contactLanguage($spaceId, (int)$invoice['contact_id']) ?? $settings['language']);
        return self::compose($detail, $issuer, $customer, $language, $this->payment($spaceId, $invoice, $settings['bank']),
            // Null takes the workspace's default; an empty text prints none.
            $notes === null ? $settings['notes'] : DocumentSettingsService::text($notes, DocumentSettingsService::NOTES_LIMIT, true),
            $footer === null ? $settings['footer'] : DocumentSettingsService::text($footer, DocumentSettingsService::FOOTER_LIMIT, true));
    }

    /** @param array<string,mixed> $invoice @param array<string,?string> $bank @return array{charges:list<array<string,mixed>>,bank:array<string,?string>} */
    private function payment(int $spaceId, array $invoice, array $bank): array {
        $charges = [];
        if (in_array($invoice['status'], ['issued', 'partially_paid'], true)) {
            foreach ($this->charges->forInvoice($spaceId, (int)$invoice['id'])['charges'] as $charge) {
                if ($charge['status'] === 'open' && ($charge['pixCopyPaste'] !== null || $charge['boletoLine'] !== null)) {
                    $charges[] = ['pixCopyPaste' => $charge['pixCopyPaste'], 'boletoLine' => $charge['boletoLine'],
                        'amountMinor' => $charge['amountCents']];
                }
            }
        }
        return ['charges' => $charges, 'bank' => $bank];
    }

    /**
     * Pure part of the model.
     *
     * @param array<string,mixed> $detail
     * @param array<string,mixed> $issuer
     * @param array<string,mixed> $customer
     * @param array{charges:list<array<string,mixed>>,bank:array<string,?string>} $payment
     * @return array<string,mixed>
     */
    public static function compose(array $detail, array $issuer, array $customer, string $language, array $payment,
        ?string $notes, ?string $footer): array {
        $invoice = $detail['invoice'];
        $lines = [];
        $gross = 0;
        $discounts = 0;
        foreach ($detail['lines'] as $line) {
            $snapshot = $line['tax_snapshot'];
            $discount = (int)($snapshot['discountMinor'] ?? 0);
            $labels = [];
            foreach (($snapshot['rules'] ?? (isset($snapshot['label']) ? [$snapshot] : [])) as $rule) {
                $label = (string)($rule['label'] ?? $rule['code'] ?? '');
                if ($label !== '') {
                    $labels[] = $label;
                }
            }
            $gross += $line['quantity'] * $line['unit_price_minor'];
            $discounts += $discount;
            $lines[] = ['description' => (string)$line['description'], 'quantity' => $line['quantity'],
                'unitPriceMinor' => $line['unit_price_minor'], 'discountMinor' => $discount, 'taxes' => $labels,
                'totalMinor' => $line['total_minor']];
        }
        $address = $customer['profile']['billingAddress'] ?? [];
        $country = $address['country'] ?? null;
        return ['language' => $language, 'number' => (string)$invoice['number'], 'status' => (string)$invoice['status'], 'version' => null,
            'issueOn' => (string)$invoice['issue_on'], 'dueOn' => (string)$invoice['due_on'], 'currency' => (string)$invoice['currency'],
            'precision' => CurrencyMetadata::precision((string)$invoice['currency']),
            'issuer' => ['name' => $issuer['name'], 'tradeName' => $issuer['tradeName'] ?? null, 'taxId' => $issuer['taxId'] ?? null,
                'municipalRegistration' => $issuer['municipalRegistration'] ?? null, 'stateRegistration' => $issuer['stateRegistration'] ?? null,
                'address' => $issuer['address'], 'contact' => $issuer['contact']],
            'customer' => ['name' => (string)$customer['name'], 'taxId' => $customer['taxId'] ?? null,
                'address' => IssuerSnapshotService::addressLines($address['line1'] ?? null, $address['line2'] ?? null,
                    $address['city'] ?? null, $address['region'] ?? null, $address['postalCode'] ?? null, $country),
                'contact' => array_values(array_filter([$customer['profile']['contactPerson'] ?? null, $customer['email'] ?? null]))],
            'lines' => $lines,
            'totals' => ['grossMinor' => $gross, 'discountMinor' => $discounts, 'baseMinor' => $invoice['subtotal_minor'],
                'taxMinor' => $invoice['tax_minor'], 'withheldMinor' => $invoice['withheld_minor'], 'totalMinor' => $invoice['total_minor'],
                'paidMinor' => $invoice['paid_minor'] + $invoice['historical_paid_minor'], 'dueMinor' => $invoice['remaining_minor']],
            'payment' => $payment, 'notes' => $notes, 'footer' => $footer];
    }

    /** The customer as registered now, for a draft. @return array<string,mixed> */
    private function liveCustomer(int $spaceId, int $contactId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('contact_not_found');
        }
        return \OCA\LibreFinance\Service\ContactProfile::snapshot($row);
    }

    /** Header of a sales invoice the caller may read. @return array<string,mixed> */
    private function invoice(int $spaceId, int $invoiceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'number', 'kind')->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('invoice_not_found');
        }
        $this->requireSale($row);
        return $row;
    }

    /** @param array<string,mixed> $invoice */
    private function requireSale(array $invoice): void {
        if ($invoice['kind'] !== 'invoice') {
            throw new DomainException('invoice_pdf_sales_only');
        }
    }

    /** Newest first. @return list<array<string,mixed>> */
    private function rows(int $spaceId, int $invoiceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfi_invoice_pdfs')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('version', 'DESC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $invoice @return array<string,mixed> */
    private static function row(array $row, array $invoice): array {
        return ['version' => (int)$row['version'], 'language' => (string)$row['language'], 'documentStatus' => (string)$row['document_status'],
            // The invoice was paid, reopened or cancelled after this version was made.
            'outdated' => $row['document_status'] !== $invoice['status']
                || (int)$row['paid_minor'] !== $invoice['paid_minor'] + $invoice['historical_paid_minor'],
            'byteSize' => (int)$row['byte_size'], 'createdBy' => (string)$row['created_by'], 'createdAt' => (int)$row['created_at']];
    }

    private function folder(int $spaceId, bool $create = false): \OCP\Files\SimpleFS\ISimpleFolder {
        try {
            return $this->appData->getFolder('invoice-pdfs-' . $spaceId);
        } catch (NotFoundException $e) {
            if (!$create) {
                throw $e;
            }
            return $this->appData->newFolder('invoice-pdfs-' . $spaceId);
        }
    }

    private function spaceName(int $spaceId): string {
        $q = $this->db->getQueryBuilder();
        $q->select('name')->from('lf_spaces')->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return (string)$q->executeQuery()->fetchOne();
    }

    /** ASCII name from the document number: fatura-FAT-2026-001-v2.pdf @param array<string,mixed> $model */
    public static function fileName(array $model): string {
        $number = trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', (string)$model['number']), '-');
        return ($model['language'] === 'pt_BR' ? 'fatura-' : 'invoice-') . $number
            . ($model['status'] === 'draft' ? ($model['language'] === 'pt_BR' ? '-rascunho' : '-draft') : '-v' . (int)$model['version']) . '.pdf';
    }
}
