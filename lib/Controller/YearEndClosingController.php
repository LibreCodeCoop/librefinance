<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\YearEndClosingService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Year-end result closing of a prepared fiscal year: preview and confirm.
 * Needs ledger.post and accounts.read.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceYearEndClosingPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceYearEndClosingResult from ResponseDefinitions
 */
final class YearEndClosingController extends ApiController {
    private const STATUS = [
        'fiscal_year_not_found' => 404,
        'fiscal_year_not_prepared' => 409,
    ];

    public function __construct(string $appName, IRequest $request, private YearEndClosingService $closing) {
        parent::__construct($appName, $request);
    }

    private function run(callable $callback, int $status = 200): JSONResponse {
        $response = $this->respond($callback, $status);
        $data = $response->getData();
        if ($response->getStatus() === 422 && is_array($data) && isset(self::STATUS[(string)($data['error'] ?? '')])) {
            return new JSONResponse($data, self::STATUS[(string)$data['error']]);
        }
        return $response;
    }

    /**
     * Preview the year-end result closing; nothing is written
     *
     * @param int $spaceId Workspace identifier
     * @param int $yearId Fiscal year identifier (must be ready for closure)
     * @param int $remainderAccountId Equity leaf account that receives the result (or what the rules leave)
     * @param list<array{accountId: int, basisPoints: int}> $rules Up to 10 allocation rules of a surplus to other equity accounts, in basis points (10000 = 100%)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceYearEndClosingPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Closing plan with its preview hash
     * 401: Authentication required
     * 403: Capability ledger.post or accounts.read denied
     * 404: Workspace, fiscal year or account not found
     * 409: Fiscal year not ready for closure
     * 422: Invalid rule or account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/fiscal-years/{yearId}/closing/preview')]
    public function preview(int $spaceId, int $yearId, int $remainderAccountId = 0, array $rules = []): JSONResponse {
        return $this->run(fn () => $this->closing->preview($spaceId, $yearId, $remainderAccountId, $rules));
    }

    /**
     * Post exactly the previewed year-end closing step
     *
     * @param int $spaceId Workspace identifier
     * @param int $yearId Fiscal year identifier
     * @param int $remainderAccountId Same remainder account as the preview
     * @param list<array{accountId: int, basisPoints: int}> $rules Same rules as the preview
     * @param string $previewHash Hash returned by the preview
     * @param bool|null $confirmed Must be the JSON literal true
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceYearEndClosingResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Closing journal posted, or the same step replayed (replayed true)
     * 401: Authentication required
     * 403: Capability ledger.post or accounts.read denied
     * 404: Workspace, fiscal year or account not found
     * 409: Fiscal year not ready for closure or the closing date is in a closed period
     * 422: Stale preview, nothing to close, unresolved accounts, blocking items (closing_blocked) or confirmation missing
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/fiscal-years/{yearId}/closing/confirm')]
    public function confirm(int $spaceId, int $yearId, int $remainderAccountId = 0, array $rules = [],
        string $previewHash = '', ?bool $confirmed = null): JSONResponse {
        // Only the JSON literal true confirms; "1", "true" or 1 do not.
        $raw = $this->request->getParams()['confirmed'] ?? false;
        return $this->run(fn () => $this->closing->confirm($spaceId, $yearId, $remainderAccountId, $rules, $previewHash, $raw === true), 201);
    }
}
