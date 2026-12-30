<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Commissions\CommissionPlanService;
use OCA\LibreFinance\Domain\Commissions\CommissionService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCommissionMonth from ResponseDefinitions
 * @psalm-import-type LibreFinanceCommissionPlan from ResponseDefinitions
 */
final class CommissionController extends ApiController {
    public function __construct(string $appName, IRequest $request, private CommissionService $commissions,
        private CommissionPlanService $plan) {
        parent::__construct($appName, $request);
    }

    /**
     * Calculate or read the commissions of a month, with the sales and rule behind each amount
     *
     * @param int $spaceId Workspace identifier
     * @param string $month Month (YYYY-MM)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCommissionMonth, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Commissions by salesperson; a closed month shows what was stored
     * 401: Authentication required
     * 403: Capability commissions.read denied, or module disabled
     * 404: Workspace, module, field, rule or contact not found
     * 422: Invalid month, value, rule, rate or date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/commissions')]
    public function index(int $spaceId, string $month): JSONResponse {
        return $this->respond(fn(): array => $this->commissions->month($spaceId, $month));
    }

    /**
     * Close a month of one salesperson and create the payable
     *
     * @param int $spaceId Workspace identifier
     * @param string $month Month (YYYY-MM)
     * @param string $value JSON of the field value that names the salesperson
     * @param string $previewHash previewHash of the lines that were reviewed
     * @param string $dueOn Due date of the payable (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCommissionMonth, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Month closed
     * 401: Authentication required
     * 403: Capability commissions.manage denied, or module disabled, or obligations.manage denied
     * 404: Workspace, module, field, rule or contact not found
     * 409: The month or rule is closed, the field is in use, or the lines changed since they were reviewed
     * 422: Invalid month, value, rule, rate or date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/commissions/closings')]
    public function close(int $spaceId, string $month, string $value, string $previewHash,
        string $dueOn): JSONResponse {
        return $this->respond(fn(): array => $this->commissions->close($spaceId, $month, $value, $previewHash, $dueOn), Http::STATUS_CREATED);
    }

    /**
     * Read the field, the rules and who is paid
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCommissionPlan, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Commission plan
     * 401: Authentication required
     * 403: Capability commissions.read denied, or module disabled
     * 404: Workspace, module, field, rule or contact not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/commission-plan')]
    public function plan(int $spaceId): JSONResponse {
        return $this->respond(fn(): array => $this->plan->get($spaceId));
    }

    /**
     * Choose the invoice field that says who sold
     *
     * @param int $spaceId Workspace identifier
     * @param int $fieldId Active field of sales invoices, of type select or contact
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCommissionPlan, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Field chosen
     * 401: Authentication required
     * 403: Capability commissions.manage denied, or module disabled
     * 404: Workspace, module, field, rule or contact not found
     * 409: The month or rule is closed, the field is in use, or the lines changed since they were reviewed
     * 422: Invalid month, value, rule, rate or date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/commission-plan')]
    public function chooseField(int $spaceId, int $fieldId): JSONResponse {
        return $this->respond(fn(): array => $this->plan->chooseField($spaceId, $fieldId));
    }

    /**
     * Choose the contact that is paid for a salesperson
     *
     * @param int $spaceId Workspace identifier
     * @param string $value JSON of the field value that names the salesperson
     * @param ?int $contactId Active contact, or null to clear
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCommissionPlan, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Salesperson saved
     * 401: Authentication required
     * 403: Capability commissions.manage denied, or module disabled
     * 404: Workspace, module, field, rule or contact not found
     * 422: Invalid month, value, rule, rate or date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/commission-plan/people')]
    public function savePerson(int $spaceId, string $value, ?int $contactId = null): JSONResponse {
        return $this->respond(fn(): array => $this->plan->savePerson($spaceId, $value, $contactId));
    }

    /**
     * Add a percentage rule for invoices issued from a month that is not closed
     *
     * @param int $spaceId Workspace identifier
     * @param string $basis invoiced or received
     * @param int $rateBps Hundredths of one percent, from 1 to 10000
     * @param string $startsMonth First month of issue (YYYY-MM)
     * @param ?string $value JSON of the field value, or null for every salesperson
     * @param ?string $product Description of the item, or null for every item
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCommissionPlan, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Rule added
     * 401: Authentication required
     * 403: Capability commissions.manage denied, or module disabled
     * 404: Workspace, module, field, rule or contact not found
     * 409: The month or rule is closed, the field is in use, or the lines changed since they were reviewed
     * 422: Invalid month, value, rule, rate or date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/commission-plan/rules')]
    public function addRule(int $spaceId, string $basis, int $rateBps, string $startsMonth, ?string $value = null,
        ?string $product = null): JSONResponse {
        return $this->respond(fn(): array => $this->plan->addRule($spaceId, $value, $product, $basis, $rateBps, $startsMonth), Http::STATUS_CREATED);
    }

    /**
     * Stop a rule after a month that is not closed
     *
     * @param int $spaceId Workspace identifier
     * @param int $ruleId Rule identifier
     * @param string $endsMonth Last month of issue (YYYY-MM)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCommissionPlan, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Rule ended
     * 401: Authentication required
     * 403: Capability commissions.manage denied, or module disabled
     * 404: Workspace, module, field, rule or contact not found
     * 409: The month or rule is closed, the field is in use, or the lines changed since they were reviewed
     * 422: Invalid month, value, rule, rate or date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/commission-plan/rules/{ruleId}/end')]
    public function endRule(int $spaceId, int $ruleId, string $endsMonth): JSONResponse {
        return $this->respond(fn(): array => $this->plan->endRule($spaceId, $ruleId, $endsMonth));
    }

    /**
     * Read the commissions of a granted contact in a month, for the contact's own portal
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact granted to the caller
     * @param string $month Month (YYYY-MM)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCommissionMonth, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Only the commissions paid to this contact
     * 401: Authentication required
     * 404: No access to this contact
     * 422: Invalid month
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/portal/spaces/{spaceId}/contacts/{contactId}/commissions')]
    public function portal(int $spaceId, int $contactId, string $month): JSONResponse {
        return $this->respond(fn(): array => $this->commissions->portalMonth($spaceId, $contactId, $month));
    }
}
