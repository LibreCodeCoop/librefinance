<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\FileLayoutService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Where a workspace writes receipts, supplier documents and NFS-e files in Nextcloud: per kind, a path
 * template with placeholders and a root folder.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceFileLayouts from ResponseDefinitions
 * @psalm-import-type LibreFinanceFilePathPreview from ResponseDefinitions
 */
final class FileLayoutController extends ApiController {
    public function __construct(string $appName, IRequest $request, private FileLayoutService $layouts) {
        parent::__construct($appName, $request);
    }

    /**
     * List the file layouts of a workspace
     *
     * Every kind (receipt, supplier_document, nfse, portal_upload, sales_invoice) is listed; a kind never saved shows its default template.
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFileLayouts, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Template and root folder per kind
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/file-layouts')]
    public function index(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->layouts->settings($spaceId));
    }

    /**
     * Save the path template and optionally the root folder of one file kind
     *
     * Each "/" of the template makes a folder and the last segment is the file name (the extension is the
     * file's own). Placeholders: {year} {yy} {month} {month_name} {month_short} {day} {yyyymm} {yyyymmdd}
     * {number} {document_number} {description} {category} {contact} {contact_tax_id} {bank_account} {kind}
     * {space} {cnpj} {nfse_number} {chave_acesso} {rps_number} {customer_name} {customer_tax_id}, with
     * {name:N} (pad digits or cut text to N) and {name?default}. The root folder must be a folder the
     * caller can create files in. A change applies to files written afterwards only.
     *
     * @param int $spaceId Workspace identifier
     * @param string $kind receipt, supplier_document, nfse, portal_upload or sales_invoice
     * @param string $template Path template, at most 255 characters
     * @param int|null $rootFileId Nextcloud file id of the root folder; null keeps the current one
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFileLayouts, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved; every kind is returned
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace not found
     * 422: Invalid kind, template, placeholder or root folder
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/file-layouts/{kind}')]
    public function update(int $spaceId, string $kind, string $template, ?int $rootFileId = null): JSONResponse {
        return $this->respond(fn() => $this->layouts->configure($spaceId, $kind, $template, $rootFileId));
    }

    /**
     * Preview the path a file of one kind would get
     *
     * Nothing is written. Without values, synthetic example values are used.
     *
     * @param int $spaceId Workspace identifier
     * @param string $kind receipt, supplier_document, nfse, portal_upload or sales_invoice
     * @param string|null $template Template to try; null uses the saved one
     * @param array<string, string|null> $values Placeholder values by name, and date (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceFilePathPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Rendered folders and file name
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found
     * 422: Invalid kind, template, values or date, or an empty file name
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/file-layouts/{kind}/preview')]
    public function preview(int $spaceId, string $kind, ?string $template = null, array $values = []): JSONResponse {
        return $this->respond(fn() => $this->layouts->preview($spaceId, $kind, $template, $values));
    }
}
