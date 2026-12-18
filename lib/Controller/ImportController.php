<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\HistoricalRelationshipPreviewService;
use OCA\LibreFinance\Service\ImportService;
use OCA\LibreFinance\Service\NeutralBundleImportService;
use OCA\LibreFinance\Service\SourceInstanceBindingService;
use OCA\LibreFinance\Service\StagedImportService;
use OCA\LibreFinance\Service\StagedSnapshotService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceHistoricalRelationshipPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportApplied from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportPlannedApplied from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportCoverage from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportOpeningBalances from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportMappingPlan from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportReport from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportSourceAccountList from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportSourceList from ResponseDefinitions
 * @psalm-import-type LibreFinanceImportSourcePreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceSourceBinding from ResponseDefinitions
 * @psalm-import-type LibreFinanceNeutralImportReview from ResponseDefinitions
 * @psalm-import-type LibreFinanceNeutralImportPlan from ResponseDefinitions
 * @psalm-import-type LibreFinanceNeutralCurrencyInventory from ResponseDefinitions
 * @psalm-import-type LibreFinanceStagedCurrencyInventory from ResponseDefinitions
 * @psalm-import-type LibreFinanceNeutralEffectsPlan from ResponseDefinitions
 * @psalm-import-type LibreFinanceNeutralEffectsApplied from ResponseDefinitions
 * @psalm-import-type LibreFinanceNeutralAttachmentsPlan from ResponseDefinitions
 * @psalm-import-type LibreFinanceNeutralAttachmentsLinked from ResponseDefinitions
 * @psalm-import-type LibreFinanceStagedEffectsReview from ResponseDefinitions
 * @psalm-import-type LibreFinanceStagedEffectsPlan from ResponseDefinitions
 * @psalm-import-type LibreFinanceStagedEffectsApplied from ResponseDefinitions
 */
final class ImportController extends Controller {
    public function __construct(string $appName, IRequest $request,
        private ImportService $service, private FinanceApi $finance,
        private HistoricalRelationshipPreviewService $relationships,
        private SourceInstanceBindingService $bindings,
        private NeutralBundleImportService $neutral,
        private StagedSnapshotService $captures,
        private StagedImportService $staged) {
        parent::__construct($appName, $request);
    }

