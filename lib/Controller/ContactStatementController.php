<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\Domain\Statements\ContactStatementService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/**
 * Statement of account of a customer or supplier.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceContactStatement from ResponseDefinitions
 * @psalm-import-type LibreFinanceMail from ResponseDefinitions
 * @psalm-import-type LibreFinanceMailList from ResponseDefinitions
 */
final class ContactStatementController extends ApiController {
    public function __construct(string $appName, IRequest $request, private ContactStatementService $statements) {
        parent::__construct($appName, $request);
    }

    /**
     * Statement of account of one contact in a period
     *
     * One account per currency, never added together. The closing balance is what the documents have open on the last day.
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param string $from First day (YYYY-MM-DD)
     * @param string $through Last day (YYYY-MM-DD)
     * @param string $direction receivable (as a customer) or payable (as a supplier)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContactStatement, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Previous balance, entries with the running balance, and the open documents
     * 401: Authentication required
     * 403: Capability obligations.read or contacts.read denied, or module disabled
     * 404: Workspace or contact not found
     * 409: The payments of a document do not add up (statement_inconsistent)
     * 422: Invalid period, direction or language, or a period with too many lines
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/contacts/{contactId}/statement')]
    public function show(int $spaceId, int $contactId, string $from, string $through, string $direction = 'receivable'): JSONResponse {
        return $this->respond(fn() => $this->statements->statement($spaceId, $contactId, $direction, $from, $through));
    }

    /**
     * The statement as a PDF
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param string $from First day (YYYY-MM-DD)
     * @param string $through Last day (YYYY-MM-DD)
     * @param string $direction receivable (as a customer) or payable (as a supplier)
     * @param string|null $language pt_BR or en; null uses the contact's or the workspace's language
     * @return DataDownloadResponse<Http::STATUS_OK, 'application/pdf', array{Cache-Control: string, Content-Disposition: string, X-Content-Type-Options: string}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: The PDF; nothing is stored
     * 401: Authentication required
     * 403: Capability obligations.read, contacts.read or reports.export denied, or module disabled
     * 404: Workspace or contact not found
     * 409: The payments of a document do not add up (statement_inconsistent), or no PDF library
     * 422: Invalid period, direction or language, or a period with too many lines
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/contacts/{contactId}/statement/pdf')]
    public function pdf(int $spaceId, int $contactId, string $from, string $through, string $direction = 'receivable',
        ?string $language = null): Response {
        try {
            $file = $this->statements->pdf($spaceId, $contactId, $direction, $from, $through, $language);
        } catch (DomainException $e) {
            return $this->respond(static fn() => throw $e);
        }
        $response = new DataDownloadResponse($file['content'], $file['name'], 'application/pdf');
        $response->addHeader('Cache-Control', 'private, no-store');
        $response->addHeader('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    /**
     * Statements sent to a contact, newest first
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMailList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: sent means that the e-mail server accepted the message, never that it was read
     * 401: Authentication required
     * 403: Capability invoice.read denied or module disabled
     * 404: Workspace or contact not found
     * 422: Invalid request
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/contacts/{contactId}/statement/mails')]
    public function mails(int $spaceId, int $contactId): JSONResponse {
        return $this->respond(fn() => $this->statements->mails($spaceId, $contactId));
    }

    /**
     * Send the statement as a PDF to the contact's registered address
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param string $from First day (YYYY-MM-DD)
     * @param string $through Last day (YYYY-MM-DD)
     * @param string $requestKey One key per click, 12 to 64 characters of A-Z a-z 0-9 _ . : -
     * @param string $direction receivable (as a customer) or payable (as a supplier)
     * @param string|null $language pt_BR or en; null uses the contact's or the workspace's language
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceMail, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: The history entry; status says sent or failed. The same request key never sends twice
     * 401: Authentication required
     * 403: Capability invoice.manage or reports.export denied, or module disabled
     * 404: Workspace or contact not found
     * 409: No registered address, the daily limit, or payments that do not add up
     * 422: Invalid period, direction or language, or a period with too many lines, or an invalid key or address
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contacts/{contactId}/statement/mails')]
    public function send(int $spaceId, int $contactId, string $from, string $through, string $requestKey,
        string $direction = 'receivable', ?string $language = null): JSONResponse {
        return $this->respond(fn() => $this->statements->send($spaceId, $contactId, $direction, $from, $through, $language, $requestKey),
            Http::STATUS_CREATED);
    }
}
