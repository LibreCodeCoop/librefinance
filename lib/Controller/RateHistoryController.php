<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\RateHistoryService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceExchangeRateList from ResponseDefinitions
 * @psalm-import-type LibreFinanceExchangeRatePreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceExchangeRateRecorded from ResponseDefinitions
 */
final class RateHistoryController extends ApiController {
    public function __construct(string $appName, IRequest $request, private RateHistoryService $rates) {
        parent::__construct($appName, $request);
    }

    /**
     * List exchange-rate evidence of a workspace
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only rates with a greater identifier
     * @param ?string $sourceCurrency Source currency code of an optional selection
     * @param ?string $targetCurrency Target currency code of an optional selection
     * @param ?string $asOf Inclusive effective date (YYYY-MM-DD) of an optional selection
     * @param ?string $sourceType Rate source type, manual or imported
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceExchangeRateList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 50 rates
     * 401: Authentication required
     * 403: Capability currency.rates.read denied
     * 404: Workspace not found
     * 409: State conflict
     * 422: Invalid cursor or selection
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/exchange-rates')]
    public function index(int $spaceId, int $afterId = 0, ?string $sourceCurrency = null,
        ?string $targetCurrency = null, ?string $asOf = null, ?string $sourceType = null): JSONResponse {
        return $this->respond(fn() => $this->rates->list($spaceId, $afterId,
            $sourceCurrency, $targetCurrency, $asOf, $sourceType));
    }

    /**
     * Preview a conversion using one stored rate snapshot (no posting is created)
     *
     * @param int $spaceId Workspace identifier
     * @param int $rateId Stored exchange-rate identifier
     * @param ?string $sourceMinor Source amount in minor units, as an exact decimal string
     * @param ?string $sourceCurrency Source currency code of an optional selection
     * @param ?string $targetCurrency Target currency code of an optional selection
     * @param ?string $asOf Inclusive effective date (YYYY-MM-DD) of an optional selection
     * @param ?string $sourceType Rate source type, manual or imported
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceExchangeRatePreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Exact conversion of the stored snapshot
     * 401: Authentication required
     * 403: Capability currency.rates.read denied
     * 404: Workspace or exchange rate not found
     * 409: State conflict
     * 422: Invalid amount or selection
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/exchange-rates/{rateId}/preview')]
    public function preview(int $spaceId, int $rateId, mixed $sourceMinor = null,
        ?string $sourceCurrency = null, ?string $targetCurrency = null,
        ?string $asOf = null, ?string $sourceType = null): JSONResponse {
        return $this->respond(fn() => $this->rates->preview($spaceId, $rateId, $sourceMinor,
            $sourceCurrency, $targetCurrency, $asOf, $sourceType));
    }

    /**
     * Record an immutable exchange-rate quote (idempotent replay returns the stored quote)
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceCurrency Source currency code
     * @param string $targetCurrency Target currency code
     * @param string $rate Exact decimal rate as a string
     * @param string $effectiveOn Effective date (YYYY-MM-DD)
     * @param string $sourceType Rate source type, manual or imported
     * @param string $sourceRef Source reference
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceExchangeRateRecorded, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Recorded or replayed quote
     * 401: Authentication required
     * 403: Capability currency.rates.manage denied
     * 404: Workspace not found
     * 409: State conflict
     * 422: Invalid quote
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/exchange-rates')]
    public function record(int $spaceId, string $sourceCurrency, string $targetCurrency,
        mixed $rate, string $effectiveOn, string $sourceType, string $sourceRef): JSONResponse {
        return $this->respond(fn() => $this->rates->record($spaceId, $sourceCurrency,
            $targetCurrency, $rate, $effectiveOn, $sourceType, $sourceRef));
    }
}
