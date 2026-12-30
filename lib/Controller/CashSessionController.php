<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\CashRegister\CashSessionService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Sessions of a cash register: opening, movements, count and approved differences.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCashSessionList from ResponseDefinitions
 * @psalm-import-type LibreFinanceCashSessionDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceCashRegister from ResponseDefinitions
 */
final class CashSessionController extends ApiController {
    private const STATUS = ['cash_session_not_found' => 404, 'account_not_found' => 404, 'bank_account_not_found' => 404,
        'cash_session_already_open' => 409, 'cash_session_closed' => 409, 'cash_session_open' => 409, 'cash_session_changed' => 409,
        'cash_difference_already_posted' => 409, 'cash_difference_not_posted' => 409, 'concurrent_change' => 409,
        'idempotency_conflict' => 409, 'fiscal_period_closed' => 409, 'account_reference_busy' => 409];

    public function __construct(string $appName, IRequest $request, private CashSessionService $sessions) {
        parent::__construct($appName, $request);
    }

    private function run(callable $callback, int $status = 200): JSONResponse {
        $response = $this->respond($callback, $status);
        $code = $response->getStatus() === 422 ? (string)($response->getData()['error'] ?? '') : '';
        return isset(self::STATUS[$code]) ? new JSONResponse($response->getData(), self::STATUS[$code]) : $response;
    }

    /**
     * Sessions of the cash registers, the newest first
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Only this register; 0 for all
     * @param int $limit Sessions per page, 1 to 100
     * @param int $beforeId Only sessions before this one; 0 for the newest
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCashSessionList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Sessions with their expected and counted amounts
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found
     * 422: Invalid filter
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/cash-sessions')]
    public function index(int $spaceId, int $accountId = 0, int $limit = 50, int $beforeId = 0): JSONResponse {
        return $this->run(fn() => $this->sessions->list($spaceId, $accountId, $limit, $beforeId));
    }

    /**
     * What a register should hold now
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Cash or bank account used as a register
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCashRegister, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Amount to compare with the count before opening
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace or account not found
     * 422: The account cannot be a register
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/cash-registers/{accountId}')]
    public function register(int $spaceId, int $accountId): JSONResponse {
        return $this->run(fn() => $this->sessions->register($spaceId, $accountId));
    }

    /**
     * Open a session with the amount that was counted
     *
     * @param int $spaceId Workspace identifier
     * @param int $accountId Cash or bank account used as a register
     * @param int $openingMinor Money in the drawer, in minor units
     * @param string $operationKey Idempotency key, 12 to 64 characters
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCashSessionDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Session; a retry returns the first one
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace or account not found
     * 409: The register already has an open session, or the key belongs to another request
     * 422: Invalid value or account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/cash-sessions')]
    public function open(int $spaceId, int $accountId, int $openingMinor, string $operationKey): JSONResponse {
        return $this->run(fn() => $this->sessions->open($spaceId, $accountId, $openingMinor, $operationKey), 201);
    }

    /**
     * One session with its entries
     *
     * @param int $spaceId Workspace identifier
     * @param int $sessionId Session identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCashSessionDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Session with up to 500 entries, the newest first
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace or session not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/cash-sessions/{sessionId}')]
    public function show(int $spaceId, int $sessionId): JSONResponse {
        return $this->run(fn() => $this->sessions->show($spaceId, $sessionId));
    }

    /**
     * Put money in the drawer or take it out
     *
     * @param int $spaceId Workspace identifier
     * @param int $sessionId Session identifier
     * @param string $direction in (addition) or out (withdrawal)
     * @param int $amountMinor Amount, in minor units
     * @param int $otherAccountId Asset, liability or equity account on the other side, such as the safe
     * @param string $memo Description, 1 to 255 characters
     * @param string $operationKey Idempotency key, 12 to 64 characters
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCashSessionDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Posted; a retry returns the same entry
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace, session or account not found
     * 409: The session is closed, the period is closed, or the key belongs to another request
     * 422: Invalid value or account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/cash-sessions/{sessionId}/movements')]
    public function move(int $spaceId, int $sessionId, string $direction, int $amountMinor, int $otherAccountId, string $memo,
        string $operationKey): JSONResponse {
        return $this->run(fn() => $this->sessions->move($spaceId, $sessionId, $direction, $amountMinor, $otherAccountId, $memo, $operationKey), 201);
    }

    /**
     * Close a session with the amount that was counted
     *
     * @param int $spaceId Workspace identifier
     * @param int $sessionId Session identifier
     * @param int $countedMinor Money in the drawer, in minor units
     * @param int $expectedMinor Expected amount the person saw
     * @param string $explanation Required when the opening or the closing count differs, up to 500 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCashSessionDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Closed; nothing was posted
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace or session not found
     * 409: An entry arrived meanwhile, or the session is closed
     * 422: Invalid value, or a difference without explanation
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/cash-sessions/{sessionId}/close')]
    public function close(int $spaceId, int $sessionId, int $countedMinor, int $expectedMinor, string $explanation = ''): JSONResponse {
        return $this->run(fn() => $this->sessions->close($spaceId, $sessionId, $countedMinor, $expectedMinor, $explanation));
    }

    /**
     * Approve and post the difference of a closed session
     *
     * @param int $spaceId Workspace identifier
     * @param int $sessionId Session identifier
     * @param int $accountId Account that receives the difference
     * @param int $differenceMinor Difference that is approved, signed
     * @param string $postedOn Date of the entry, from the closing until today (Y-m-d)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCashSessionDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Posted; the session itself did not change
     * 401: Authentication required
     * 403: Capability ledger.reverse denied
     * 404: Workspace, session or account not found
     * 409: The session is open, its difference was already posted, or the period is closed
     * 422: Invalid value or account
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/cash-sessions/{sessionId}/approval')]
    public function approve(int $spaceId, int $sessionId, int $accountId, int $differenceMinor, string $postedOn): JSONResponse {
        return $this->run(fn() => $this->sessions->approve($spaceId, $sessionId, $accountId, $differenceMinor, $postedOn), 201);
    }

    /**
     * Reverse an approved difference
     *
     * @param int $spaceId Workspace identifier
     * @param int $sessionId Session identifier
     * @param int $journalId Entry of the approval
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCashSessionDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Reversed; the difference waits for approval again
     * 401: Authentication required
     * 403: Capability ledger.reverse denied
     * 404: Workspace or session not found
     * 409: It is not the approval in force, or the current period is closed
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/cash-sessions/{sessionId}/approval/undo')]
    public function undoApproval(int $spaceId, int $sessionId, int $journalId): JSONResponse {
        return $this->run(fn() => $this->sessions->undoApproval($spaceId, $sessionId, $journalId));
    }
}
