<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\Domain\Purchasing\SupplierInvoiceService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Electronic invoices received from suppliers, read from their XML.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSupplierInvoiceDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceSupplierInvoiceImport from ResponseDefinitions
 * @psalm-import-type LibreFinanceSupplierInvoiceList from ResponseDefinitions
 */
final class SupplierInvoiceController extends ApiController {
    /** Codes of this domain the shared mapping does not know. */
    private const STATUS = [
        'supplier_invoice_not_found' => Http::STATUS_NOT_FOUND,
        'supplier_invoice_cancelled' => Http::STATUS_CONFLICT,
        'supplier_invoice_billed' => Http::STATUS_CONFLICT,
        'invoice_number_conflict' => Http::STATUS_CONFLICT,
    ];

    public function __construct(string $appName, IRequest $request, private SupplierInvoiceService $received) {
        parent::__construct($appName, $request);
    }

    /**
     * List the received invoices, newest first, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $beforeId Cursor: only invoices with a smaller identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSupplierInvoiceList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Received invoices
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/supplier-invoices')]
    public function index(int $spaceId, int $beforeId = 0): JSONResponse {
        return $this->answer(fn () => $this->received->list($spaceId, $beforeId));
    }

    /**
     * Import the XML of an invoice, or of its cancellation. It creates no bill
     *
     * The multipart field "file" carries the XML, up to 2 MB. An invoice already imported is returned, never repeated.
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSupplierInvoiceImport, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The invoice, and whether it was imported, already there or cancelled by this file
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace not found, or cancellation of an invoice that was not imported
     * 422: Not an authorized invoice this app reads
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/supplier-invoices')]
    public function import(int $spaceId): JSONResponse {
        return $this->answer(fn () => $this->received->import($spaceId, $this->file()));
    }

    /**
     * One received invoice, with its items and the lines its draft bill would have
     *
     * @param int $spaceId Workspace identifier
     * @param int $receivedId Received invoice identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSupplierInvoiceDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: The invoice
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or invoice not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/supplier-invoices/{receivedId}')]
    public function show(int $spaceId, int $receivedId): JSONResponse {
        return $this->answer(fn () => $this->received->detail($spaceId, $receivedId));
    }

    /**
     * Download the original XML, exactly as it was sent
     *
     * @param int $spaceId Workspace identifier
     * @param int $receivedId Received invoice identifier
     * @return DataDownloadResponse<Http::STATUS_OK, 'application/octet-stream', array{Cache-Control: string, Content-Disposition: string, X-Content-Type-Options: string}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: The file
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or invoice not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/supplier-invoices/{receivedId}/original')]
    public function original(int $spaceId, int $receivedId): DataDownloadResponse|JSONResponse {
        $file = null;
        $answer = $this->answer(function () use (&$file, $spaceId, $receivedId): array {
            $file = $this->received->original($spaceId, $receivedId);
            return [];
        });
        if ($file === null) {
            return $answer;
        }
        $response = new DataDownloadResponse($file['content'], $file['name'], 'application/octet-stream');
        $response->addHeader('Cache-Control', 'private, no-store');
        $response->addHeader('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    /**
     * Create the draft bill of a received invoice. It becomes a payable only when someone issues it
     *
     * @param int $spaceId Workspace identifier
     * @param int $receivedId Received invoice identifier
     * @param int $contactId Supplier
     * @param string $number Number of the bill
     * @param string $dueOn Due day (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceSupplierInvoiceDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The invoice with its draft bill
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, invoice or supplier not found
     * 409: Cancelled invoice, it already has a bill, or the number is taken
     * 422: Invalid number or date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/supplier-invoices/{receivedId}/bill')]
    public function bill(int $spaceId, int $receivedId, int $contactId = 0, string $number = '', string $dueOn = ''): JSONResponse {
        return $this->answer(fn () => $this->received->bill($spaceId, $receivedId, $contactId, $number, $dueOn), Http::STATUS_CREATED);
    }

    private function file(): string {
        $upload = $this->request->getUploadedFile('file');
        $error = is_array($upload) && !is_array($upload['error'] ?? null) ? (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new DomainException('supplier_invoice_too_large');
        }
        if ($error !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
            throw new DomainException('file_required');
        }
        $content = file_get_contents($upload['tmp_name']);
        return $content === false ? throw new DomainException('file_required') : $content;
    }

    private function answer(callable $callback, int $successStatus = Http::STATUS_OK): JSONResponse {
        $response = $this->respond($callback, $successStatus);
        $data = $response->getData();
        $status = is_array($data) && is_string($data['error'] ?? null) ? (self::STATUS[$data['error']] ?? null) : null;
        if ($status !== null) {
            $response->setStatus($status);
        }
        return $response;
    }
}
