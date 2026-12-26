<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\AttributedCustomerService;
use OCA\LibreFinance\Service\CatalogService;
use OCA\LibreFinance\Service\ContactMergeService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCustomValuesInput from ResponseDefinitions
 * @psalm-import-type LibreFinanceContact from ResponseDefinitions
 * @psalm-import-type LibreFinanceContactList from ResponseDefinitions
 * @psalm-import-type LibreFinanceContactMerge from ResponseDefinitions
 */
final class ContactController extends ApiController {
    public function __construct(string $appName, IRequest $request, private CatalogService $catalog,
        private ContactMergeService $merges) {
        parent::__construct($appName, $request);
    }

    /**
     * List the contacts of a workspace, 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param int $afterId Cursor: only contacts with a greater identifier
     * @param string $search Optional name substring, up to 120 characters
     * @param string $kind Kind filter: all, customer (also customer and supplier), vendor (also customer and supplier), both or payee
     * @param string $status Status filter: all, active or archived
     * @param string $account Nextcloud account filter: all, linked or unlinked
     * @param string $address Billing address filter: all, complete (street, city, state and postal code) or incomplete
     * @param string $document Tax identifier filter: all, cpf, cnpj or none
     * @param string $exclude Comma-separated filters to invert (is not): kind
     * @param string $order Page order: id (the default), name_asc, name_desc, kind_asc, kind_desc, email_asc, email_desc, tax_id_asc, tax_id_desc, city_asc, city_desc (billing address), active_asc or active_desc
     * @param string $afterKey Cursor for the name and kind orders: nextAfterKey of the previous page, sent with afterId
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContactList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of contacts
     * 401: Authentication required
     * 403: Capability contacts.read denied
     * 404: Workspace not found
     * 422: Invalid search or filter
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/contacts')]
    public function index(int $spaceId, int $afterId = 0, string $search = '', string $kind = 'all',
        string $status = 'all', string $account = 'all', string $address = 'all',
        string $document = 'all', string $exclude = '', string $order = 'id', string $afterKey = ''): JSONResponse {
        // Named explicitly: an arrow function does not capture variables that compact() names.
        $filters = ['kind' => $kind, 'status' => $status, 'account' => $account, 'address' => $address,
            'document' => $document];
        return $this->respond(fn(): array => $this->catalog->contacts($spaceId, $afterId, $search, $filters, $exclude,
            $order, $afterKey));
    }

    /**
     * Create a contact
     *
     * @param int $spaceId Workspace identifier
     * @param string $name Contact name
     * @param string $kind Contact kind: customer, vendor or both
     * @param ?string $email Optional e-mail address
     * @param ?string $taxId Optional tax identifier
     * @param LibreFinanceCustomValuesInput $customFields Custom-field values keyed by field identifier
     * @param array<string, (?string)|array<string, ?string>> $profile Optional profile: contactPerson, phone, website, billingAddress, shippingAddress
     * @param ?string $userId Optional Nextcloud account of the contact, whose photo represents it
     * @param ?int $defaultAttributedContactId Optional customer whose cost this supplier's new bills are by default
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceContact, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Contact created
     * 401: Authentication required
     * 403: Capability contacts.manage denied
     * 404: Workspace or Nextcloud account not found
     * 422: Invalid name, kind, e-mail, tax identifier, profile or custom-field value
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contacts')]
    public function create(int $spaceId, string $name, string $kind = 'customer',
        ?string $email = null, ?string $taxId = null, array $customFields = [], array $profile = [], ?string $userId = null,
        ?int $defaultAttributedContactId = null): JSONResponse {
        return $this->respond(fn(): array => $this->catalog->createContact(
            $spaceId, $name, $kind, $email, $taxId, $customFields, $profile, true, $userId,
            $this->rawDefaultAttributedContact()[1],
        ), 201);
    }

    /**
     * Update a contact; an omitted active flag leaves the lifecycle unchanged
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Contact identifier
     * @param string $name Contact name
     * @param string $kind Contact kind: customer, vendor or both
     * @param ?string $email Optional e-mail address
     * @param ?string $taxId Optional tax identifier
     * @param ?bool $active Optional lifecycle flag
     * @param LibreFinanceCustomValuesInput $customFields Custom-field values keyed by field identifier
     * @param array<string, (?string)|array<string, ?string>> $profile Optional profile: contactPerson, phone, website, billingAddress, shippingAddress
     * @param ?string $userId Nextcloud account of the contact; omitted leaves it unchanged, empty removes it
     * @param ?int $defaultAttributedContactId Customer whose cost this supplier's new bills are by default; omitted leaves it unchanged, null removes it
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContact, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Contact updated
     * 401: Authentication required
     * 403: Capability contacts.manage denied
     * 404: Workspace, contact or Nextcloud account not found
     * 422: Invalid name, kind, e-mail, tax identifier, profile, custom-field value or default attributed customer
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/contacts/{contactId}')]
    public function update(int $spaceId, int $contactId, string $name, string $kind,
        ?string $email = null, ?string $taxId = null, ?bool $active = null, array $customFields = [], array $profile = [], ?string $userId = null,
        ?int $defaultAttributedContactId = null): JSONResponse {
        return $this->respond(function () use ($spaceId, $contactId, $name, $kind, $email, $taxId, $active, $customFields, $profile, $userId): array {
            [$given, $default] = $this->rawDefaultAttributedContact();
            return $this->catalog->updateContact(
                $spaceId, $contactId, $name, $kind, $email, $taxId, $active, $customFields, $profile, $userId,
                $given, $default,
            );
        });
    }

    /**
     * Whether the request names the supplier's default attributed customer, and which one (null for
     * none), validated from the raw value so a malformed one is refused instead of becoming 0.
     *
     * @return array{0:bool,1:?int}
     */
    private function rawDefaultAttributedContact(): array {
        $params = $this->request->getParams();
        if (!array_key_exists('defaultAttributedContactId', $params)) {
            return [false, null];
        }
        return [true, AttributedCustomerService::parseId($params['defaultAttributedContactId'])];
    }

    /**
     * Merge duplicate contacts into one
     *
     * Documents, obligations, payments, portal access, import mappings and module records of the
     * merged contacts move to the kept contact, which takes their data where its own is empty; the
     * merged contacts are then deleted. Contacts linked to different Nextcloud accounts are not merged.
     *
     * @param int $spaceId Workspace identifier
     * @param int $contactId Identifier of the contact that is kept
     * @param list<int> $contactIds Identifiers of the contacts merged into it, 1 to 50
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceContactMerge, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Contacts merged
     * 401: Authentication required
     * 403: Capability contacts.manage denied
     * 404: Workspace or contact not found
     * 422: No contact to merge, too many, or contacts linked to different accounts
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/contacts/{contactId}/merge')]
    public function merge(int $spaceId, int $contactId, array $contactIds = []): JSONResponse {
        return $this->respond(fn(): array => $this->merges->merge($spaceId, $contactId, $contactIds));
    }
}
