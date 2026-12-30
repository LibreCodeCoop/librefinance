<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Reports\SalesByFieldService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesByField from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesByFieldDetail from ResponseDefinitions
 */
final class SalesByFieldController extends ApiController {
    public function __construct(string $appName, IRequest $request, private SalesByFieldService $sales) {
        parent::__construct($appName, $request);
    }

    /**
     * Sum sales invoices by the value of one of their fields, such as the salesperson
     *
     * @param int $spaceId Workspace identifier
     * @param int $fieldId Active field of sales invoices, of type select, contact, text or boolean
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesByField, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{}>
     *
     * 200: Totals per value and currency; the group without a value comes last
     * 401: Authentication required
     * 403: Capability reports.read, invoice.read or custom_fields.read denied, or module disabled
     * 404: Workspace, module or field not found
     * 422: Invalid date, period, value or cursor, or too many invoices
     * 429: Report budget exhausted, retry in a few seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/sales-by-field')]
    public function index(int $spaceId, int $fieldId, string $from, string $through): JSONResponse {
        return $this->respond(fn(): array => $this->sales->summary($spaceId, $fieldId, $from, $through));
    }

    /**
     * List the invoices behind the totals, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $fieldId Active field of sales invoices, of type select, contact, text or boolean
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @param string $value JSON of one value, null for invoices without a value, empty for all
     * @param int $afterId Cursor: only invoices with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesByFieldDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{}>
     *
     * 200: Page of invoices with what each one adds
     * 401: Authentication required
     * 403: Capability reports.read, invoice.read or custom_fields.read denied, or module disabled
     * 404: Workspace, module or field not found
     * 422: Invalid date, period, value or cursor, or too many invoices
     * 429: Report budget exhausted, retry in a few seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/sales-by-field/detail')]
    public function detail(int $spaceId, int $fieldId, string $from, string $through, string $value = '',
        int $afterId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->sales->detail($spaceId, $fieldId, $from, $through, $value, $afterId));
    }

    /**
     * Read one export page of the invoices behind the totals, 250 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $fieldId Active field of sales invoices, of type select, contact, text or boolean
     * @param string $from Inclusive start date (YYYY-MM-DD)
     * @param string $through Inclusive end date (YYYY-MM-DD)
     * @param string $value JSON of one value, null for invoices without a value, empty for all
     * @param int $afterId Cursor: only invoices with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesByFieldDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{}>
     *
     * 200: Export page of invoices
     * 401: Authentication required
     * 403: Capability reports.export, invoice.read or custom_fields.read denied, or module disabled
     * 404: Workspace, module or field not found
     * 422: Invalid date, period, value or cursor, or too many invoices
     * 429: Report budget exhausted, retry in a few seconds
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/sales-by-field/export')]
    public function export(int $spaceId, int $fieldId, string $from, string $through, string $value = '',
        int $afterId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->sales->detail($spaceId, $fieldId, $from, $through, $value, $afterId,
            250, true));
    }
}
