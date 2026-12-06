<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\LedgerService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceJournalList from ResponseDefinitions
 * @psalm-import-type LibreFinanceJournalPosted from ResponseDefinitions
 */
final class JournalController extends ApiController {
    public function __construct(string $appName, IRequest $request, private LedgerService $ledger) {
        parent::__construct($appName, $request);
    }

    /** A new posting or reversal into a closed accounting period is a state conflict. */
    private function posting(callable $callback, int $status = 200): JSONResponse {
        $response = $this->respond($callback, $status);
        $data = $response->getData();
        if ($response->getStatus() === 422 && is_array($data) && ($data['error'] ?? null) === 'fiscal_period_closed') {
            return new JSONResponse($data, 409);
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
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceJournalPosted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Journal posted, or the same request replayed (replayed: true)
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace, account, category or payment method not found
     * 409: Idempotency key reused with different content, concurrent account change, or the date is in a closed accounting period (fiscal_period_closed)
     * 422: Invalid postings, amount, date, memo, notes, key or custom field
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
    ): JSONResponse {
        return $this->posting(
            fn() => $this->ledger->createJournal($spaceId, $debitId, $creditId, $amountMinor, $date, $memo, $externalKey, $categoryId, $customFields, $notesMarkdown, $paymentMethodId),
            201,
        );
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
}
