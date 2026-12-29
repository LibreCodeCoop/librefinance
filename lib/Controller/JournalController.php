<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\AttributedCustomerService;
use OCA\LibreFinance\Service\DimensionService;
use OCA\LibreFinance\Service\LedgerService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceJournal from ResponseDefinitions
 * @psalm-import-type LibreFinanceJournalAttributedContactUpdated from ResponseDefinitions
 * @psalm-import-type LibreFinanceJournalCategoryUpdated from ResponseDefinitions
 * @psalm-import-type LibreFinanceJournalList from ResponseDefinitions
 * @psalm-import-type LibreFinanceJournalPosted from ResponseDefinitions
 * @psalm-import-type LibreFinancePostingAllocationInput from ResponseDefinitions
 * @psalm-import-type LibreFinancePostingAllocationPage from ResponseDefinitions
 */
final class JournalController extends ApiController {
    public function __construct(string $appName, IRequest $request, private LedgerService $ledger,
        private DimensionService $dimensions) {
        parent::__construct($appName, $request);
    }

    /**
     * A new posting or reversal into a closed accounting period is a state conflict;
     * an unknown or foreign dimension id used by an allocation is not found.
     */
    private function posting(callable $callback, int $status = 200): JSONResponse {
        $response = $this->respond($callback, $status);
        $data = $response->getData();
        if ($response->getStatus() === 422 && is_array($data) && ($data['error'] ?? null) === 'fiscal_period_closed') {
            return new JSONResponse($data, 409);
        }
        if ($response->getStatus() === 422 && is_array($data)
            && in_array($data['error'] ?? null, ['dimension_definition_not_found', 'dimension_value_not_found'], true)) {
            return new JSONResponse($data, 404);
        }
        return $response;
    }

