<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\PayeeDestinationService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Payment destinations of a contact: the Pix keys and bank accounts the workspace pays it with.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinancePayeeDestination from ResponseDefinitions
 * @psalm-import-type LibreFinancePayeeDestinationList from ResponseDefinitions
 * @psalm-import-type LibreFinancePayeeDestinationPendingList from ResponseDefinitions
 */
final class PayeeDestinationController extends ApiController {
    /** Codes of this domain the shared mapping does not know. */
    private const STATUS = [
        'payee_destination_not_found' => Http::STATUS_NOT_FOUND,
        'connection_not_found' => Http::STATUS_NOT_FOUND,
        'payee_destination_archived' => Http::STATUS_CONFLICT,
        'payee_destination_duplicate' => Http::STATUS_CONFLICT,
        'payee_destination_unconfirmed' => Http::STATUS_CONFLICT,
        'payee_destination_not_pending' => Http::STATUS_CONFLICT,
        'sync_connection_inactive' => Http::STATUS_CONFLICT,
        'payment_rate_limited' => Http::STATUS_TOO_MANY_REQUESTS,
        'payment_provider_unavailable' => Http::STATUS_SERVICE_UNAVAILABLE,
    ];

    public function __construct(string $appName, IRequest $request,
        private PayeeDestinationService $destinations) {
        parent::__construct($appName, $request);
    }

