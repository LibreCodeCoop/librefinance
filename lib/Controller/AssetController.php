<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Assets\AssetService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Fixed asset register and its depreciation.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceAssetList from ResponseDefinitions
 * @psalm-import-type LibreFinanceAssetDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceAssetDepreciation from ResponseDefinitions
 * @psalm-import-type LibreFinanceAssetReconciliation from ResponseDefinitions
 */
final class AssetController extends ApiController {
    private const STATUS = ['asset_not_found' => 404, 'category_not_found' => 404, 'account_not_found' => 404,
        'asset_not_active' => 409, 'asset_not_ended' => 409, 'asset_has_depreciation' => 409, 'asset_preview_changed' => 409,
        'asset_nothing_to_depreciate' => 409, 'asset_not_newest_month' => 409, 'asset_depreciation_pending' => 409,
        'asset_depreciation_ahead' => 409, 'concurrent_change' => 409, 'idempotency_conflict' => 409, 'asset_reference_in_use' => 409,
        'fiscal_period_closed' => 409, 'account_reference_busy' => 409];

    public function __construct(string $appName, IRequest $request, private AssetService $assets) {
        parent::__construct($appName, $request);
    }

    private function run(callable $callback, int $status = 200): JSONResponse {
        $response = $this->respond($callback, $status);
        $code = $response->getStatus() === 422 ? (string)($response->getData()['error'] ?? '') : '';
        return isset(self::STATUS[$code]) ? new JSONResponse($response->getData(), self::STATUS[$code]) : $response;
    }

