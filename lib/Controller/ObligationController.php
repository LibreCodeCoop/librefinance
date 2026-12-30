<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use DomainException;
use OCA\LibreFinance\Domain\Obligations\ObligationService;
use OCA\LibreFinance\Domain\Obligations\RecurrenceRule;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceObligationList from ResponseDefinitions
 * @psalm-import-type LibreFinanceObligationDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceObligationRecurrencePreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceObligationCreated from ResponseDefinitions
 * @psalm-import-type LibreFinanceObligationSettled from ResponseDefinitions
 * @psalm-import-type LibreFinanceObligationSettlementReplayed from ResponseDefinitions
 * @psalm-import-type LibreFinanceObligationCancelled from ResponseDefinitions
 * @psalm-import-type LibreFinanceObligationSettlementList from ResponseDefinitions
 * @psalm-import-type LibreFinanceRecurrenceTemplateDetail from ResponseDefinitions
 * @psalm-import-type LibreFinanceRecurrenceTemplateList from ResponseDefinitions
 * @psalm-import-type LibreFinanceRecurrenceOccurrenceList from ResponseDefinitions
 */
final class ObligationController extends Controller {
    public function __construct(string $appName, IRequest $request, private ObligationService $service) {
        parent::__construct($appName, $request);
    }

    /**
     * List the payables and receivables of a workspace, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: identifier of the last row of the previous page
     * @param string $status Filter: all, open, partial, settled or cancelled
     * @param string $kind Filter: all, payable or receivable
     * @param string $dueRange Filter: all, overdue or next7
     * @param string $search Optional text matched against description and reference, at most 120 characters
     * @param string $sortBy Sort column: id, due, description, amount or reference
     * @param string $sortDirection Sort direction: asc or desc
     * @param string $referenceDate Optional client calendar date (YYYY-MM-DD), at most one day from the UTC date
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceObligationList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of obligations
     * 401: Authentication required
     * 403: Capability obligations.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid cursor, filter, sort, search or reference date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/obligations')]
    public function index(int $spaceId, int $afterId = 0, string $status = 'all',
        string $kind = 'all', string $dueRange = 'all', string $search = '',
        string $sortBy = 'id', string $sortDirection = 'asc',
        string $referenceDate = ''): JSONResponse {
        return $this->respond(fn() => $this->service->list(
            $spaceId, $afterId, $status, $kind, $dueRange, $search,
            $sortBy, $sortDirection, $referenceDate));
    }

    /**
     * Get one obligation with its ledger-backed and administrative paid amounts
     *
     * @param int $spaceId Workspace identifier
     * @param int $obligationId Obligation identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceObligationDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Obligation detail
     * 401: Authentication required
     * 403: Capability obligations.read denied or module disabled
     * 404: Workspace, module or obligation not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/obligations/{obligationId}')]
    public function show(int $spaceId, int $obligationId): JSONResponse {
        return $this->respond(fn() => $this->service->show($spaceId, $obligationId));
    }

    /**
     * Preview recurring occurrences of an open, unpaid, standalone obligation (nothing is created)
     *
     * @param int $spaceId Workspace identifier
     * @param int $obligationId Template obligation identifier
     * @param int $count Number of occurrences
     * @param int $stepMonths Months between occurrences
     * @param string $endOfMonth End-of-month policy accepted by the recurrence schedule
     * @param string $frequency Repetition: daily, weekly, monthly or yearly; empty keeps the monthly count form
     * @param int $interval Every N units of the frequency (0 = stepMonths for monthly, else 1)
     * @param string $limitBy End of the rule: count, until or never; empty means count
     * @param string $untilOn Last possible date (YYYY-MM-DD) when limitBy is until
     * @param int $leadDays Create each entry this many days before its date, 0 to 365
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceObligationRecurrencePreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Computed occurrences
     * 401: Authentication required
     * 403: Capability obligations.read denied or module disabled
     * 404: Workspace, module or obligation not found
     * 422: Invalid template or recurrence parameters
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/obligations/{obligationId}/recurrence-preview')]
    public function recurrencePreview(int $spaceId, int $obligationId, int $count = 0, int $stepMonths = 1,
        string $endOfMonth = 'clamp',
        string $frequency = '', int $interval = 0, string $limitBy = '', string $untilOn = '', int $leadDays = 0): JSONResponse {
        return $this->respond(fn() => $this->service->recurrencePreview($spaceId, $obligationId, $count, $stepMonths,
            $endOfMonth, self::rule($count, $stepMonths, $endOfMonth, $frequency, $interval, $limitBy, $untilOn, $leadDays)));
    }

    /**
     * The repetition rule of a request, or null for the legacy monthly count form.
     */
    private static function rule(int $count, int $stepMonths, string $endOfMonth, string $frequency, int $interval,
        string $limitBy, string $untilOn, int $leadDays): ?RecurrenceRule {
        if ($frequency === '' && $limitBy === '' && $interval === 0 && $untilOn === '' && $leadDays === 0) {
            return null;
        }
        return RecurrenceRule::fromInput(['frequency' => $frequency, 'interval' => $interval, 'limitBy' => $limitBy,
            'count' => $count, 'untilOn' => $untilOn, 'endOfMonth' => $endOfMonth, 'leadDays' => $leadDays,
            'stepMonths' => $stepMonths]);
    }