    /**
     * List the payment destinations of a contact. Without payees.read the Pix key, account number and holder tax id are null and only masked values are given
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param bool $includeArchived Also list archived destinations
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePayeeDestinationList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Destinations, preferred first
     * 401: Authentication required
     * 403: Capability contacts.read denied
     * 404: Workspace or contact not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/contacts/{contactId}/payment-destinations')]
    public function index(int $spaceId, int $contactId, bool $includeArchived = false): JSONResponse {
        return $this->answer(fn () => $this->destinations->list($spaceId, $contactId, $includeArchived));
    }

    /**
     * Add a payment destination to a contact: a Pix key, or a bank account for Pix by bank data, TED or a transfer inside the same bank
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param string $method pix_key, pix_account, ted or internal
     * @param ?string $keyType Pix key type (pix_key): cpf, cnpj, email, phone or evp
     * @param ?string $pixKey Pix key (pix_key); punctuation of a CPF/CNPJ and a phone without +55 are accepted
     * @param ?string $ispb ISPB of the bank, 8 digits (required for pix_account and ted)
     * @param ?string $bankCode COMPE bank code, 3 digits (required for ted)
     * @param ?string $branch Branch, 1 to 4 digits, without check digit
     * @param ?string $account Account number, 1 to 20 digits, without check digit
     * @param ?string $accountDigit Account check digit, 1 or 2 characters
     * @param ?string $accountType checking, savings, payment or salary
     * @param ?string $holderName Account holder name, 1 to 140 characters
     * @param ?string $holderTaxId Account holder CPF or CNPJ
     * @param bool $preferred Make it the contact's preferred destination (the first one always is)
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePayeeDestination, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Destination created
     * 401: Authentication required
     * 403: Capability payees.manage denied
     * 404: Workspace or contact not found
     * 409: The contact already has this destination
     * 422: Invalid Pix key (invalid_pix_key) or bank data (invalid_payment_destination)
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contacts/{contactId}/payment-destinations')]
    public function create(int $spaceId, int $contactId, string $method, ?string $keyType = null,
        ?string $pixKey = null, ?string $ispb = null, ?string $bankCode = null, ?string $branch = null,
        ?string $account = null, ?string $accountDigit = null, ?string $accountType = null,
        ?string $holderName = null, ?string $holderTaxId = null, bool $preferred = false): JSONResponse {
        $input = compact('method', 'keyType', 'pixKey', 'ispb', 'bankCode', 'branch', 'account',
            'accountDigit', 'accountType', 'holderName', 'holderTaxId');
        return $this->answer(fn () => $this->destinations->create($spaceId, $contactId, $input, $preferred),
            Http::STATUS_CREATED);
    }

    /**
     * Replace the Pix key or bank account of an active destination. A change clears its verification; a destination sent through the portal that the finance team corrects is confirmed by whoever corrected it
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param int $destinationId Destination identifier
     * @param string $method pix_key, pix_account, ted or internal
     * @param ?string $keyType Pix key type (pix_key): cpf, cnpj, email, phone or evp
     * @param ?string $pixKey Pix key (pix_key)
     * @param ?string $ispb ISPB of the bank, 8 digits
     * @param ?string $bankCode COMPE bank code, 3 digits
     * @param ?string $branch Branch, 1 to 4 digits
     * @param ?string $account Account number, 1 to 20 digits
     * @param ?string $accountDigit Account check digit
     * @param ?string $accountType checking, savings, payment or salary
     * @param ?string $holderName Account holder name
     * @param ?string $holderTaxId Account holder CPF or CNPJ
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePayeeDestination, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Destination updated
     * 401: Authentication required
     * 403: Capability payees.manage denied
     * 404: Workspace, contact or destination not found
     * 409: Destination archived, or the contact already has this destination
     * 422: Invalid Pix key or bank data
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/contacts/{contactId}/payment-destinations/{destinationId}')]
    public function update(int $spaceId, int $contactId, int $destinationId, string $method,
        ?string $keyType = null, ?string $pixKey = null, ?string $ispb = null, ?string $bankCode = null,
        ?string $branch = null, ?string $account = null, ?string $accountDigit = null,
        ?string $accountType = null, ?string $holderName = null, ?string $holderTaxId = null): JSONResponse {
        $input = compact('method', 'keyType', 'pixKey', 'ispb', 'bankCode', 'branch', 'account',
            'accountDigit', 'accountType', 'holderName', 'holderTaxId');
        return $this->answer(fn () => $this->destinations->update($spaceId, $contactId, $destinationId, $input));
    }

    /**
     * Archive a destination. It is kept for history and stops being preferred
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param int $destinationId Destination identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePayeeDestination, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Destination archived (or already archived)
     * 401: Authentication required
     * 403: Capability payees.manage denied
     * 404: Workspace, contact or destination not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/contacts/{contactId}/payment-destinations/{destinationId}')]
    public function archive(int $spaceId, int $contactId, int $destinationId): JSONResponse {
        return $this->answer(fn () => $this->destinations->archive($spaceId, $contactId, $destinationId));
    }

    /**
     * Make a destination the contact's preferred one; any other stops being preferred
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param int $destinationId Destination identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePayeeDestination, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Destination is now preferred
     * 401: Authentication required
     * 403: Capability payees.manage denied
     * 404: Workspace, contact or destination not found
     * 409: Destination archived, or sent through the portal and not confirmed yet (payee_destination_unconfirmed)
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contacts/{contactId}/payment-destinations/{destinationId}/preferred')]
    public function prefer(int $spaceId, int $contactId, int $destinationId): JSONResponse {
        return $this->answer(fn () => $this->destinations->setPreferred($spaceId, $contactId, $destinationId));
    }

    /**
     * Ask a bank who owns a Pix key destination (DICT lookup) and store the holder name and whether the holder's tax id agrees with the contact's. Only providers with the pix_key_lookup capability can; others answer payment_capability_unsupported
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param int $destinationId Destination identifier
     * @param ?int $connectionId Bank connection to ask; by default the first active one that can look keys up
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePayeeDestination, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_SERVICE_UNAVAILABLE, LibreFinanceError, array{}>
     *
     * 200: Verification stored
     * 401: Authentication required
     * 403: Capability payees.manage or bank.read denied, or banking module disabled
     * 404: Workspace, contact, destination or connection not found
     * 409: Destination archived or changed meanwhile, or connection not active
     * 422: Not a Pix key or no provider can look keys up (payment_capability_unsupported), key not found (pix_key_not_found) or access rejected
     * 429: Bank rate limited
     * 503: Bank temporarily unavailable
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contacts/{contactId}/payment-destinations/{destinationId}/verify')]
    public function verify(int $spaceId, int $contactId, int $destinationId, ?int $connectionId = null): JSONResponse {
        return $this->answer(fn () => $this->destinations->verify($spaceId, $contactId, $destinationId, $connectionId));
    }

    /**
     * List the payment details members sent through the portal that wait for the finance team's confirmation, oldest first (at most 200)
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePayeeDestinationPendingList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Destinations waiting for confirmation, in full, with the contact name
     * 401: Authentication required
     * 403: Capability payees.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/payment-destinations/pending')]
    public function pending(int $spaceId): JSONResponse {
        return $this->answer(fn () => $this->destinations->pending($spaceId));
    }

    /**
     * Confirm payment details a member sent through the portal: they become usable for payments and, when the member asked for it, the contact's preferred destination. Confirming confirmed details changes nothing
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param int $destinationId Destination identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePayeeDestination, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Destination confirmed
     * 401: Authentication required
     * 403: Capability payees.manage denied
     * 404: Workspace, contact or destination not found
     * 409: Destination archived or rejected
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contacts/{contactId}/payment-destinations/{destinationId}/confirm')]
    public function confirm(int $spaceId, int $contactId, int $destinationId): JSONResponse {
        return $this->answer(fn () => $this->destinations->confirm($spaceId, $contactId, $destinationId));
    }

    /**
     * Reject payment details a member sent through the portal that wait for confirmation: they are archived with the reason
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param int $destinationId Destination identifier
     * @param string $reason Why the details were rejected, 1 to 255 characters (kept for the finance team)
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePayeeDestination, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Destination rejected and archived
     * 401: Authentication required
     * 403: Capability payees.manage denied
     * 404: Workspace, contact or destination not found
     * 409: Destination archived, or not waiting for confirmation (payee_destination_not_pending)
     * 422: Missing or invalid reason (payee_rejection_reason_invalid)
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contacts/{contactId}/payment-destinations/{destinationId}/reject')]
    public function reject(int $spaceId, int $contactId, int $destinationId, string $reason = ''): JSONResponse {
        return $this->answer(fn () => $this->destinations->reject($spaceId, $contactId, $destinationId, $reason));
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