    /**
     * Fixed assets of the workspace
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAssetList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Assets with accumulated depreciation and book value
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/assets')]
    public function index(int $spaceId): JSONResponse {
        return $this->run(fn() => $this->assets->list($spaceId));
    }

    /**
     * Register a fixed asset
     *
     * @param int $spaceId Workspace identifier
     * @param string $name Name, 1 to 160 characters
     * @param int $costMinor Cost in minor units
     * @param int $lifeMonths Useful life in months, 1 to 1200
     * @param string $acquiredOn Date of acquisition (Y-m-d)
     * @param string $inServiceOn Date it entered service (Y-m-d); its month is the first one depreciated
     * @param int $assetAccountId Asset account of the cost
     * @param int $accumulatedAccountId Asset account of the accumulated depreciation
     * @param int $categoryId Expense category of the depreciation
     * @param string $operationKey Idempotency key, 12 to 64 characters
     * @param int $residualMinor Residual value, which is not depreciated
     * @param string $reference Tag or serial number, unique in the workspace
     * @param string $location Where it is
     * @param string $responsible Who answers for it
     * @param int $openingMinor Depreciation recorded before this register
     * @param int $openingMonths Months of useful life already used before this register
     * @param int $fundingAccountId Account credited for the cost, posted now; 0 when the ledger already has it
     * @param string $postOn Date of that entry (Y-m-d); empty for the date of acquisition
     * @param string $condition new, good, fair, poor or unusable; empty when unknown
     * @param string $situation in_use, stored, lent, maintenance or missing; empty when unknown
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceAssetDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Asset; a retry returns the first one
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace, account or category not found
     * 409: The key belongs to another request, the tag to another asset, or the period is closed
     * 422: Invalid value or account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/assets')]
    public function create(int $spaceId, string $name, int $costMinor, int $lifeMonths, string $acquiredOn, string $inServiceOn,
        int $assetAccountId, int $accumulatedAccountId, int $categoryId, string $operationKey, int $residualMinor = 0,
        string $reference = '', string $location = '', string $responsible = '', int $openingMinor = 0, int $openingMonths = 0,
        int $fundingAccountId = 0, string $postOn = '', string $condition = '', string $situation = ''): JSONResponse {
        return $this->run(fn() => $this->assets->register($spaceId, ['name' => $name, 'costMinor' => $costMinor,
            'lifeMonths' => $lifeMonths, 'acquiredOn' => $acquiredOn, 'inServiceOn' => $inServiceOn, 'assetAccountId' => $assetAccountId,
            'accumulatedAccountId' => $accumulatedAccountId, 'categoryId' => $categoryId, 'residualMinor' => $residualMinor,
            'reference' => $reference, 'location' => $location, 'responsible' => $responsible, 'openingMinor' => $openingMinor,
            'openingMonths' => $openingMonths, 'fundingAccountId' => $fundingAccountId, 'postOn' => $postOn,
            'condition' => $condition, 'situation' => $situation], $operationKey), 201);
    }

    /**
     * One fixed asset with its history
     *
     * @param int $spaceId Workspace identifier
     * @param int $assetId Asset identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAssetDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Asset
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace or asset not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/assets/{assetId}')]
    public function show(int $spaceId, int $assetId): JSONResponse {
        return $this->run(fn() => $this->assets->show($spaceId, $assetId));
    }

    /**
     * Change the description of an asset or move it to another place or person
     *
     * @param int $spaceId Workspace identifier
     * @param int $assetId Asset identifier
     * @param int $expectedRevision Revision last read
     * @param string $name Name
     * @param string $movedOn Date of the change (Y-m-d)
     * @param string $reference Tag or serial number, unique in the workspace
     * @param string $location Where it is now
     * @param string $responsible Who answers for it now
     * @param string $note Note kept in the history
     * @param ?string $condition new, good, fair, poor or unusable; empty when unknown, absent to keep it
     * @param ?string $situation in_use, stored, lent, maintenance or missing; empty when unknown, absent to keep it
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAssetDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Asset; what changed, before and after, stays in its history
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace or asset not found
     * 409: The asset ended or changed meanwhile, or the tag belongs to another asset
     * 422: Invalid value
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/assets/{assetId}')]
    public function update(int $spaceId, int $assetId, int $expectedRevision, string $name, string $movedOn, string $reference = '',
        string $location = '', string $responsible = '', string $note = '', ?string $condition = null, ?string $situation = null): JSONResponse {
        return $this->run(fn() => $this->assets->transfer($spaceId, $assetId, $expectedRevision, $name, $reference, $location,
            $responsible, $movedOn, $note, $condition, $situation));
    }

    /**
     * Remove an asset registered by mistake
     *
     * @param int $spaceId Workspace identifier
     * @param int $assetId Asset identifier
     * @param int $expectedRevision Revision last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAssetDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Asset removed; its entry was reversed and the history stays
     * 401: Authentication required
     * 403: Capability ledger.reverse denied
     * 404: Workspace or asset not found
     * 409: It has depreciation, ended or changed meanwhile
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/assets/{assetId}')]
    public function destroy(int $spaceId, int $assetId, int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->assets->remove($spaceId, $assetId, $expectedRevision));
    }

    /**
     * End an asset by write-off or sale
     *
     * @param int $spaceId Workspace identifier
     * @param int $assetId Asset identifier
     * @param int $expectedRevision Revision last read
     * @param string $kind write_off or sale
     * @param string $endedOn Date (Y-m-d); its month is not depreciated
     * @param int $proceedsMinor What the sale brought, in minor units
     * @param int $proceedsAccountId Account debited for the sale
     * @param int $categoryId Category of the gain (income) or loss (expense); 0 when there is none
     * @param string $note Reason
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAssetDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Asset ended
     * 401: Authentication required
     * 403: Capability ledger.reverse denied
     * 404: Workspace, asset, account or category not found
     * 409: Depreciation is missing or ahead, the period is closed, or the asset changed meanwhile
     * 422: Invalid value, account or category
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/assets/{assetId}/disposal')]
    public function dispose(int $spaceId, int $assetId, int $expectedRevision, string $kind, string $endedOn, int $proceedsMinor = 0,
        int $proceedsAccountId = 0, int $categoryId = 0, string $note = ''): JSONResponse {
        return $this->run(fn() => $this->assets->dispose($spaceId, $assetId, $expectedRevision, $kind, $endedOn, $proceedsMinor,
            $proceedsAccountId, $categoryId, $note));
    }

    /**
     * Undo the end of an asset by reversal
     *
     * @param int $spaceId Workspace identifier
     * @param int $assetId Asset identifier
     * @param int $expectedRevision Revision last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAssetDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Asset in use again
     * 401: Authentication required
     * 403: Capability ledger.reverse denied
     * 404: Workspace or asset not found
     * 409: It did not end, changed meanwhile or the current period is closed
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/assets/{assetId}/disposal/undo')]
    public function undoDisposal(int $spaceId, int $assetId, int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->assets->undoDisposal($spaceId, $assetId, $expectedRevision));
    }

    /**
     * Depreciation that is still missing through a month
     *
     * @param int $spaceId Workspace identifier
     * @param string $through Month (Y-m), at most the current one
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAssetDepreciation, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: What approving would post, with the hash to approve it
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found
     * 422: Invalid or future month
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/asset-depreciation')]
    public function preview(int $spaceId, string $through): JSONResponse {
        return $this->run(fn() => $this->assets->preview($spaceId, $through));
    }

    /**
     * Approve and post the depreciation that was previewed
     *
     * @param int $spaceId Workspace identifier
     * @param string $through Month of the preview (Y-m)
     * @param string $previewHash Hash of the preview
     * @return JSONResponse<Http::STATUS_OK, array{through: string, entries: int, totalMinor: int}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Posted, one entry per month, category and account
     * 401: Authentication required
     * 403: Capability ledger.reverse denied
     * 404: Workspace not found
     * 409: The preview changed, was already posted, or a period is closed
     * 422: Invalid month, account or category
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/asset-depreciation')]
    public function approve(int $spaceId, string $through, string $previewHash): JSONResponse {
        return $this->run(fn() => $this->assets->approve($spaceId, $through, $previewHash));
    }

    /**
     * Undo the newest month of depreciation by reversal
     *
     * @param int $spaceId Workspace identifier
     * @param string $month Month (Y-m); must be the newest one posted
     * @return JSONResponse<Http::STATUS_OK, array{month: string, assets: int, totalMinor: int}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Undone
     * 401: Authentication required
     * 403: Capability ledger.reverse denied
     * 404: Workspace not found
     * 409: It is not the newest month, one of its assets ended, or the current period is closed
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/asset-depreciation/undo')]
    public function undoMonth(int $spaceId, string $month): JSONResponse {
        return $this->run(fn() => $this->assets->undoMonth($spaceId, $month));
    }

    /**
     * The register compared with the ledger, by account
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceAssetReconciliation, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Balances and differences
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/asset-reconciliation')]
    public function reconciliation(int $spaceId): JSONResponse {
        return $this->run(fn() => $this->assets->reconciliation($spaceId));
    }
}