    /**
     * Create a standalone payable or receivable
     *
     * @param int $spaceId Workspace identifier
     * @param string $kind Obligation kind: payable or receivable
     * @param string $description Description, 1 to 255 characters
     * @param int $amountMinor Amount in minor units, greater than zero
     * @param string $issuedOn Issue date (YYYY-MM-DD)
     * @param string $dueOn Due date (YYYY-MM-DD), not before the issue date
     * @param string $reference Optional unique reference (upper-cased); generated when empty
     * @param ?int $contactId Optional active contact identifier
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceObligationCreated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Obligation created
     * 401: Authentication required
     * 403: Capability obligations.manage denied or module disabled
     * 404: Workspace, module or contact not found
     * 409: Reference already used
     * 422: Invalid kind, description, amount, dates or reference
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/obligations')]
    public function create(int $spaceId, string $kind, string $description,
        int $amountMinor, string $issuedOn, string $dueOn, string $reference = '',
        ?int $contactId = null): JSONResponse {
        return $this->respond(fn() => $this->service->create($spaceId, $kind,
            $description, $reference, $amountMinor, $issuedOn, $dueOn, $contactId), 201);
    }

    /**
     * Record an administrative settlement; an exact retry of the same operation key is replayed
     *
     * @param int $spaceId Workspace identifier
     * @param int $obligationId Obligation identifier
     * @param int $amountMinor Settled amount in minor units, greater than zero
     * @param string $paidOn Payment date (YYYY-MM-DD)
     * @param string $operationKey Idempotency key, 12 to 64 characters of A-Z a-z 0-9 _ . : -
     * @param ?string $note Optional note, at most 255 characters
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceObligationSettled, array{}>|JSONResponse<Http::STATUS_OK, LibreFinanceObligationSettlementReplayed, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Settlement recorded
     * 200: Exact replay of a previously recorded settlement
     * 401: Authentication required
     * 403: Capability obligations.manage denied or module disabled
     * 404: Workspace, module or obligation not found
     * 409: Closed, amount exceeds balance, invoice-linked, idempotency key reused with other content, or concurrent change
     * 422: Invalid amount, date, note or idempotency key
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/obligations/{obligationId}/settlements')]
    public function settle(int $spaceId, int $obligationId, int $amountMinor,
        string $paidOn, string $operationKey, ?string $note = null): JSONResponse {
        return $this->respond(fn() => $this->service->settle($spaceId, $obligationId,
            $amountMinor, $paidOn, $operationKey, $note), 201);
    }

    /**
     * Cancel an open, unpaid, standalone obligation
     *
     * @param int $spaceId Workspace identifier
     * @param int $obligationId Obligation identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceObligationCancelled, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Obligation cancelled
     * 401: Authentication required
     * 403: Capability obligations.cancel denied or module disabled
     * 404: Workspace, module or obligation not found
     * 409: Not open or already paid, invoice-linked, or concurrent change
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/obligations/{obligationId}/cancel')]
    public function cancel(int $spaceId, int $obligationId): JSONResponse {
        return $this->respond(fn() => $this->service->cancel($spaceId, $obligationId));
    }

    /**
     * List the settlements of an obligation, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $obligationId Obligation identifier
     * @param int $afterId Cursor: only settlements with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceObligationSettlementList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of settlements
     * 401: Authentication required
     * 403: Capability obligations.read denied or module disabled
     * 404: Workspace, module or obligation not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/obligations/{obligationId}/settlements')]
    public function settlements(int $spaceId, int $obligationId, int $afterId = 0): JSONResponse {
        return $this->respond(fn() => $this->service->settlements($spaceId, $obligationId, $afterId));
    }

    /**
     * List the recurrence templates of a workspace with their occurrence counts
     *
     * @param int $spaceId Workspace identifier
     * @param int $sourceObligationId Optional source obligation filter (0 for all)
     * @param int $beforeId Cursor: only templates with a smaller identifier (0 for the newest page)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceRecurrenceTemplateList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Templates, newest first, at most 50 per page, with nextBeforeId for the next page
     * 401: Authentication required
     * 403: Capability obligations.read denied or module disabled
     * 404: Workspace or module not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/recurrence-templates')]
    public function recurrenceTemplates(int $spaceId, int $sourceObligationId = 0, int $beforeId = 0): JSONResponse {
        return $this->respond(fn() => $this->service->recurrenceTemplates($spaceId, $sourceObligationId, $beforeId));
    }

    /**
     * Enable generation for a previewed schedule by approving its exact dates and amount (nothing is created yet)
     *
     * @param int $spaceId Workspace identifier
     * @param int $obligationId Source obligation identifier
     * @param int $count Number of occurrences
     * @param int $stepMonths Months between occurrences
     * @param string $endOfMonth End-of-month policy: clamp or reject
     * @param list<string> $approvedIssuedOn The previewed issue dates, in order
     * @param int $approvedAmountMinor The previewed amount in minor units
     * @param string $frequency Repetition: daily, weekly, monthly or yearly; empty keeps the monthly count form
     * @param int $interval Every N units of the frequency (0 = stepMonths for monthly, else 1)
     * @param string $limitBy End of the rule: count, until or never; empty means count
     * @param string $untilOn Last possible date (YYYY-MM-DD) when limitBy is until
     * @param int $leadDays Create each entry this many days before its date, 0 to 365
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceRecurrenceTemplateDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Template approved with pending occurrences
     * 401: Authentication required
     * 403: Capability obligations.manage denied or module disabled
     * 404: Workspace, module or obligation not found
     * 409: Approved preview differs from the current preview, or a template is already enabled
     * 422: Invalid template, recurrence parameters or no future occurrence
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/obligations/{obligationId}/recurrence-templates')]
    public function approveRecurrence(int $spaceId, int $obligationId, array $approvedIssuedOn,
        int $approvedAmountMinor, int $count = 0, int $stepMonths = 1, string $endOfMonth = 'clamp',
        string $frequency = '', int $interval = 0, string $limitBy = '', string $untilOn = '', int $leadDays = 0): JSONResponse {
        return $this->respond(fn() => $this->service->approveRecurrence($spaceId, $obligationId,
            $count, $stepMonths, $endOfMonth, $approvedIssuedOn, $approvedAmountMinor,
            self::rule($count, $stepMonths, $endOfMonth, $frequency, $interval, $limitBy, $untilOn, $leadDays)), 201);
    }

    /**
     * Change a template to a new version; only pending occurrences are replaced
     *
     * @param int $spaceId Workspace identifier
     * @param int $templateId Template identifier
     * @param int $count Number of occurrences
     * @param int $stepMonths Months between occurrences
     * @param string $endOfMonth End-of-month policy: clamp or reject
     * @param list<string> $approvedIssuedOn The previewed issue dates, in order
     * @param int $approvedAmountMinor The previewed amount in minor units
     * @param string $frequency Repetition: daily, weekly, monthly or yearly; empty keeps the monthly count form
     * @param int $interval Every N units of the frequency (0 = stepMonths for monthly, else 1)
     * @param string $limitBy End of the rule: count, until or never; empty means count
     * @param string $untilOn Last possible date (YYYY-MM-DD) when limitBy is until
     * @param int $leadDays Create each entry this many days before its date, 0 to 365
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceRecurrenceTemplateDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: New template version
     * 401: Authentication required
     * 403: Capability obligations.manage denied or module disabled
     * 404: Workspace, module or template not found
     * 409: Approved preview differs, template stopped or concurrent change
     * 422: Invalid recurrence parameters or no future occurrence
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/recurrence-templates/{templateId}/revisions')]
    public function reviseRecurrence(int $spaceId, int $templateId, array $approvedIssuedOn,
        int $approvedAmountMinor, int $count = 0, int $stepMonths = 1, string $endOfMonth = 'clamp',
        string $frequency = '', int $interval = 0, string $limitBy = '', string $untilOn = '', int $leadDays = 0): JSONResponse {
        return $this->respond(fn() => $this->service->reviseRecurrence($spaceId, $templateId,
            $count, $stepMonths, $endOfMonth, $approvedIssuedOn, $approvedAmountMinor,
            self::rule($count, $stepMonths, $endOfMonth, $frequency, $interval, $limitBy, $untilOn, $leadDays)));
    }

    /**
     * Pause generation; existing obligations are untouched
     *
     * @param int $spaceId Workspace identifier
     * @param int $templateId Template identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceRecurrenceTemplateDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Template paused
     * 401: Authentication required
     * 403: Capability obligations.manage denied or module disabled
     * 404: Workspace, module or template not found
     * 409: Template stopped
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/recurrence-templates/{templateId}/pause')]
    public function pauseRecurrence(int $spaceId, int $templateId): JSONResponse {
        return $this->respond(fn() => $this->service->pauseRecurrence($spaceId, $templateId));
    }

    /**
     * Resume generation and retry blocked occurrences
     *
     * @param int $spaceId Workspace identifier
     * @param int $templateId Template identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceRecurrenceTemplateDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Template resumed
     * 401: Authentication required
     * 403: Capability obligations.manage denied or module disabled
     * 404: Workspace, module or template not found
     * 409: Template stopped
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/recurrence-templates/{templateId}/resume')]
    public function resumeRecurrence(int $spaceId, int $templateId): JSONResponse {
        return $this->respond(fn() => $this->service->resumeRecurrence($spaceId, $templateId));
    }

    /**
     * Stop a template permanently; pending occurrences are cancelled and created obligations are kept
     *
     * @param int $spaceId Workspace identifier
     * @param int $templateId Template identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceRecurrenceTemplateDetail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Template stopped
     * 401: Authentication required
     * 403: Capability obligations.cancel denied or module disabled
     * 404: Workspace, module or template not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/recurrence-templates/{templateId}/stop')]
    public function stopRecurrence(int $spaceId, int $templateId): JSONResponse {
        return $this->respond(fn() => $this->service->stopRecurrence($spaceId, $templateId));
    }

    /**
     * List the created, pending, blocked and cancelled occurrences of a template, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $templateId Template identifier
     * @param int $afterId Cursor: only occurrences with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceRecurrenceOccurrenceList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of occurrences
     * 401: Authentication required
     * 403: Capability obligations.read denied or module disabled
     * 404: Workspace, module or template not found
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/recurrence-templates/{templateId}/occurrences')]
    public function recurrenceOccurrences(int $spaceId, int $templateId, int $afterId = 0): JSONResponse {
        return $this->respond(fn() => $this->service->recurrenceOccurrences($spaceId, $templateId, $afterId));
    }

    private function respond(callable $fn, int $status = 200): JSONResponse {
        try {
            $result = $fn();
            if (is_array($result) && ($result['replayed'] ?? false) === true) {
                $status = 200;
            }
            return new JSONResponse($result, $status);
        } catch (DomainException $exception) {
            $code = $exception->getMessage();
            return new JSONResponse(['error' => $code], match ($code) {
                'space_not_found', 'module_not_found', 'obligation_not_found', 'contact_not_found',
                'recurrence_not_found' => 404,
                'permission_denied', 'module_disabled' => 403,
                'reference_conflict', 'idempotency_conflict', 'concurrent_change', 'obligation_closed', 'amount_exceeds_balance',
                'invoice_payment_via_allocation', 'loan_payment_via_loan', 'fiscal_period_closed', 'preview_changed',
                'recurrence_already_enabled', 'recurrence_stopped' => 409,
                'authentication_required' => 401,
                default => 422,
            });
        }
    }
}
