<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Sales\DailySalesService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesClosingInput from ResponseDefinitions
 * @psalm-import-type LibreFinanceSalesReceipt from ResponseDefinitions
 */
final class SalesIntakeController extends ApiController {
    public function __construct(string $appName, IRequest $request, private DailySalesService $sales) {
        parent::__construct($appName, $request);
    }

    /**
     * Send the daily sales of one store with its own credential
     *
     * The credential goes in the header X-LibreFinance-Sales-Token. It only sends closings of its store and reads nothing.
     *
     * @param LibreFinanceSalesClosingInput $closing Closing in the format librefinance.daily-sales.v1
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSalesReceipt, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Closing received, or already received before with the same content
     * 401: Unknown or revoked credential
     * 409: Another content was already received with this revision, or a later revision exists
     * 422: Invalid closing or totals that do not add up
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[PublicPage]
    #[NoCSRFRequired]
    #[AnonRateLimit(limit: 120, period: 60)]
    #[UserRateLimit(limit: 120, period: 60)]
    #[BruteForceProtection(action: 'librefinance_sales_token')]
    #[FrontpageRoute(verb: 'POST', url: '/api/sales/closings')]
    public function submit(array $closing): JSONResponse {
        $response = $this->respond(fn(): array => $this->sales->receiveFromSystem(
            $this->request->getHeader('x-librefinance-sales-token'), $closing));
        if ($response->getStatus() === Http::STATUS_UNAUTHORIZED) {
            $response->throttle();
        }
        return $response;
    }
}
