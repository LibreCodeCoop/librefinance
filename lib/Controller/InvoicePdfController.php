<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\Domain\Documents\DocumentSettingsService;
use OCA\LibreFinance\Domain\Documents\InvoicePdfService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/**
 * Customer PDF of sales invoices: a commercial document, never a tax document.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceDocumentBankDetails from ResponseDefinitions
 * @psalm-import-type LibreFinanceDocumentSettings from ResponseDefinitions
 * @psalm-import-type LibreFinanceContactDocumentLanguage from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoicePdfVersions from ResponseDefinitions
 * @psalm-import-type LibreFinanceInvoicePdfCreated from ResponseDefinitions
 * @psalm-import-type LibreFinanceStoredFile from ResponseDefinitions
 */
final class InvoicePdfController extends ApiController {
    public function __construct(string $appName, IRequest $request, private InvoicePdfService $pdfs,
        private DocumentSettingsService $settings) {
        parent::__construct($appName, $request);
    }

    /**
     * Defaults printed on customer documents
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDocumentSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Language, issuer company, bank details, notes and footer
     * 401: Authentication required
     * 403: Capability invoice.read denied
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/document-settings')]
    public function settings(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->settings->settings($spaceId));
    }

    /**
     * Replace the defaults printed on customer documents
     *
     * They apply to PDFs made afterwards; versions already made never change.
     *
     * @param int $spaceId Workspace identifier
     * @param string $language Default language: pt_BR or en
     * @param int|null $companyId Active company that issues the documents; null uses the only active company
     * @param LibreFinanceDocumentBankDetails $bank Bank details for transfers; the IBAN check digits and the SWIFT/BIC shape are verified
     * @param string|null $notes Default notes, at most 2000 characters
     * @param string|null $footer Default footer, at most 300 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDocumentSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace or company not found
     * 422: Invalid language, IBAN, SWIFT/BIC or text
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/document-settings')]
    public function saveSettings(int $spaceId, string $language, ?int $companyId = null, array $bank = [],
        ?string $notes = null, ?string $footer = null): JSONResponse {
        return $this->respond(fn() => $this->settings->save($spaceId, ['language' => $language, 'companyId' => $companyId,
            'bank' => $bank, 'notes' => $notes, 'footer' => $footer]));
    }

    /**
     * Choose the document language of one customer
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param string|null $language pt_BR, en, or null for the workspace's default
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContactDocumentLanguage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved
     * 401: Authentication required
     * 403: Capability contacts.manage denied
     * 404: Workspace or contact not found
     * 422: Unknown language
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/contacts/{contactId}/document-language')]
    public function contactLanguage(int $spaceId, int $contactId, ?string $language = null): JSONResponse {
        return $this->respond(fn() => $this->settings->saveContactLanguage($spaceId, $contactId, $language));
    }

    /**
     * List the PDF versions of a sales invoice, newest first
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Sales invoice identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceInvoicePdfVersions, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Versions (outdated when the invoice was paid, reopened or cancelled afterwards) and the language a new one would use
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or invoice not found
     * 409: The document is a purchase
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/pdfs')]
    public function index(int $spaceId, int $invoiceId): JSONResponse {
        return $this->respond(fn() => $this->pdfs->versions($spaceId, $invoiceId));
    }

    /**
     * Make the PDF of an issued sales invoice
     *
     * Adds a version; versions already made are never replaced. When nothing printed changed since the last one,
     * that version is returned with created=false. Nothing is posted, sent or transmitted.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Sales invoice identifier
     * @param string|null $language pt_BR or en; null uses the customer's or the workspace's language
     * @param string|null $notes Notes of this invoice; null uses the workspace's, empty prints none
     * @param string|null $footer Footer of this invoice; null uses the workspace's, empty prints none
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceInvoicePdfCreated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The version; warnings has unsupported_characters when some text needs a script the PDF font does not have
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or invoice not found
     * 409: Not an issued sales invoice, no issuer company (invoice_pdf_issuer_required), a concurrent change, or no PDF library
     * 422: Invalid language or text, or a document too long
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/pdfs')]
    public function create(int $spaceId, int $invoiceId, ?string $language = null, ?string $notes = null,
        ?string $footer = null): JSONResponse {
        return $this->respond(fn() => $this->pdfs->issue($spaceId, $invoiceId, $language, $notes, $footer), Http::STATUS_CREATED);
    }

    /**
     * Preview the PDF of a draft sales invoice
     *
     * Marked as a draft; nothing is stored.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Draft sales invoice identifier
     * @param string|null $language pt_BR or en; null uses the customer's or the workspace's language
     * @return DataDownloadResponse<Http::STATUS_OK, 'application/pdf', array{Cache-Control: string, Content-Disposition: string, X-Content-Type-Options: string}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The marked PDF
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or invoice not found
     * 409: Not a draft sales invoice, or no PDF library
     * 422: Invalid language
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/pdf-preview')]
    public function preview(int $spaceId, int $invoiceId, ?string $language = null): Response {
        return $this->pdf(fn(): array => $this->pdfs->preview($spaceId, $invoiceId, $language));
    }

    /**
     * Download one PDF version of a sales invoice
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Sales invoice identifier
     * @param int $version Version number
     * @return DataDownloadResponse<Http::STATUS_OK, 'application/pdf', array{Cache-Control: string, Content-Disposition: string, X-Content-Type-Options: string}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The stored bytes, exactly as made
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace, invoice or version not found
     * 409: The stored file is gone or was changed (invoice_pdf_unavailable), or the document is a purchase
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/pdfs/{version}')]
    public function download(int $spaceId, int $invoiceId, int $version): Response {
        return $this->pdf(fn(): array => $this->pdfs->download($spaceId, $invoiceId, $version));
    }

    /**
     * Save one PDF version in the workspace's Nextcloud folder
     *
     * Written as the caller at the sales_invoice file layout path and linked to the invoice.
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Sales invoice identifier
     * @param int $version Version number
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceStoredFile, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Path of the new file and its link
     * 401: Authentication required
     * 403: Capability invoice.read or evidence.link denied, or module disabled
     * 404: Workspace, invoice or version not found
     * 409: The stored file is unavailable, or the document is a purchase
     * 422: Folder not configured or not writable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/pdfs/{version}/file')]
    public function save(int $spaceId, int $invoiceId, int $version): JSONResponse {
        return $this->respond(fn() => $this->pdfs->saveToFiles($spaceId, $invoiceId, $version), Http::STATUS_CREATED);
    }

    protected function respond(callable $callback, int $successStatus = 200): JSONResponse {
        $response = parent::respond($callback, $successStatus);
        // Codes other controllers of the base class answer with 422.
        $status = match ($response->getData()['error'] ?? null) {
            'invoice_not_found' => Http::STATUS_NOT_FOUND,
            'invoice_not_draft' => Http::STATUS_CONFLICT,
            default => null,
        };
        if ($status !== null) {
            $response->setStatus($status);
        }
        return $response;
    }

    private function pdf(callable $callback): Response {
        try {
            $result = $callback();
        } catch (DomainException $e) {
            return $this->respond(static fn() => throw $e);
        }
        $response = new DataDownloadResponse($result['content'], $result['name'], 'application/pdf');
        $response->addHeader('Cache-Control', 'private, no-store');
        $response->addHeader('X-Content-Type-Options', 'nosniff');
        return $response;
    }
}
