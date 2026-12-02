<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\CompanyService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCustomValues from ResponseDefinitions
 * @psalm-import-type LibreFinanceCompanyList from ResponseDefinitions
 * @psalm-import-type LibreFinanceCompanyCreated from ResponseDefinitions
 * @psalm-import-type LibreFinanceCompanyUpdated from ResponseDefinitions
 */
final class CompanyController extends ApiController {
    public function __construct(string $appName, IRequest $request, private CompanyService $companies) {
        parent::__construct($appName, $request);
    }

    /**
     * List the legal companies of a workspace, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only companies with a greater identifier
     * @param string $search Optional legal-name substring, up to 120 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCompanyList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of companies
     * 401: Authentication required
     * 403: Capability companies.read denied
     * 404: Workspace not found
     * 422: Invalid cursor or search
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/companies')]
    public function index(int $spaceId, int $afterId = 0, string $search = ''): JSONResponse {
        return $this->respond(fn(): array => $this->companies->list($spaceId, $afterId, $search));
    }

    /**
     * Create a legal company
     *
     * @param int $spaceId Workspace identifier
     * @param string $legalName Legal name, 1 to 180 characters
     * @param string $country ISO 3166-1 alpha-2 country code
     * @param ?string $taxId Tax identifier; 14 alphanumeric characters for BR
     * @param ?string $tradeName Trade name, up to 180 characters
     * @param ?string $municipalRegistration Municipal registration, up to 40 characters
     * @param ?string $stateRegistration State registration, up to 40 characters
     * @param LibreFinanceCustomValues $customFields Custom-field values keyed by field identifier
     * @param array<string, ?string> $profile Optional profile keys: contactEmail, contactPhone, website, addressLine1, addressLine2, city, region, postalCode, brandColor
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCompanyCreated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Company created
     * 401: Authentication required
     * 403: Capability companies.manage denied
     * 404: Workspace not found
     * 409: SaaS workspace already has a company or the tax identifier is already used
     * 422: Invalid company attribute, profile or custom-field value
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/companies')]
    public function create(int $spaceId, string $legalName, string $country = 'BR', ?string $taxId = null,
        ?string $tradeName = null, ?string $municipalRegistration = null,
        ?string $stateRegistration = null, array $customFields = [], array $profile = []): JSONResponse {
        return $this->respond(fn(): array => $this->companies->create($spaceId,
            $legalName, $country, $taxId, $tradeName,
            $municipalRegistration, $stateRegistration, $customFields, $profile), 201);
    }

    /**
     * Update a legal company; omitted profile keys keep their stored values
     *
     * @param int $spaceId Workspace identifier
     * @param int $companyId Company identifier
     * @param string $legalName Legal name, 1 to 180 characters
     * @param string $country ISO 3166-1 alpha-2 country code
     * @param ?string $taxId Tax identifier; 14 alphanumeric characters for BR
     * @param ?string $tradeName Trade name, up to 180 characters
     * @param ?string $municipalRegistration Municipal registration, up to 40 characters
     * @param ?string $stateRegistration State registration, up to 40 characters
     * @param bool $active Whether the company stays active
     * @param LibreFinanceCustomValues $customFields Custom-field values keyed by field identifier
     * @param array<string, ?string> $profile Optional profile keys: contactEmail, contactPhone, website, addressLine1, addressLine2, city, region, postalCode, brandColor
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCompanyUpdated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Company updated
     * 401: Authentication required
     * 403: Capability companies.manage denied
     * 404: Workspace or company not found
     * 409: Tax identifier already used
     * 422: Invalid company attribute, profile or custom-field value
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/companies/{companyId}')]
    public function update(int $spaceId, int $companyId, string $legalName,
        string $country = 'BR', ?string $taxId = null, ?string $tradeName = null,
        ?string $municipalRegistration = null, ?string $stateRegistration = null,
        bool $active = true, array $customFields = [], array $profile = []): JSONResponse {
        return $this->respond(fn(): array => $this->companies->update($spaceId,
            $companyId, $legalName, $country, $taxId, $tradeName,
            $municipalRegistration, $stateRegistration, $active, $customFields, $profile));
    }
}