    /**
     * List journals of a workspace, newest first, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $beforeId Cursor: only journals with a smaller identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceJournalList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Page of journals; reversed_journal_id is null for a journal that is not a reversal
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found or not visible
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/journals')]
    public function index(int $spaceId, int $beforeId = 0): JSONResponse {
        return $this->respond(function () use ($spaceId, $beforeId): array {
            $page = $this->ledger->journals($spaceId, $beforeId);
            // The service returns the raw database scalars for these two
            // columns; type them here without touching the service.
            $page['journals'] = array_map(static function (array $journal): array {
                $journal['created_at'] = (int)$journal['created_at'];
                $journal['reversed_journal_id'] = $journal['reversed_journal_id'] === null
                    ? null : (int)$journal['reversed_journal_id'];
                return $journal;
            }, $page['journals']);
            return $page;
        });
    }

    /**
     * Get one journal with notes, category, payment method, custom fields and postings
     *
     * @param int $spaceId Workspace identifier
     * @param int $journalId Journal identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceJournal, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Journal; reversed_journal_id is null for a journal that is not a reversal
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace or journal not found or not visible
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/journals/{journalId}')]
    public function show(int $spaceId, int $journalId): JSONResponse {
        return $this->respond(function () use ($spaceId, $journalId): array {
            $journal = $this->ledger->journal($spaceId, $journalId);
            $journal['created_at'] = (int)$journal['created_at'];
            $journal['reversed_journal_id'] = $journal['reversed_journal_id'] === null
                ? null : (int)$journal['reversed_journal_id'];
            return $journal;
        });
    }

    /**
     * Post a balanced two-leg journal (idempotent by externalKey)
     *
     * @param int $spaceId Workspace identifier
     * @param int $debitId Debited account identifier
     * @param int $creditId Credited account identifier
     * @param int $amountMinor Positive amount in minor currency units
     * @param string $date Effective date (YYYY-MM-DD)
     * @param string $memo Description, 1 to 255 characters
     * @param string $externalKey Idempotency key, 12 to 64 characters of A-Z, a-z, 0-9, underscore, dot, colon or hyphen
     * @param ?int $categoryId Category linked to one of the two accounts
     * @param array<string, string|int|float|bool|null> $customFields Custom field values keyed by field identifier
     * @param ?string $notesMarkdown Notes, up to 5000 characters
     * @param ?int $paymentMethodId Active payment method of the workspace
     * @param list<LibreFinancePostingAllocationInput> $allocations Optional dimension allocations; legIndex 0 is the debit posting, 1 the credit posting. For each posting and dimension the signed amounts must sum exactly to the posting amount (debit positive, credit negative)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceJournalPosted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Journal posted, or the same request replayed (replayed: true)
     * 401: Authentication required
     * 403: Capability ledger.post (or categories.use for allocations) denied
     * 404: Workspace, account, category, payment method, dimension definition or dimension value not found
     * 409: Idempotency key reused with different content, concurrent account change, or the date is in a closed accounting period (fiscal_period_closed)
     * 422: Invalid postings, amount, date, memo, notes, key, custom field or allocation (gap, over-allocation, ambiguous, zero amount, wrong sign, archived or not effective value)
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/journals')]
    public function create(
        int $spaceId,
        int $debitId,
        int $creditId,
        int $amountMinor,
        string $date,
        string $memo,
        string $externalKey,
        ?int $categoryId = null,
        array $customFields = [],
        ?string $notesMarkdown = null,
        ?int $paymentMethodId = null,
        array $allocations = [],
    ): JSONResponse {
        return $this->posting(
            fn() => $this->ledger->createJournal($spaceId, $debitId, $creditId, $amountMinor, $date, $memo, $externalKey, $categoryId, $customFields, $notesMarkdown, $paymentMethodId, $allocations),
            201,
        );
    }

    /**
     * List the dimension allocations of every posting of a journal (keyset, 50 per page)
     *
     * @param int $spaceId Workspace identifier
     * @param int $journalId Journal identifier
     * @param int $afterId Cursor: only allocations with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePostingAllocationPage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of signed allocations with their immutable value snapshot; empty for an unallocated journal
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found or not visible
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/journals/{journalId}/allocations')]
    public function journalAllocations(int $spaceId, int $journalId, int $afterId = 0): JSONResponse {
        return $this->respond(fn() => $this->dimensions->allocationsForJournal($spaceId, $journalId, $afterId));
    }

    /**
     * List the dimension allocations of one posting (keyset, 50 per page)
     *
     * @param int $spaceId Workspace identifier
     * @param int $postingId Posting identifier
     * @param int $afterId Cursor: only allocations with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePostingAllocationPage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of signed allocations with their immutable value snapshot
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found or not visible
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/postings/{postingId}/allocations')]
    public function postingAllocations(int $spaceId, int $postingId, int $afterId = 0): JSONResponse {
        return $this->respond(fn() => $this->dimensions->allocationsForPosting($spaceId, $postingId, $afterId));
    }

    /**
     * Drill down into the allocations of one dimension value (keyset, 50 per page)
     *
     * @param int $spaceId Workspace identifier
     * @param int $definitionId Dimension definition identifier
     * @param int $valueId Dimension value identifier
     * @param int $afterId Cursor: only allocations with a greater identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePostingAllocationPage, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of signed allocations with their immutable value snapshot; empty for an unknown or foreign value
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found or not visible
     * 422: Invalid cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/dimensions/{definitionId}/values/{valueId}/allocations')]
    public function valueAllocations(int $spaceId, int $definitionId, int $valueId, int $afterId = 0): JSONResponse {
        return $this->respond(fn() => $this->dimensions->allocationsForValue($spaceId, $definitionId, $valueId, $afterId));
    }

    /**
     * Reverse a posted journal with an exact inverse journal (idempotent)
     *
     * @param int $spaceId Workspace identifier
     * @param int $journalId Identifier of the journal to reverse
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceJournalPosted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Reversal journal created, or the existing one replayed (replayed: true)
     * 401: Authentication required
     * 403: Capability ledger.reverse denied
     * 404: Workspace or reversible journal not found in this workspace
     * 409: Journal claimed by another module, concurrent change, or today is in a closed accounting period (fiscal_period_closed)
     * 422: Original journal has invalid postings
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/journals/{journalId}/reverse')]
    public function reverse(int $spaceId, int $journalId): JSONResponse {
        return $this->posting(fn() => $this->ledger->reverse($spaceId, $journalId));
    }

    /**
     * Attribute a movement to the customer whose cost or revenue it is, or clear it
     *
     * Management information beside the posting: amounts, accounts and the posted journal never change.
     *
     * @param int $spaceId Workspace identifier
     * @param int $journalId Journal identifier
     * @param int|null $attributedContactId Active contact of the workspace, or null to clear; required (a missing key is refused, not a clear)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceJournalAttributedContactUpdated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Attributed customer set or cleared
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace, journal or attributed contact not found (or archived)
     * 422: Missing or invalid attributed contact
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/journals/{journalId}/attributed-contact')]
    public function setAttributedContact(int $spaceId, int $journalId, ?int $attributedContactId): JSONResponse {
        return $this->respond(fn(): array => $this->ledger->setJournalAttributedContact($spaceId, $journalId,
            AttributedCustomerService::requiredId($this->request->getParams())));
    }

    /**
     * Classify a posted movement with a category, or clear it
     *
     * Classification only: the posted amounts and accounts never change. The reversal of the movement, if any, follows it.
     *
     * @param int $spaceId Workspace identifier
     * @param int $journalId Journal identifier
     * @param int|null $categoryId Active category of the direction of the money, without subcategories and with the ledger account the movement was posted to; null clears; required (a missing key is refused, not a clear)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceJournalCategoryUpdated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Category set or cleared
     * 401: Authentication required
     * 403: Capability ledger.post or categories.use denied
     * 404: Workspace, journal or category not found (or archived)
     * 409: The journal is a reversal (journal_is_reversal): classify the movement it reverses
     * 422: Missing category key, category with subcategories, of the other direction or of another ledger account, or a journal that moves no money
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/journals/{journalId}/category')]
    public function setCategory(int $spaceId, int $journalId, ?int $categoryId): JSONResponse {
        return $this->respond(function () use ($spaceId, $journalId, $categoryId): array {
            if (!array_key_exists('categoryId', $this->request->getParams())) {
                throw new \DomainException('invalid_category');
            }
            return $this->ledger->setJournalCategory($spaceId, $journalId, $categoryId);
        });
    }
}
