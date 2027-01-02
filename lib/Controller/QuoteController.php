<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Quotes\QuoteService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IURLGenerator;

/**
 * Quotes of a workspace.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceQuote from ResponseDefinitions
 * @psalm-import-type LibreFinanceQuoteConversion from ResponseDefinitions
 * @psalm-import-type LibreFinanceQuoteInput from ResponseDefinitions
 * @psalm-import-type LibreFinanceQuoteLinkCreated from ResponseDefinitions
 * @psalm-import-type LibreFinanceQuoteList from ResponseDefinitions
 */
final class QuoteController extends ApiController {
    public function __construct(string $appName, IRequest $request, private QuoteService $quotes, private IURLGenerator $urls) {
        parent::__construct($appName, $request);
    }

    /**
     * Quotes, newest first
     *
     * @param int $spaceId Workspace identifier
     * @param string $filter all, open, expiring (valid for at most 7 more days), template, draft, sent, accepted, declined, expired or cancelled
     * @param int $beforeId Only quotes older than this one; 0 starts at the newest
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceQuoteList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: At most 50 quotes
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace not found
     * 422: Invalid filter
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/quotes')]
    public function index(int $spaceId, string $filter = 'all', int $beforeId = 0): JSONResponse {
        return $this->respond(fn() => $this->quotes->list($spaceId, $filter, $beforeId));
    }

    /**
     * One quote with its versions, answers and links
     *
     * Addresses of links are never returned again.
     *
     * @param int $spaceId Workspace identifier
     * @param int $quoteId Quote identifier
     * @param int|null $version Older version to read; null is the current one
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceQuote, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The quote
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or quote not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/quotes/{quoteId}')]
    public function show(int $spaceId, int $quoteId, ?int $version = null): JSONResponse {
        return $this->respond(fn() => $this->quotes->show($spaceId, $quoteId, $version));
    }

    /**
     * Create a draft quote or a template
     *
     * It creates no ledger entry, receivable or stock movement.
     *
     * @param int $spaceId Workspace identifier
     * @param LibreFinanceQuoteInput $quote Content; amounts are calculated by the rules of invoices
     * @param string $number Number, unique in the workspace; empty takes the next one
     * @param bool $template A template only serves to be duplicated
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceQuote, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Created
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or contact not found
     * 409: The number exists
     * 422: Invalid content
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/quotes')]
    public function create(int $spaceId, array $quote, string $number = '', bool $template = false): JSONResponse {
        return $this->respond(fn() => $this->quotes->create($spaceId, $quote, $number, $template), Http::STATUS_CREATED);
    }

    /**
     * Change a draft quote
     *
     * A sent version never changes.
     *
     * @param int $spaceId Workspace identifier
     * @param int $quoteId Quote identifier
     * @param int $expectedRevision Revision last read
     * @param LibreFinanceQuoteInput $quote Content; amounts are calculated by the rules of invoices
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceQuote, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or quote not found
     * 409: The state of the quote does not allow it, or it changed meanwhile
     * 422: Invalid content
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/quotes/{quoteId}')]
    public function update(int $spaceId, int $quoteId, int $expectedRevision, array $quote): JSONResponse {
        return $this->respond(fn() => $this->quotes->update($spaceId, $quoteId, $expectedRevision, $quote));
    }

    /**
     * Duplicate a quote or template into a new draft
     *
     * @param int $spaceId Workspace identifier
     * @param int $quoteId Quote identifier
     * @param bool $template Make a template instead of a quote
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceQuote, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Created
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or quote not found
     * 422: The content is no longer valid, such as an inactive contact or tax rule
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/quotes/{quoteId}/duplicate')]
    public function duplicate(int $spaceId, int $quoteId, bool $template = false): JSONResponse {
        return $this->respond(fn() => $this->quotes->duplicate($spaceId, $quoteId, $template), Http::STATUS_CREATED);
    }

    /**
     * Mark a draft as sent and freeze it
     *
     * It sends no message.
     *
     * @param int $spaceId Workspace identifier
     * @param int $quoteId Quote identifier
     * @param int $expectedRevision Revision last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceQuote, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Sent
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or quote not found
     * 409: The state of the quote does not allow it, or it changed meanwhile, or its totals changed
     * 422: The content is no longer valid
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/quotes/{quoteId}/send')]
    public function send(int $spaceId, int $quoteId, int $expectedRevision): JSONResponse {
        return $this->respond(fn() => $this->quotes->send($spaceId, $quoteId, $expectedRevision));
    }

    /**
     * Start a new version of a sent quote
     *
     * Links of earlier versions stop working.
     *
     * @param int $spaceId Workspace identifier
     * @param int $quoteId Quote identifier
     * @param int $expectedRevision Revision last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceQuote, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The new draft version
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or quote not found
     * 409: The state of the quote does not allow it, or it changed meanwhile
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/quotes/{quoteId}/versions')]
    public function revise(int $spaceId, int $quoteId, int $expectedRevision): JSONResponse {
        return $this->respond(fn() => $this->quotes->revise($spaceId, $quoteId, $expectedRevision));
    }

    /**
     * Cancel a quote
     *
     * @param int $spaceId Workspace identifier
     * @param int $quoteId Quote identifier
     * @param int $expectedRevision Revision last read
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceQuote, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Cancelled
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or quote not found
     * 409: The state of the quote does not allow it, or it changed meanwhile, or it already became an invoice
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/quotes/{quoteId}/cancel')]
    public function cancel(int $spaceId, int $quoteId, int $expectedRevision): JSONResponse {
        return $this->respond(fn() => $this->quotes->cancel($spaceId, $quoteId, $expectedRevision));
    }

    /**
     * Record the answer of the customer
     *
     * @param int $spaceId Workspace identifier
     * @param int $quoteId Quote identifier
     * @param int $expectedRevision Revision last read
     * @param string $answer accepted or declined
     * @param string|null $person Who answered, at most 160 characters
     * @param string|null $note Note, at most 500 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceQuote, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Recorded with the date, the version and the user
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or quote not found
     * 409: The state of the quote does not allow it, or it changed meanwhile
     * 422: Invalid answer
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/quotes/{quoteId}/answer')]
    public function answer(int $spaceId, int $quoteId, int $expectedRevision, string $answer, ?string $person = null, ?string $note = null): JSONResponse {
        return $this->respond(fn() => $this->quotes->answer($spaceId, $quoteId, $expectedRevision, $answer, $person, $note));
    }

    /**
     * Create a private link to the sent version
     *
     * The address is shown only in this answer.
     *
     * @param int $spaceId Workspace identifier
     * @param int $quoteId Quote identifier
     * @param string|null $expiresOn Last day; never after the validity of the quote, which is the default
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceQuoteLinkCreated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The address to give to the customer
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or quote not found
     * 409: The state of the quote does not allow it, or it changed meanwhile, or the limit of links was reached
     * 422: Invalid or past date
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/quotes/{quoteId}/links')]
    public function link(int $spaceId, int $quoteId, ?string $expiresOn = null): JSONResponse {
        return $this->respond(fn() => $this->withUrl($this->quotes->link($spaceId, $quoteId, $expiresOn)), Http::STATUS_CREATED);
    }

    /**
     * Revoke a private link
     *
     * @param int $spaceId Workspace identifier
     * @param int $quoteId Quote identifier
     * @param int $linkId Link identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceQuote, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The link no longer works
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace, quote or link not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/quotes/{quoteId}/links/{linkId}')]
    public function revokeLink(int $spaceId, int $quoteId, int $linkId): JSONResponse {
        return $this->respond(fn() => $this->quotes->revokeLink($spaceId, $quoteId, $linkId));
    }

    /**
     * Turn an accepted quote into a draft invoice
     *
     * Repeating it returns the same invoice. Taxes are the ones of the issue date, so both totals are returned to compare.
     *
     * @param int $spaceId Workspace identifier
     * @param int $quoteId Quote identifier
     * @param string $number Invoice number
     * @param string $issueOn Issue date (YYYY-MM-DD)
     * @param string $dueOn Due date (YYYY-MM-DD)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceQuoteConversion, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The draft invoice, which a person still has to issue
     * 401: Authentication required
     * 403: Capability invoice.manage denied or module disabled
     * 404: Workspace or quote not found
     * 409: The state of the quote does not allow it, or it changed meanwhile, or the invoice number exists
     * 422: Invalid invoice data
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/quotes/{quoteId}/invoice')]
    public function convert(int $spaceId, int $quoteId, string $number, string $issueOn, string $dueOn): JSONResponse {
        return $this->respond(fn() => $this->quotes->convert($spaceId, $quoteId, $number, $issueOn, $dueOn));
    }

    protected function respond(callable $callback, int $successStatus = 200): JSONResponse {
        $response = parent::respond($callback, $successStatus);
        // The base class answers this code of invoices with 422.
        if (($response->getData()['error'] ?? null) === 'invoice_not_found') {
            $response->setStatus(Http::STATUS_NOT_FOUND);
        }
        return $response;
    }

    /** @param array{id:int,token:string,expiresOn:string} $link @return array{id:int,url:string,expiresOn:string} */
    private function withUrl(array $link): array {
        return ['id' => $link['id'], 'url' => $this->urls->linkToRouteAbsolute('librefinance.publicquote.show', ['token' => $link['token']]),
            'expiresOn' => $link['expiresOn']];
    }
}
