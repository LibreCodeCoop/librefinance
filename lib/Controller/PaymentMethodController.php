<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\PaymentMethodService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentMethodList from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentMethodSaved from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentMethodDeleted from ResponseDefinitions
 */
final class PaymentMethodController extends ApiController {
    public function __construct(string $appName,IRequest $request,
        private PaymentMethodService $methods) { parent::__construct($appName,$request); }

    /**
     * List the manual payment methods of a workspace, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only methods with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentMethodList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of payment methods
     * 401: Authentication required
     * 403: Capability payment_methods.read denied
     * 404: Workspace not found or not visible
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/payment-methods')]
    public function index(int $spaceId,int $afterId=0):JSONResponse {
        return $this->respond(fn()=>$this->methods->list($spaceId,$afterId));
    }

    /**
     * Create a payment method
     *
     * @param int $spaceId Workspace identifier
     * @param string $name Method name, 1 to 120 characters
     * @param string $kind Kind: cash, bank_transfer, credit_card, debit_card, pix, digital_wallet or other
     * @param ?int $bankAccountId Active bank account of the workspace to link
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePaymentMethodSaved, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Payment method created
     * 401: Authentication required
     * 403: Capability payment_methods.manage denied
     * 404: Workspace not found or not visible
     * 422: Invalid name, kind or bank account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/payment-methods')]
    public function create(int $spaceId,string $name,string $kind,?int $bankAccountId=null):JSONResponse {
        return $this->respond(fn()=>$this->methods->create($spaceId,$name,$kind,$bankAccountId),201);
    }

    /**
     * Rename, relink or deactivate a payment method
     *
     * @param int $spaceId Workspace identifier
     * @param int $methodId Payment method identifier
     * @param string $name Method name, 1 to 120 characters
     * @param ?int $bankAccountId Active bank account to link; cannot change once used by a journal
     * @param bool $active Whether new journals may use the method
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentMethodSaved, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Payment method updated
     * 401: Authentication required
     * 403: Capability payment_methods.manage denied
     * 404: Workspace or payment method not found in this workspace
     * 409: Bank link of a method already used by a journal
     * 422: Invalid name or bank account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/payment-methods/{methodId}')]
    public function update(int $spaceId,int $methodId,string $name,
        ?int $bankAccountId=null,bool $active=true):JSONResponse {
        return $this->respond(fn()=>$this->methods->update($spaceId,$methodId,$name,$bankAccountId,$active));
    }

    /**
     * Delete an unused payment method
     *
     * @param int $spaceId Workspace identifier
     * @param int $methodId Payment method identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentMethodDeleted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Payment method deleted
     * 401: Authentication required
     * 403: Capability payment_methods.manage denied
     * 404: Workspace or payment method not found in this workspace
     * 409: Payment method already used by a journal
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/payment-methods/{methodId}')]
    public function delete(int $spaceId,int $methodId):JSONResponse {
        return $this->respond(fn()=>$this->methods->delete($spaceId,$methodId));
    }
}
