<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Banking\BankRuleService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Rules that suggest a category, a contact and a matching document for a bank statement line. They only suggest.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankRule from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankRuleList from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankRuleTest from ResponseDefinitions
 * @psalm-import-type LibreFinanceBankSuggestion from ResponseDefinitions
 */
final class BankRuleController extends ApiController {
    /** Codes of this domain the shared mapping does not know. */
    private const STATUS = [
        'bank_rule_not_found' => Http::STATUS_NOT_FOUND,
        'bank_account_not_found' => Http::STATUS_NOT_FOUND,
        'bank_transaction_not_found' => Http::STATUS_NOT_FOUND,
        'category_not_found' => Http::STATUS_NOT_FOUND,
        'contact_not_found' => Http::STATUS_NOT_FOUND,
        'module_not_found' => Http::STATUS_NOT_FOUND,
        'module_disabled' => Http::STATUS_FORBIDDEN,
        'bank_rule_limit' => Http::STATUS_CONFLICT,
    ];

    public function __construct(string $appName, IRequest $request, private BankRuleService $rules) {
        parent::__construct($appName, $request);
    }

    /**
     * List the classification rules of a workspace in the order they are tried
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankRuleList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Rules
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/bank-rules')]
    public function index(int $spaceId): JSONResponse {
        return $this->answer(fn () => $this->rules->list($spaceId));
    }

    /**
     * Create a rule. It needs a text or an amount to look for, and a category or a contact to suggest
     *
     * @param int $spaceId Workspace identifier
     * @param string $name Name shown next to each suggestion (up to 120 characters)
     * @param string $text Text the description or the counterparty contains; case and accents do not matter
     * @param string $direction any, in (money received) or out (money paid)
     * @param ?int $bankAccountId Only lines of this bank account
     * @param ?int $amountMin Smallest absolute amount in minor units
     * @param ?int $amountMax Largest absolute amount in minor units
     * @param ?int $categoryId Suggested category
     * @param ?int $contactId Suggested customer or supplier; its only open bill with the exact amount is suggested too
     * @param int $position Order of evaluation: the first rule that fits wins
     * @param bool $active Whether the rule suggests anything
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceBankRule, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Rule created
     * 401: Authentication required
     * 403: Capability bank.manage denied or module disabled
     * 404: Workspace, bank account, category or contact not found
     * 409: The workspace already has 200 rules
     * 422: Invalid rule, conditions too broad or nothing to suggest
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/bank-rules')]
    public function create(int $spaceId, string $name = '', string $text = '', string $direction = 'any',
        ?int $bankAccountId = null, ?int $amountMin = null, ?int $amountMax = null, ?int $categoryId = null,
        ?int $contactId = null, int $position = 0, bool $active = true): JSONResponse {
        // Outside the closure: an arrow function does not capture names given as text.
        $input = compact('name', 'text', 'direction', 'bankAccountId', 'amountMin', 'amountMax', 'categoryId', 'contactId', 'position', 'active');
        return $this->answer(fn () => $this->rules->create($spaceId, $input), Http::STATUS_CREATED);
    }

    /**
     * Replace a rule. Only later suggestions change: nothing already reviewed is touched
     *
     * @param int $spaceId Workspace identifier
     * @param int $ruleId Rule identifier
     * @param string $name Name shown next to each suggestion (up to 120 characters)
     * @param string $text Text the description or the counterparty contains; case and accents do not matter
     * @param string $direction any, in (money received) or out (money paid)
     * @param ?int $bankAccountId Only lines of this bank account
     * @param ?int $amountMin Smallest absolute amount in minor units
     * @param ?int $amountMax Largest absolute amount in minor units
     * @param ?int $categoryId Suggested category
     * @param ?int $contactId Suggested customer or supplier
     * @param int $position Order of evaluation: the first rule that fits wins
     * @param bool $active Whether the rule suggests anything
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankRule, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Rule replaced
     * 401: Authentication required
     * 403: Capability bank.manage denied or module disabled
     * 404: Workspace, rule, bank account, category or contact not found
     * 422: Invalid rule, conditions too broad or nothing to suggest
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/bank-rules/{ruleId}')]
    public function update(int $spaceId, int $ruleId, string $name = '', string $text = '', string $direction = 'any',
        ?int $bankAccountId = null, ?int $amountMin = null, ?int $amountMax = null, ?int $categoryId = null,
        ?int $contactId = null, int $position = 0, bool $active = true): JSONResponse {
        // Outside the closure: an arrow function does not capture names given as text.
        $input = compact('name', 'text', 'direction', 'bankAccountId', 'amountMin', 'amountMax', 'categoryId', 'contactId', 'position', 'active');
        return $this->answer(fn () => $this->rules->update($spaceId, $ruleId, $input));
    }

    /**
     * Delete a rule. Nothing already reviewed changes
     *
     * @param int $spaceId Workspace identifier
     * @param int $ruleId Rule identifier
     * @return JSONResponse<Http::STATUS_OK, array{id: int, deleted: bool}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Rule deleted
     * 401: Authentication required
     * 403: Capability bank.manage denied or module disabled
     * 404: Workspace or rule not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/bank-rules/{ruleId}')]
    public function delete(int $spaceId, int $ruleId): JSONResponse {
        return $this->answer(fn () => $this->rules->delete($spaceId, $ruleId));
    }

    /**
     * Try conditions, saved or not, on the most recent 1000 statement lines (read-only)
     *
     * @param int $spaceId Workspace identifier
     * @param string $text Text the description or the counterparty contains
     * @param string $direction any, in or out
     * @param ?int $bankAccountId Only lines of this bank account
     * @param ?int $amountMin Smallest absolute amount in minor units
     * @param ?int $amountMax Largest absolute amount in minor units
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankRuleTest, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: How many lines fit and the 20 most recent, with the category each reviewed line got
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace not found
     * 422: Invalid or too broad conditions
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/bank-rules/test')]
    public function test(int $spaceId, string $text = '', string $direction = 'any', ?int $bankAccountId = null,
        ?int $amountMin = null, ?int $amountMax = null): JSONResponse {
        // Outside the closure: an arrow function does not capture names given as text.
        $input = compact('text', 'direction', 'bankAccountId', 'amountMin', 'amountMax');
        return $this->answer(fn () => $this->rules->test($spaceId, $input));
    }

    /**
     * What the first rule that fits a pending statement line suggests, and which rule it is (read-only)
     *
     * @param int $spaceId Workspace identifier
     * @param int $transactionId Bank transaction identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBankSuggestion, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: The suggestion, or null when no rule fits or the line is already reviewed
     * 401: Authentication required
     * 403: Capability bank.read denied or module disabled
     * 404: Workspace or transaction not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/transactions/{transactionId}/suggestion')]
    public function suggestion(int $spaceId, int $transactionId): JSONResponse {
        return $this->answer(fn () => $this->rules->suggest($spaceId, $transactionId));
    }

    private function answer(callable $callback, int $successStatus = Http::STATUS_OK): JSONResponse {
        $response = $this->respond($callback, $successStatus);
        $data = $response->getData();
        $status = is_array($data) && is_string($data['error'] ?? null) ? (self::STATUS[$data['error']] ?? null) : null;
        if ($status !== null) {
            $response->setStatus($status);
        }
        return $response;
    }
}
