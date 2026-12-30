<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Projects\DocumentSplitService;
use OCA\LibreFinance\Domain\Projects\ProjectMarginService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Documents divided among the values of a dimension, such as projects, and the margin of each value.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceDocumentSplit from ResponseDefinitions
 * @psalm-import-type LibreFinanceProjectMargins from ResponseDefinitions
 */
final class ProjectMarginController extends ApiController {
    private const STATUS = ['invoice_not_found' => 404, 'dimension_definition_not_found' => 404, 'dimension_value_not_found' => 404,
        'invoice_not_issued' => 409, 'invoice_concurrent_change' => 409, 'dimension_definition_archived' => 409,
        'dimension_value_archived' => 409, 'dimension_value_not_effective' => 409, 'dimension_stale_revision' => 409,
        'ledger_report_changed' => 409, 'ledger_report_busy' => 429, 'ledger_report_budget_exceeded' => 429];

    public function __construct(string $appName, IRequest $request, private DocumentSplitService $splits,
        private ProjectMarginService $projects) {
        parent::__construct($appName, $request);
    }

    private function run(callable $callback): JSONResponse {
        $response = $this->respond($callback);
        $code = $response->getStatus() === 422 ? (string)($response->getData()['error'] ?? '') : '';
        return isset(self::STATUS[$code]) ? new JSONResponse($response->getData(), self::STATUS[$code]) : $response;
    }

    /**
     * How a document is divided among projects and other dimension values
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDocumentSplit, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Division of the document; a dimension without parts is unassigned
     * 401: Authentication required
     * 403: Capability invoice.read denied
     * 404: Workspace or document not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/split')]
    public function show(int $spaceId, int $invoiceId): JSONResponse {
        return $this->run(fn() => $this->splits->show($spaceId, $invoiceId));
    }

    /**
     * Divide an issued document among values of one dimension
     *
     * @param int $spaceId Workspace identifier
     * @param int $invoiceId Document identifier
     * @param int $definitionId Dimension
     * @param int $expectedVersion Version of the document last read
     * @param list<array{valueId: int, amountMinor: int}> $parts Amounts in minor units that add up to the total of the document; empty to leave it unassigned
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceDocumentSplit, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Division as saved
     * 401: Authentication required
     * 403: Capability invoice.manage denied
     * 404: Workspace, document, dimension or value not found
     * 409: The document is not issued, changed meanwhile, or a value cannot be used on its date
     * 422: Invalid part, or the parts do not add up to the total
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/invoices/{invoiceId}/split')]
    public function replace(int $spaceId, int $invoiceId, int $definitionId, int $expectedVersion, array $parts = []): JSONResponse {
        return $this->run(fn() => $this->splits->replace($spaceId, $invoiceId, $definitionId, array_values($parts), $expectedVersion));
    }

    /**
     * Invoiced, received, revenue, expense and margin by project or other dimension value
     *
     * @param int $spaceId Workspace identifier
     * @param int $definitionId Dimension
     * @param string $from First day (Y-m-d)
     * @param string $through Last day (Y-m-d)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceProjectMargins, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS, LibreFinanceError, array{}>
     *
     * 200: Amounts by value, unassigned and total; expense and margin are null where no cost was recorded
     * 401: Authentication required
     * 403: Capability reports.read denied
     * 404: Workspace or dimension not found
     * 409: The ledger changed during the report
     * 422: Invalid period, or too much to read
     * 429: Too many reports at once
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/margins')]
    public function margins(int $spaceId, int $definitionId, string $from, string $through): JSONResponse {
        return $this->run(fn() => $this->projects->margins($spaceId, $definitionId, $from, $through));
    }
}