    /**
     * List read-only source bank-account snapshots (numbers masked, no postings)
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceCompanyId Identifier of the source company
     * @param string $sourceSystem Identifier of the source system
     * @param int $afterId Cursor: only mappings with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportSourceAccountList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 50 source account snapshots
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid source or cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/source-accounts')]
    public function accounts(int $spaceId, string $sourceCompanyId,
        string $sourceSystem = 'generic', int $afterId = 0): JSONResponse {
        return $this->respond(fn(): array =>
            $this->service->accountSnapshots($spaceId, $sourceCompanyId,
                $sourceSystem, $afterId));
    }

    /**
     * Post the opening balances of the imported bank accounts against an equity account (cash basis)
     *
     * One journal per imported bank account with a non-zero source opening balance, dated on the
     * account's first imported journal. Run it after the history of the source company is applied.
     * An exact repeat only replays.
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceCompanyId Identifier of the source company
     * @param int $equityAccountId Active equity leaf account that balances the openings
     * @param bool $confirmed Explicit confirmation of the ledger write
     * @param string $sourceSystem Identifier of the source system
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportOpeningBalances, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Openings posted, replayed, zero and not posted (with the reason)
     * 401: Authentication required
     * 403: Capability imports.apply or ledger.post denied, or module disabled
     * 404: Workspace or module not found
     * 409: Concurrent change
     * 422: Invalid source, account or missing confirmation
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/source-accounts/opening-balances')]
    public function openingBalances(int $spaceId, string $sourceCompanyId, int $equityAccountId,
        bool $confirmed = false, string $sourceSystem = 'generic'): JSONResponse {
        return $this->respond(fn(): array =>
            $this->service->postOpeningBalances($spaceId, $sourceCompanyId, $sourceSystem, $equityAccountId,
                $confirmed));
    }

    /**
     * Count durable source mappings (read-only, never proves source completeness)
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceCompanyId Identifier of the source company
     * @param string $sourceSystem Identifier of the source system
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportCoverage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Mapping counts per record kind
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid source
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/coverage')]
    public function coverage(int $spaceId, string $sourceCompanyId,
        string $sourceSystem = 'generic'): JSONResponse {
        return $this->respond(fn(): array =>
            $this->service->coverage($spaceId, $sourceCompanyId, $sourceSystem));
    }

    /**
     * Dry-run a source export import (never mutates the database or retains data)
     *
     * @param int $spaceId Workspace identifier
     * @param string $exportJson Source export document as JSON text
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Classification of every record and the preview hash
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid export document
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/preview')]
    public function preview(int $spaceId, string $exportJson): JSONResponse {
        return $this->respond(function () use ($spaceId, $exportJson): array {
            $result = $this->service->preview($spaceId, $exportJson);
            unset($result['_account_map']);
            return $result;
        });
    }

    /**
     * Build a read-only destination mapping plan for supported catalog records (writes nothing)
     *
     * @param int $spaceId Workspace identifier
     * @param string $exportJson Source export document as JSON text
     * @param string $cutoff Optional UTC cutoff date (YYYY-MM-DD)
     * @param int $destinationCompanyId Optional destination company in the workspace (0 for none)
     * @param string $sourceHash Optional expected source content hash
     * @param string $mappingRevision Optional expected destination mapping revision
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportMappingPlan, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Mapping state of every source record
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace, module or destination company not found
     * 409: Source content or destination mapping changed since the expected value
     * 422: Invalid export document, cutoff or binding
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/mapping-plan')]
    public function plan(int $spaceId, string $exportJson, string $cutoff = '',
        int $destinationCompanyId = 0, string $sourceHash = '',
        string $mappingRevision = ''): JSONResponse {
        return $this->respond(fn(): array => $this->service->mappingPlan($spaceId,
            $exportJson, $cutoff, $destinationCompanyId, $sourceHash, $mappingRevision));
    }

    /**
     * Apply a source export import (requires a matching preview hash and confirmation)
     *
     * @param int $spaceId Workspace identifier
     * @param string $exportJson Source export document as JSON text
     * @param string $previewHash SHA-256 hash returned by the preview
     * @param bool $confirmed Deliberate confirmation, must be true
     * @param string $planHash Optional exact mapping plan hash; enables the bounded, plan-bound batch mode
     * @param int $destinationCompanyId Optional destination company bound by the plan (0 for none)
     * @param string $cutoff Optional UTC cutoff date bound by the plan (YYYY-MM-DD)
     * @param int $limit Optional batch size from 1 to 100 (0 selects the default of 25)
     * @param int $offset Zero-based position in the deterministic apply order to resume from
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportApplied, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Counts, per-item results and the next offset
     * 401: Authentication required
     * 403: Capability imports.apply denied or module disabled
     * 404: Workspace, module or destination company not found
     * 409: Import conflict, changed preview, stale mapping or concurrent change
     * 422: Missing confirmation, invalid export document or invalid plan binding
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/import')]
    public function apply(int $spaceId, string $exportJson,
        string $previewHash, bool $confirmed = false, string $planHash = '',
        int $destinationCompanyId = 0, string $cutoff = '', int $limit = 0,
        int $offset = 0): JSONResponse {
        return $this->respond(fn(): array =>
            $this->service->apply($spaceId, $exportJson, $previewHash, $confirmed,
                $planHash, $destinationCompanyId, $cutoff, $limit, $offset));
    }

    /**
     * Report verified source-to-destination identities and relations (read-only)
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceCompanyId Identifier of the source company
     * @param string $sourceSystem Identifier of the source system
     * @param int $afterId Cursor: only mappings with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportReport, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of up to 100 verified identities and the unresolved resources
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid source or cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/import-report')]
    public function report(int $spaceId, string $sourceCompanyId,
        string $sourceSystem = 'generic', int $afterId = 0): JSONResponse {
        return $this->respond(fn(): array => $this->service->importReport($spaceId,
            $sourceCompanyId, $sourceSystem, $afterId));
    }

    /**
     * List migration source providers and formats with status and reason (read-only)
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportSourceList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Registered providers; only the ones with status available are selectable
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/import-sources')]
    public function sources(int $spaceId): JSONResponse {
        return $this->respond(fn(): array =>
            $this->finance->importSources($spaceId, 'librefinance_import'));
    }

    /**
     * Start a bounded read-only preview of an exported bundle through an available provider (no network, credentials or posting)
     *
     * @param int $spaceId Workspace identifier
     * @param string $sourceId Identifier of an available source provider
     * @param string $format Source format supported by the provider
     * @param string $bundleJson Already exported source bundle as JSON text
     * @param int $pageSize Records per page from 1 to 100
     * @param int $maxPages Total page budget for the whole preview (workspaces plus every resource collection) from 1 to 20
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportSourcePreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Bounded inventory of the accessible snapshot; it writes nothing
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace, module or provider not found
     * 409: Provider is unavailable, disabled, incompatible, unauthorized or duplicate
     * 422: Invalid provider, format, limits or bundle
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/import-sources/{sourceId}/preview')]
    public function sourcePreview(int $spaceId, string $sourceId, string $format,
        string $bundleJson, int $pageSize = 50, int $maxPages = 10): JSONResponse {
        return $this->respond(fn(): array => $this->finance->previewImportSource($spaceId,
            'librefinance_import', $sourceId, $format, $bundleJson, $pageSize, $maxPages));
    }

    /**
     * Preview historical payment, allocation, transfer and reconciliation relationships of a neutral bundle (read-only, never posts, pays, reconciles or activates a source)
     *
     * @param int $spaceId Workspace identifier
     * @param string $bundleJson JSON object with the manifest text, the chunk texts by identifier and optional artifacts
     * @param int $limit Items per page from 1 to 100
     * @param int $offset Zero-based position in the deterministic item order
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceHistoricalRelationshipPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Bounded deterministic plan with control totals and per-record evidence
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid bundle, limits or interchange content
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/historical-relationships')]
    public function historicalRelationships(int $spaceId, string $bundleJson,
        int $limit = 50, int $offset = 0): JSONResponse {
        return $this->respond(fn(): array =>
            $this->relationships->preview($spaceId, $bundleJson, $limit, $offset));
    }

    /**
     * Confirm the verified source instance of one source-company namespace (writes only the binding, never records, journals or payments)
     *
     * @param int $spaceId Workspace identifier
     * @param string $bundleJson JSON object with the inspected manifest text, the chunk texts by identifier and optional artifacts
     * @param string $sourceCompanyId Selected source company, which must be declared by the inspected manifest
     * @param string $evidenceDigest SHA-256 of the inspected manifest text, as shown by the inspection
     * @param int $expectedRevision Expected binding revision (0 when the namespace is unbound)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSourceBinding, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Binding confirmed or already confirmed for the same instance
     * 401: Authentication required
     * 403: Capability imports.apply denied or module disabled
     * 404: Workspace or module not found
     * 409: Another instance holds the namespace or the expected revision is stale
     * 422: Invalid bundle, digest or company selection
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/source-bindings')]
    public function confirmSourceBinding(int $spaceId, string $bundleJson, string $sourceCompanyId,
        string $evidenceDigest, int $expectedRevision = 0): JSONResponse {
        return $this->respond(fn(): array => $this->bindings->confirm($spaceId, $bundleJson,
            $sourceCompanyId, $evidenceDigest, $expectedRevision));
    }

    /**
     * Review a verified neutral bundle: coverage, every unavailable or unsupported item and the deterministic batches (read-only, writes nothing)
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $bundleJson JSON object with the manifest text, the chunk texts by identifier and optional artifacts
     * @param string $sourceWorkspaceId Explicitly selected source workspace (company) identifier declared by the manifest: 1 to 64 characters from A-Z a-z 0-9 _ . : - and it must have a verified source binding
     * @param int $diagnosticOffset Offset of the first diagnostic of the page (a page holds at most 2000; while diagnosticsTruncated is true call again with the previous offset plus diagnostics.length, keeping the same bundle and source workspace)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceNeutralImportReview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Coverage review, diagnostics, mapping hash and batch hashes
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 409: The verified source instance of the selected company conflicts with the bundle
     * 422: Invalid bundle, unbound or unknown source workspace
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/neutral-import/review')]
    public function neutralReview(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        int $diagnosticOffset = 0): JSONResponse {
        return $this->respond(fn(): array =>
            $this->neutral->review($spaceId, $bundleJson, $sourceWorkspaceId, $diagnosticOffset));
    }

    /**
     * Inventory the currencies and declared monetary scales observed in a verified neutral bundle and its staged batches (read-only, writes nothing, never converts)
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $bundleJson JSON object with the manifest text, the chunk texts by identifier and optional artifacts
     * @param string $sourceWorkspaceId Explicitly selected source workspace (company) identifier declared by the manifest: 1 to 64 characters from A-Z a-z 0-9 _ . : - and it must have a verified source binding
     * @param int $offset Offset of the first evidence row of the page (a page holds at most 500; while truncated is true call again with nextOffset, keeping the same bundle and source workspace)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceNeutralCurrencyInventory, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Counts by resource, currency and declared scale, classified evidence rows and a stable inventory hash
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 409: The verified source instance of the selected company conflicts with the bundle
     * 422: Invalid bundle, unbound or unknown source workspace
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/neutral-import/currency-inventory')]
    public function currencyInventory(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        int $offset = 0): JSONResponse {
        return $this->respond(fn(): array =>
            $this->neutral->currencyInventory($spaceId, $bundleJson, $sourceWorkspaceId, $offset));
    }

    /**
     * Inventory the currencies and declared scales of ONE bounded page of a verified staged capture resource (read-only, never an aggregate of the capture)
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $captureId Opaque 32-character hexadecimal capture identifier
     * @param string $resource Declared capture resource to inventory (one page of at most 100 records and 1 MiB of record bodies)
     * @param int $after Cursor: only records with a greater capture ordinal (0 for the first page; then the previous nextAfter)
     * @param string $chain Optional capture chain (SHA-256) to pin across pages; a different chain is refused
     * @param bool $retained False for the owner path (imports.read on a sealed or retained capture); true for the retained audit path (audit.read)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStagedCurrencyInventory, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page coverage against the verified resource count, counts by resource, currency, scale and classification, and exact per-record evidence including records without money
     * 401: Authentication required
     * 403: Capability imports.read (owner path) or audit.read (retained path) denied or module disabled
     * 404: Workspace, module or capture not found for this actor and workspace
     * 409: Capture is not sealed, changed or does not match the pinned chain
     * 422: Invalid capture identifier, resource, cursor or chain
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/staged-captures/{captureId}/currency-inventory')]
    public function stagedCurrencyInventory(int $spaceId, string $captureId, string $resource,
        int $after = 0, string $chain = '', bool $retained = false): JSONResponse {
        try {
            return new JSONResponse($this->captures->currencyInventory($spaceId, $captureId, $resource,
                $after, $chain, $retained), 200);
        } catch (DomainException $e) {
            $name = $e->getMessage();
            $status = match ($name) {
                'capture_not_found' => 404,
                'capture_state_conflict', 'capture_content_integrity',
                    'capture_retention_evidence_mismatch' => 409,
                default => NeutralBundleImportService::httpStatus($name),
            };
            return new JSONResponse(['error' => $name], $status);
        }
    }

    /**
     * Build the read-only mapping plan of one neutral-bundle batch through the existing import plan (writes nothing)
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $bundleJson JSON object with the manifest text, the chunk texts by identifier and optional artifacts
     * @param string $sourceWorkspaceId Explicitly selected source workspace (company) identifier: 1 to 64 characters from A-Z a-z 0-9 _ . : - and it must have a verified source binding
     * @param int $batchIndex Zero-based batch of the reviewed mapping
     * @param string $mappingHash Mapping hash returned by the review (empty to skip the check)
     * @param string $cutoff Optional UTC cutoff date (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceNeutralImportPlan, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Plan of the batch bound to the bundle, source workspace, mapping and destination
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 409: The mapping changed since the review or the source binding conflicts
     * 422: Invalid bundle, batch, cutoff or source workspace
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/neutral-import/plan')]
    public function neutralPlan(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        int $batchIndex, string $mappingHash = '', string $cutoff = ''): JSONResponse {
        return $this->respond(fn(): array => $this->neutral->plan($spaceId, $bundleJson,
            $sourceWorkspaceId, $batchIndex, $mappingHash, $cutoff));
    }

    /**
     * Apply one confirmed neutral-bundle batch through the existing plan-bound import (never posts, pays or settles)
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $bundleJson JSON object with the manifest text, the chunk texts by identifier and optional artifacts
     * @param string $sourceWorkspaceId Explicitly selected source workspace (company) identifier: 1 to 64 characters from A-Z a-z 0-9 _ . : - and it must have a verified source binding
     * @param int $batchIndex Zero-based batch of the reviewed mapping
     * @param string $mappingHash Mapping hash returned by the review
     * @param string $planHash Exact plan hash of the batch plan
     * @param bool $confirmed Deliberate confirmation, must be true
     * @param string $cutoff Optional UTC cutoff date bound by the plan (YYYY-MM-DD)
     * @param int $limit Optional step size from 1 to 100 (0 selects the default of 25)
     * @param int $offset Zero-based position in the batch to resume from
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceImportPlannedApplied, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Counts, per-item results, plan hash, offset and the next offset while incomplete
     * 401: Authentication required
     * 403: Capability imports.apply denied or module disabled
     * 404: Workspace or module not found
     * 409: Stale mapping or confirmation, conflict or concurrent change
     * 422: Missing confirmation, invalid bundle, batch or plan binding
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/neutral-import/apply')]
    public function neutralApply(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        int $batchIndex, string $mappingHash, string $planHash, bool $confirmed = false,
        string $cutoff = '', int $limit = 0, int $offset = 0): JSONResponse {
        return $this->respond(fn(): array => $this->neutral->apply($spaceId, $bundleJson,
            $sourceWorkspaceId, $batchIndex, $mappingHash, $planHash, $confirmed,
            $cutoff, $limit, $offset));
    }

    /**
     * Read-only plan of the neutral financial effects: movements, transfer pairs, settlements and reconciliations (writes nothing)
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $bundleJson JSON object with the manifest text, the chunk texts by identifier and optional artifacts
     * @param string $sourceWorkspaceId Explicitly selected source workspace (company) identifier: 1 to 64 characters from A-Z a-z 0-9 _ . : - and it must have a verified source binding
     * @param string $mappingHash Mapping hash returned by the review (empty to skip the check)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceNeutralEffectsPlan, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Effects plan with the effects hash and every unresolved record
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace or module not found
     * 409: The mapping changed since the review or the source binding conflicts
     * 422: Invalid bundle or source workspace
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/neutral-import/effects-plan')]
    public function effectsPlan(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        string $mappingHash = ''): JSONResponse {
        return $this->respond(fn(): array =>
            $this->neutral->effectsPlan($spaceId, $bundleJson, $sourceWorkspaceId, $mappingHash));
    }

    /**
     * Apply the confirmed neutral financial effects bound to the effects hash; an exact replay never repeats an effect
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $bundleJson JSON object with the manifest text, the chunk texts by identifier and optional artifacts
     * @param string $sourceWorkspaceId Explicitly selected source workspace (company) identifier: 1 to 64 characters from A-Z a-z 0-9 _ . : - and it must have a verified source binding
     * @param string $mappingHash Mapping hash returned by the review
     * @param string $effectsHash Effects hash returned by the effects plan
     * @param bool $confirmed Deliberate confirmation, must be true
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceNeutralEffectsApplied, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Per-effect counts, replays and unresolved records
     * 401: Authentication required
     * 403: Capability imports.apply denied or module disabled
     * 404: Workspace or module not found
     * 409: Stale plan, conflict or concurrent change
     * 422: Missing confirmation, invalid bundle or plan binding
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/neutral-import/effects-apply')]
    public function effectsApply(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        string $mappingHash, string $effectsHash, bool $confirmed = false): JSONResponse {
        return $this->respond(fn(): array => $this->neutral->effectsApply($spaceId, $bundleJson,
            $sourceWorkspaceId, $mappingHash, $effectsHash, $confirmed));
    }

    /**
     * Read-only preview of the neutral attachment relationships against the live Nextcloud Files observation (writes nothing)
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $bundleJson JSON object with the manifest text, the chunk texts by identifier and optional artifacts
     * @param string $sourceWorkspaceId Explicitly selected source workspace (company) identifier: 1 to 64 characters from A-Z a-z 0-9 _ . : - and it must have a verified source binding
     * @param list<array{recordId: string, fileId: int, subjectId: string}> $mappings Explicit destination Files node and subject per attachment record (at most 50)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceNeutralAttachmentsPlan, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Per-record status verified, missing, mismatch or unsupported with the preview digest and workspace revision
     * 401: Authentication required
     * 403: Capability imports.read or evidence.link denied or module disabled
     * 404: Workspace or module not found
     * 409: The source binding conflicts
     * 422: Invalid bundle, source workspace or mapping
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/neutral-import/attachments-plan')]
    public function attachmentsPlan(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        array $mappings = []): JSONResponse {
        return $this->respond(fn(): array =>
            $this->neutral->attachmentsPlan($spaceId, $bundleJson, $sourceWorkspaceId, $mappings));
    }

    /**
     * Link only the verified attachments as Nextcloud Files evidence bound to the preview digest and workspace revision; a replay never adds a second link
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $bundleJson JSON object with the manifest text, the chunk texts by identifier and optional artifacts
     * @param string $sourceWorkspaceId Explicitly selected source workspace (company) identifier: 1 to 64 characters from A-Z a-z 0-9 _ . : - and it must have a verified source binding
     * @param list<array{recordId: string, fileId: int, subjectId: string}> $mappings Same explicit mappings as the preview (at most 50)
     * @param string $digest Preview digest returned by the attachments plan
     * @param string $workspaceRevision Workspace revision returned by the attachments plan
     * @param bool $confirmed Deliberate confirmation, must be true
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceNeutralAttachmentsLinked, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Per-record linked or refused result. After the first item commits each item commits on its own, so a later failure is reported per item as refused with its error code, earlier links remain and nothing is compensated; inspect each result before retrying. An active exact replay (same pair, version, hash and origin) reports linked without a second row
     * 401: Authentication required
     * 403: Capability imports.apply, imports.read or evidence.link denied or module disabled
     * 404: Workspace, module or file not found
     * 409: Stale preview digest, workspace revision or file version detected in preflight, or a durable source origin conflict (origin held by another pair, including a revoked binding, or pair bound to another origin) before anything was written; nothing was linked. Refreshing a preview does not resolve a durable origin conflict
     * 422: Missing confirmation, invalid bundle, mapping or binding, or no verified attachment
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/neutral-import/attachments-link')]
    public function attachmentsLink(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        string $digest, string $workspaceRevision, array $mappings = [], bool $confirmed = false): JSONResponse {
        return $this->respond(fn(): array => $this->neutral->attachmentsLink($spaceId, $bundleJson,
            $sourceWorkspaceId, $mappings, $digest, $workspaceRevision, $confirmed));
    }

    /**
     * Review one bounded page of staged financial effects of a retained or sealed capture (read-only, writes nothing, posts nothing)
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $captureId Opaque 32-character hexadecimal capture identifier, known to the operator (retained captures are not listed here)
     * @param string $resource Capture resource to review: movements or transfer_legs
     * @param int $after Cursor: only records with a greater capture ordinal (0 for the first page; then the previous nextAfter)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStagedEffectsReview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Server-recomputed page with mapping hash, effects, unresolved records and counts
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace, module or capture not found for this actor and workspace
     * 409: Capture changed or source binding conflicts
     * 422: Invalid capture identifier, resource or cursor, or source binding missing
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/staged-captures/{captureId}/effects-review')]
    public function stagedEffectsReview(int $spaceId, string $captureId, string $resource,
        int $after = 0): JSONResponse {
        return $this->respondStaged(fn(): array =>
            $this->staged->effectsReview($spaceId, $captureId, $resource, $after));
    }

    /**
     * Read-only plan of one staged effects page bound to the server-recomputed mapping hash (writes nothing)
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $captureId Opaque 32-character hexadecimal capture identifier
     * @param string $resource Capture resource to plan: movements or transfer_legs
     * @param int $after Cursor of the reviewed page
     * @param string $mappingHash Mapping hash returned by the review (64 lowercase hexadecimal characters)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStagedEffectsPlan, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page review plus the effects hash required to apply
     * 401: Authentication required
     * 403: Capability imports.read denied or module disabled
     * 404: Workspace, module or capture not found for this actor and workspace
     * 409: The mapping changed since the review or the source binding conflicts
     * 422: Invalid capture, resource, cursor or mapping hash, or page without effects
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/staged-captures/{captureId}/effects-plan')]
    public function stagedEffectsPlan(int $spaceId, string $captureId, string $resource,
        int $after, string $mappingHash): JSONResponse {
        return $this->respondStaged(fn(): array =>
            $this->staged->effectsPlan($spaceId, $captureId, $resource, $after, $mappingHash));
    }

    /**
     * Apply one confirmed staged effects page of a retained capture; stores pending bank evidence, never posts the ledger or settles, and an exact replay repeats nothing
     *
     * @param int $spaceId Destination workspace identifier
     * @param string $captureId Opaque 32-character hexadecimal capture identifier
     * @param string $resource Capture resource to apply: movements or transfer_legs
     * @param int $after Cursor of the reviewed page
     * @param string $mappingHash Mapping hash returned by the review
     * @param string $effectsHash Effects hash returned by the plan
     * @param bool $confirmed Deliberate confirmation, must be true
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceStagedEffectsApplied, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page review, per-effect counts and unresolved records
     * 401: Authentication required
     * 403: Capability imports.apply denied or module disabled
     * 404: Workspace, module or capture not found for this actor and workspace
     * 409: Stale mapping or effects hash, capture not retained, conflict or concurrent change
     * 422: Missing confirmation or invalid capture, resource, cursor or plan binding
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/staged-captures/{captureId}/effects-apply')]
    public function stagedEffectsApply(int $spaceId, string $captureId, string $resource,
        int $after, string $mappingHash, string $effectsHash, bool $confirmed = false): JSONResponse {
        return $this->respondStaged(fn(): array => $this->staged->effectsApply($spaceId, $captureId,
            $resource, $after, $mappingHash, $effectsHash, $confirmed));
    }

    private function respondStaged(callable $work): JSONResponse {
        try {
            return new JSONResponse($work(), 200);
        } catch (DomainException $e) {
            $name = $e->getMessage();
            $status = match ($name) {
                'capture_not_found' => 404,
                'capture_state_conflict', 'capture_content_integrity', 'capture_retention_evidence_mismatch',
                    'capture_retention_required' => 409,
                default => NeutralBundleImportService::httpStatus($name),
            };
            return new JSONResponse(['error' => $name], $status);
        }
    }

    private function respond(callable $work): JSONResponse {
        try {
            return new JSONResponse($work(), 200);
        } catch (DomainException $e) {
            $name = $e->getMessage();
            return new JSONResponse(['error' => $name], NeutralBundleImportService::httpStatus($name));
        }
    }
}
