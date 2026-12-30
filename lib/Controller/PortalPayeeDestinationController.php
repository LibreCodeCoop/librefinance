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
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * "Meus dados de pagamento" in the portal: a Nextcloud account granted the portal view of a contact keeps the
 * Pix keys and bank accounts the workspace pays that contact with. Only that contact, only masked values, and
 * nothing sent here pays before the finance team confirms it. A grant is not a membership: every other
 * endpoint still refuses the account.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinancePortalPayeeDestination from ResponseDefinitions
 * @psalm-import-type LibreFinancePortalPayeeDestinationList from ResponseDefinitions
 */
final class PortalPayeeDestinationController extends ApiController {
    /** Codes of this domain the shared mapping does not know. */
    private const STATUS = [
        'payee_destination_not_found' => Http::STATUS_NOT_FOUND,
        'payee_destination_archived' => Http::STATUS_CONFLICT,
        'payee_destination_duplicate' => Http::STATUS_CONFLICT,
        'portal_destination_limit' => Http::STATUS_CONFLICT,
        'portal_destination_read_only' => Http::STATUS_CONFLICT,
        'payee_destination_unconfirmed' => Http::STATUS_CONFLICT,
    ];

    public function __construct(string $appName, IRequest $request,
        private PayeeDestinationService $destinations) {
        parent::__construct($appName, $request);
    }

    /**
     * List the payment details of a contact the caller was granted in the portal, masked, preferred first
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Granted contact
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePortalPayeeDestinationList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Active destinations with their confirmation status (confirmed or pending)
     * 401: Authentication required
     * 404: No grant of the caller for this contact
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/portal/spaces/{spaceId}/contacts/{contactId}/payment-destinations')]
    public function index(int $spaceId, int $contactId): JSONResponse {
        return $this->answer(fn () => $this->destinations->portalList($spaceId, $contactId));
    }

    /**
     * Send payment details for a contact the caller was granted in the portal
     *
     * A Pix key, or a bank account for Pix by bank data, TED or a transfer inside the same bank. A bank account's holder CPF/CNPJ, and a CPF or CNPJ Pix key, must be the contact's own. The details wait for the finance team's confirmation and pay nothing before it.
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Granted contact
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
     * @param ?string $holderTaxId Account holder CPF or CNPJ: the contact's own
     * @param bool $preferred Be paid with these details once the finance team confirms them
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinancePortalPayeeDestination, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Sent; waiting for confirmation
     * 401: Authentication required
     * 404: No grant of the caller for this contact
     * 409: The contact already has these details, or too many details wait for confirmation (portal_destination_limit)
     * 422: Invalid Pix key (invalid_pix_key) or bank data (invalid_payment_destination), or a CPF/CNPJ that is not the contact's (payee_holder_tax_id_mismatch)
     *
     * More than 20 requests an hour per account are refused by Nextcloud's rate limit (429).
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 3600)]
    #[FrontpageRoute(verb: 'POST', url: '/api/portal/spaces/{spaceId}/contacts/{contactId}/payment-destinations')]
    public function create(int $spaceId, int $contactId, string $method, ?string $keyType = null,
        ?string $pixKey = null, ?string $ispb = null, ?string $bankCode = null, ?string $branch = null,
        ?string $account = null, ?string $accountDigit = null, ?string $accountType = null,
        ?string $holderName = null, ?string $holderTaxId = null, bool $preferred = false): JSONResponse {
        $input = compact('method', 'keyType', 'pixKey', 'ispb', 'bankCode', 'branch', 'account',
            'accountDigit', 'accountType', 'holderName', 'holderTaxId');
        return $this->answer(fn () => $this->destinations->portalCreate($spaceId, $contactId, $input, $preferred),
            Http::STATUS_CREATED);
    }

    /**
     * Ask to be paid with one of the payment details of a contact the caller was granted
     *
     * Confirmed details become preferred at once; details waiting for confirmation become preferred when the finance team confirms them.
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Granted contact
     * @param int $destinationId Destination identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePortalPayeeDestination, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Preferred, or preference waiting for the confirmation
     * 401: Authentication required
     * 404: No grant of the caller for this contact, or no such destination of the contact
     * 409: Destination archived
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 3600)]
    #[FrontpageRoute(verb: 'POST', url: '/api/portal/spaces/{spaceId}/contacts/{contactId}/payment-destinations/{destinationId}/preferred')]
    public function prefer(int $spaceId, int $contactId, int $destinationId): JSONResponse {
        return $this->answer(fn () => $this->destinations->portalPrefer($spaceId, $contactId, $destinationId));
    }

    /**
     * Confirm that payment details of a contact the caller was granted are still correct
     *
     * Recorded with the date and the account, and audited. Details waiting for the finance team cannot be confirmed: they need nothing more from the member.
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Granted contact
     * @param int $destinationId Destination identifier
     * @param int $updatedAt updatedAt of the details as the member reviewed them (from the list); changed details are not confirmed
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePortalPayeeDestination, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Confirmed by the member
     * 401: Authentication required
     * 404: No grant of the caller for this contact, or no such destination of the contact
     * 409: Destination archived, waiting for the finance team (payee_destination_unconfirmed), or changed since it was reviewed (concurrent_change)
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 3600)]
    #[FrontpageRoute(verb: 'POST', url: '/api/portal/spaces/{spaceId}/contacts/{contactId}/payment-destinations/{destinationId}/confirm')]
    public function confirm(int $spaceId, int $contactId, int $destinationId, int $updatedAt): JSONResponse {
        return $this->answer(fn () => $this->destinations->portalConfirm($spaceId, $contactId, $destinationId, $updatedAt));
    }

    /**
     * Archive payment details the caller sent through the portal for a contact they were granted
     *
     * Details the finance team entered are archived by the finance team.
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Granted contact
     * @param int $destinationId Destination identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePortalPayeeDestination, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Archived
     * 401: Authentication required
     * 404: No grant of the caller for this contact, or no such destination of the contact
     * 409: Already archived, or entered by the finance team (portal_destination_read_only)
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 3600)]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/portal/spaces/{spaceId}/contacts/{contactId}/payment-destinations/{destinationId}')]
    public function archive(int $spaceId, int $contactId, int $destinationId): JSONResponse {
        return $this->answer(fn () => $this->destinations->portalArchive($spaceId, $contactId, $destinationId));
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
