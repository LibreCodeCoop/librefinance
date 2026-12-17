<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\CategoryService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCategory from ResponseDefinitions
 * @psalm-import-type LibreFinanceCategoryList from ResponseDefinitions
 * @psalm-import-type LibreFinanceCategoryUpdated from ResponseDefinitions
 * @psalm-import-type LibreFinanceCategoryDeleted from ResponseDefinitions
 */
final class CategoryController extends ApiController {
    public function __construct(string $appName, IRequest $request, private CategoryService $service) {
        parent::__construct($appName,$request);
    }
    /**
     * List the categories of a workspace, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only categories with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCategoryList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of categories with the effective account of each one
     * 401: Authentication required
     * 403: Capability categories.read denied
     * 404: Workspace or category parent not found
     * 422: Invalid cursor or inconsistent category hierarchy
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/categories')]
    public function index(int $spaceId,int $afterId=0):JSONResponse {
        return $this->respond(fn()=> $this->service->list($spaceId,$afterId));
    }
    /**
     * Create a category
     *
     * @param int $spaceId Workspace identifier
     * @param string $code Category code, 2 to 40 characters (upper-cased by the server)
     * @param string $name Category name, 1 to 150 characters
     * @param string $kind Category kind: income or expense
     * @param ?int $parentId Optional active parent category of the same kind
     * @param ?int $accountId Optional active ledger account compatible with the kind
     * @param string $color Colour as #RRGGBB
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCategory, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Category created
     * 401: Authentication required
     * 403: Capability categories.manage denied
     * 404: Workspace or parent category not found
     * 409: Category code already used in the workspace
     * 422: Invalid code, name, kind, colour, parent or account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/categories')]
    public function create(int $spaceId,string $code,string $name,string $kind,
        ?int $parentId=null,?int $accountId=null,string $color='#64748B'):JSONResponse {
        return $this->respond(fn()=> $this->service->create($spaceId,$code,$name,$kind,$parentId,$accountId,$color),201);
    }
    /**
     * Edit a category: code, name, colour, active flag, kind, parent and account
     *
     * Omitted optional fields keep their value. The kind changes only while no
     * journal or document uses the category. A new parent must have the same
     * kind, must not be used by journals or documents (only leaf categories
     * classify them) and must not create a cycle.
     *
     * @param int $spaceId Workspace identifier
     * @param int $categoryId Category identifier
     * @param string $name Category name, 1 to 150 characters
     * @param string $color Colour as #RRGGBB
     * @param bool $active Whether the category stays active
     * @param ?string $code New code, 2 to 40 characters (upper-cased by the server)
     * @param ?string $kind New kind: income or expense
     * @param ?int $parentId New parent category; 0 makes it a root category
     * @param ?int $accountId New ledger account; 0 clears it (the parent's account is inherited)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCategoryUpdated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Category updated
     * 401: Authentication required
     * 403: Capability categories.manage denied
     * 404: Workspace, category or parent category not found
     * 409: Code already used, or the category or new parent is already in use
     * 422: Invalid code, name, kind, colour, parent (cycle, depth, kind) or account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/categories/{categoryId}')]
    public function update(int $spaceId, int $categoryId, string $name, string $color,
        bool $active=true, ?string $code=null, ?string $kind=null, ?int $parentId=null,
        ?int $accountId=null):JSONResponse {
        return $this->respond(fn()=> $this->service->update($spaceId,$categoryId,$name,$color,$active,
            $code,$kind,$parentId,$accountId));
    }
    /**
     * Delete a category that nothing uses
     *
     * Allowed only when no child category, journal, document or import mapping
     * references it; otherwise archive it with active=false.
     *
     * @param int $spaceId Workspace identifier
     * @param int $categoryId Category identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCategoryDeleted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Category deleted
     * 401: Authentication required
     * 403: Capability categories.manage denied
     * 404: Workspace or category not found
     * 409: Category in use
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/categories/{categoryId}')]
    public function destroy(int $spaceId, int $categoryId):JSONResponse {
        return $this->respond(fn()=> $this->service->delete($spaceId,$categoryId));
    }
}
