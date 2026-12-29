<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\CustomFieldService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceCustomField from ResponseDefinitions
 * @psalm-import-type LibreFinanceCustomFieldList from ResponseDefinitions
 * @psalm-import-type LibreFinanceCustomFieldValuesUpdated from ResponseDefinitions
 */
final class CustomFieldController extends ApiController {
    public function __construct(string $appName, IRequest $request, private CustomFieldService $fields) {
        parent::__construct($appName, $request);
    }
    /**
     * List the company custom-field definitions
     *
     * Readers below the manager role receive only active API-visible fields.
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCustomFieldList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Field definitions with the supported entities and types
     * 401: Authentication required
     * 403: Capability custom_fields.read denied
     * 404: Workspace not found
     * 422: Too many field definitions
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/company-fields')]
    public function index(int $spaceId): JSONResponse {
        return $this->respond(fn() => $this->fields->list($spaceId));
    }
    /**
     * Create a company custom-field definition
     *
     * @param int $spaceId Workspace identifier
     * @param string $key Field key, lower-case, 2 to 40 characters
     * @param string $label Field label, 1 to 100 characters
     * @param string $type Field type
     * @param bool $required Whether a value is required
     * @param list<string> $options Options of a select field (1 to 15 entries); must be empty for other types
     * @param bool $visible Whether the field is shown in the interface
     * @param ?string $help Optional help text, up to 255 characters
     * @param int $sortOrder Sort order, 0 to 9999
     * @param int $columnSpan Column span, 6 or 12
     * @param ?bool $apiVisible Whether non-manager API readers see the field; defaults to visible
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCustomField, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Field definition created
     * 401: Authentication required
     * 403: Capability custom_fields.manage denied
     * 404: Workspace not found
     * 409: Field key already used for the entity
     * 422: Invalid field definition or field limit reached
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/company-fields')]
    public function create(int $spaceId, string $key, string $label, string $type,
        bool $required = false, array $options = [], bool $visible = true,
        ?string $help = null, int $sortOrder = 0, int $columnSpan = 12,
        ?bool $apiVisible = null): JSONResponse {
        return $this->respond(fn() => $this->fields->create($spaceId, $key, $label,
            $type, $required, $options, 'company', $visible, $help, $sortOrder, $columnSpan, $apiVisible), 201);
    }
    /**
     * Update a company custom-field definition (key and type never change)
     *
     * @param int $spaceId Workspace identifier
     * @param int $fieldId Field identifier
     * @param string $label Field label, 1 to 100 characters
     * @param bool $required Whether a value is required
     * @param bool $active Whether the field stays active
     * @param ?bool $visible Optional visibility; omitted keeps the stored value
     * @param ?string $help Optional help text; omitted keeps the stored value
     * @param ?int $sortOrder Optional sort order; omitted keeps the stored value
     * @param ?int $columnSpan Optional column span; omitted keeps the stored value
     * @param ?bool $apiVisible Optional API visibility; omitted keeps the stored value
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCustomField, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Field definition updated
     * 401: Authentication required
     * 403: Capability custom_fields.manage denied
     * 404: Workspace or field not found
     * 409: The field belongs to a module app (module_field_locked)
     * 422: Invalid field definition
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/company-fields/{fieldId}')]
    public function update(int $spaceId, int $fieldId, string $label,
        bool $required = false, bool $active = true, ?bool $visible = null,
        ?string $help = null, ?int $sortOrder = null, ?int $columnSpan = null,
        ?bool $apiVisible = null): JSONResponse {
        return $this->respond(fn() => $this->fields->update($spaceId, $fieldId,
            $label, $required, $active, 'company', $visible, $help, $sortOrder, $columnSpan, $apiVisible));
    }
    /**
     * List the custom-field definitions of an entity kind
     *
     * @param int $spaceId Workspace identifier
     * @param string $entityKind Entity kind: company, contact, item, journal, invoice, bill, invoice_line or bill_line (items of a document carry only module fields)
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCustomFieldList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Field definitions with the supported entities and types
     * 401: Authentication required
     * 403: Capability custom_fields.read denied
     * 404: Workspace not found
     * 422: Unsupported entity kind or too many field definitions
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/custom-fields/{entityKind}')]
    public function indexForEntity(int $spaceId, string $entityKind): JSONResponse {
        return $this->respond(fn() => $this->fields->list($spaceId, $entityKind));
    }
    /**
     * Create a custom-field definition for an entity kind
     *
     * @param int $spaceId Workspace identifier
     * @param string $entityKind Entity kind: company, contact, item, journal, invoice or bill
     * @param string $key Field key, lower-case, 2 to 40 characters
     * @param string $label Field label, 1 to 100 characters
     * @param string $type Field type
     * @param bool $required Whether a value is required
     * @param list<string> $options Options of a select field (1 to 15 entries); must be empty for other types
     * @param bool $visible Whether the field is shown in the interface
     * @param ?string $help Optional help text, up to 255 characters
     * @param int $sortOrder Sort order, 0 to 9999
     * @param int $columnSpan Column span, 6 or 12
     * @param ?bool $apiVisible Whether non-manager API readers see the field; defaults to visible
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceCustomField, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Field definition created
     * 401: Authentication required
     * 403: Capability custom_fields.manage denied
     * 404: Workspace not found
     * 409: Field key already used for the entity
     * 422: Unsupported entity kind, invalid field definition or field limit reached
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/custom-fields/{entityKind}')]
    public function createForEntity(int $spaceId, string $entityKind,
        string $key, string $label, string $type, bool $required = false,
        array $options = [], bool $visible = true, ?string $help = null,
        int $sortOrder = 0, int $columnSpan = 12,
        ?bool $apiVisible = null): JSONResponse {
        return $this->respond(fn() => $this->fields->create($spaceId, $key, $label,
            $type, $required, $options, $entityKind, $visible, $help, $sortOrder, $columnSpan, $apiVisible), 201);
    }
    /**
     * Update a custom-field definition of an entity kind (key and type never change)
     *
     * @param int $spaceId Workspace identifier
     * @param string $entityKind Entity kind: company, contact, item, journal, invoice or bill
     * @param int $fieldId Field identifier
     * @param string $label Field label, 1 to 100 characters
     * @param bool $required Whether a value is required
     * @param bool $active Whether the field stays active
     * @param ?bool $visible Optional visibility; omitted keeps the stored value
     * @param ?string $help Optional help text; omitted keeps the stored value
     * @param ?int $sortOrder Optional sort order; omitted keeps the stored value
     * @param ?int $columnSpan Optional column span; omitted keeps the stored value
     * @param ?bool $apiVisible Optional API visibility; omitted keeps the stored value
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCustomField, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Field definition updated
     * 401: Authentication required
     * 403: Capability custom_fields.manage denied
     * 404: Workspace or field not found
     * 409: The field belongs to a module app (module_field_locked)
     * 422: Unsupported entity kind or invalid field definition
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/custom-fields/{entityKind}/{fieldId}')]
    public function updateForEntity(int $spaceId, string $entityKind, int $fieldId,
        string $label, bool $required = false, bool $active = true,
        ?bool $visible = null, ?string $help = null,
        ?int $sortOrder = null, ?int $columnSpan = null,
        ?bool $apiVisible = null): JSONResponse {
        return $this->respond(fn() => $this->fields->update($spaceId, $fieldId,
            $label, $required, $active, $entityKind, $visible, $help, $sortOrder, $columnSpan, $apiVisible));
    }
    /**
     * Set the values of module fields beside an existing record
     *
     * For fields that a module app owns (ownerApp): beside a posted movement, an issued document,
     * one of its items or a contact, never changing amounts or postings. Workspace fields are
     * filled in through the record's own form.
     *
     * @param int $spaceId Workspace identifier
     * @param string $entityKind Entity kind: company, contact, item, journal, invoice, bill, invoice_line or bill_line
     * @param int $entityId Record identifier (an invoice line identifier for the items)
     * @param array<string, mixed> $values Values by field identifier (1 to 30); null clears
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceCustomFieldValuesUpdated, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Values saved; the record's values the reader sees
     * 401: Authentication required
     * 403: Capability custom_fields.submit or the record's write capability denied
     * 404: Workspace, record (a removed draft included) or module field not found
     * 422: Unsupported entity kind, invalid value, a movement the field does not apply to (custom_field_not_applicable) or archived document history (invoice_archived)
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/custom-fields/{entityKind}/values/{entityId}')]
    public function setValues(int $spaceId, string $entityKind, int $entityId, array $values = []): JSONResponse {
        return $this->respond(fn() => $this->fields->setModuleValues($spaceId, $entityKind, $entityId, $values));
    }
}
