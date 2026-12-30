<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\CardService;
use OCA\LibreFinance\Service\ConversationService;
use OCA\LibreFinance\Service\RecordService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Links between a record and other Nextcloud apps.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceRecord from ResponseDefinitions
 * @psalm-import-type LibreFinanceConversations from ResponseDefinitions
 * @psalm-import-type LibreFinanceCards from ResponseDefinitions
 */
final class RecordController extends ApiController {
    public function __construct(string $appName, IRequest $request, private RecordService $records, private ConversationService $conversations,
        private CardService $cards) {
        parent::__construct($appName, $request);
    }

    /**
     * Read what identifies an invoice, payable or receivable, for its link
     *
     * @param int $spaceId Workspace identifier
     * @param string $record invoice-<id> or obligation-<id>
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceRecord, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Number, status and due date
     * 401: Authentication required
     * 403: Reading denied or module disabled
     * 404: Workspace or record not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/records/{record}')]
    public function show(int $spaceId, string $record): JSONResponse {
        return $this->respond(fn(): array => $this->records->read($spaceId, $record));
    }

    /**
     * List the Talk conversations of a record that the caller was chosen for
     *
     * @param int $spaceId Workspace identifier
     * @param string $record invoice-<id> or obligation-<id>
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceConversations, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Conversations, and whether the caller can start one
     * 401: Authentication required
     * 403: Reading denied or module disabled
     * 404: Workspace or record not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/records/{record}/conversations')]
    public function conversations(int $spaceId, string $record): JSONResponse {
        return $this->respond(fn(): array => $this->conversations->list($spaceId, $record));
    }

    /**
     * Start a Talk conversation about a record
     *
     * @param int $spaceId Workspace identifier
     * @param string $record invoice-<id> or obligation-<id>
     * @param list<string> $people User ids of other people, each with access to the record
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceConversations, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Conversation created
     * 401: Authentication required
     * 403: Reading denied or module disabled
     * 404: Workspace or record not found
     * 422: Talk unavailable, or a person without access
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/records/{record}/conversations')]
    public function start(int $spaceId, string $record, array $people = []): JSONResponse {
        return $this->respond(fn(): array => $this->conversations->start($spaceId, $record, $people));
    }

    /**
     * Forget the link of a conversation that the caller started; it stays in Talk
     *
     * @param int $spaceId Workspace identifier
     * @param string $record invoice-<id> or obligation-<id>
     * @param int $id Link identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceConversations, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Link removed
     * 401: Authentication required
     * 403: Reading denied or module disabled
     * 404: Workspace or record not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/records/{record}/conversations/{id}')]
    public function unlink(int $spaceId, string $record, int $id): JSONResponse {
        return $this->respond(fn(): array => $this->conversations->unlink($spaceId, $record, $id));
    }

    /**
     * List the numbers of the Deck cards linked to a record
     *
     * @param int $spaceId Workspace identifier
     * @param string $record invoice-<id> or obligation-<id>
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCards, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Linked cards, and whether the caller can use Deck. Deck itself decides who reads each card
     * 401: Authentication required
     * 403: Reading denied or module disabled
     * 404: Workspace, record or link not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/records/{record}/cards')]
    public function cards(int $spaceId, string $record): JSONResponse {
        return $this->respond(fn(): array => $this->cards->list($spaceId, $record));
    }

    /**
     * Link a Deck card to a record; linking it again changes nothing
     *
     * @param int $spaceId Workspace identifier
     * @param string $record invoice-<id> or obligation-<id>
     * @param int $boardId Board of the card
     * @param int $stackId List of the card
     * @param int $cardId Card identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCards, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Card linked
     * 401: Authentication required
     * 403: Reading denied or module disabled
     * 404: Workspace, record or link not found
     * 422: Invalid number
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/records/{record}/cards')]
    public function linkCard(int $spaceId, string $record, int $boardId, int $stackId, int $cardId): JSONResponse {
        return $this->respond(fn(): array => $this->cards->link($spaceId, $record, $boardId, $stackId, $cardId));
    }

    /**
     * Forget the link of a card; the card stays in Deck
     *
     * @param int $spaceId Workspace identifier
     * @param string $record invoice-<id> or obligation-<id>
     * @param int $id Link identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCards, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Link removed
     * 401: Authentication required
     * 403: Reading denied or module disabled
     * 404: Workspace, record or link not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/records/{record}/cards/{id}')]
    public function unlinkCard(int $spaceId, string $record, int $id): JSONResponse {
        return $this->respond(fn(): array => $this->cards->unlink($spaceId, $record, $id));
    }
}
