<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\JournalTemplateService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Journal entries of several lines and their templates.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceJournalPosted from ResponseDefinitions
 * @psalm-import-type LibreFinanceEntryTemplate from ResponseDefinitions
 * @psalm-import-type LibreFinanceEntryTemplateList from ResponseDefinitions
 */
final class JournalEntryController extends ApiController {
    private const STATUS = ['entry_template_not_found' => 404, 'account_not_found' => 404, 'category_not_found' => 404,
        'entry_template_limit' => 409, 'concurrent_change' => 409, 'fiscal_period_closed' => 409];

    public function __construct(string $appName, IRequest $request, private JournalTemplateService $entries) {
        parent::__construct($appName, $request);
    }

    private function run(callable $callback, int $status = 200): JSONResponse {
        $response = $this->respond($callback, $status);
        $code = $response->getStatus() === 422 ? (string)($response->getData()['error'] ?? '') : '';
        return isset(self::STATUS[$code]) ? new JSONResponse($response->getData(), self::STATUS[$code]) : $response;
    }

    /**
     * Post a journal entry of several lines
     *
     * Debits and credits must be equal. The entry is final: it is corrected by reversing it.
     *
     * @param int $spaceId Workspace identifier
     * @param string $date Effective date (YYYY-MM-DD)
     * @param string $memo Description, 1 to 255 characters
     * @param list<array{accountId: int, debitMinor?: int, creditMinor?: int}> $lines 2 to 50 lines, each with a debit or a credit in minor units
     * @param string $operationKey Idempotency key, 12 to 64 characters of A-Z a-z 0-9 _ . : -
     * @param ?int $categoryId Category linked to one of the accounts
     * @param array<string, string|int|float|bool|null> $customFields Custom field values keyed by field identifier
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceJournalPosted, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Entry posted, or the same request replayed (replayed: true)
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace, account or category not found
     * 409: Key reused with other content, concurrent account change or closed accounting period
     * 422: Invalid date, description, key, custom field or line, or debits and credits differ
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/journal-entries')]
    public function create(int $spaceId, string $date, string $memo, array $lines, string $operationKey, ?int $categoryId = null,
        array $customFields = []): JSONResponse {
        return $this->run(fn() => $this->entries->post($spaceId, $date, $memo, $lines, $operationKey, $categoryId, $customFields), 201);
    }

    /**
     * Templates of journal entries
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEntryTemplateList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Templates by name
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/journal-templates')]
    public function index(int $spaceId): JSONResponse {
        return $this->run(fn() => $this->entries->list($spaceId));
    }

    /**
     * Save a template of a journal entry
     *
     * A template posts nothing.
     *
     * @param int $spaceId Workspace identifier
     * @param string $name Name, 1 to 120 characters
     * @param string $memo Description that fills in the entry, up to 255 characters
     * @param list<array{accountId: int, side: string, amountMinor?: int}> $lines 2 to 50 lines; side is debit or credit, and an amount that is absent or zero is typed when the template is used
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceEntryTemplate, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 201: Template
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace or account not found
     * 409: The workspace has too many templates
     * 422: Invalid name, description or line
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/journal-templates')]
    public function save(int $spaceId, string $name, string $memo, array $lines): JSONResponse {
        return $this->run(fn() => $this->entries->create($spaceId, $name, $memo, $lines), 201);
    }

    /**
     * Change a template of a journal entry
     *
     * Entries made from it do not change.
     *
     * @param int $spaceId Workspace identifier
     * @param int $templateId Template identifier
     * @param int $expectedRevision Revision last read
     * @param string $name Name, 1 to 120 characters
     * @param string $memo Description that fills in the entry, up to 255 characters
     * @param list<array{accountId: int, side: string, amountMinor?: int}> $lines 2 to 50 lines; side is debit or credit, and an amount that is absent or zero is typed when the template is used
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceEntryTemplate, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Template
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace, template or account not found
     * 409: The template changed meanwhile
     * 422: Invalid name, description or line
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/journal-templates/{templateId}')]
    public function update(int $spaceId, int $templateId, int $expectedRevision, string $name, string $memo, array $lines): JSONResponse {
        return $this->run(fn() => $this->entries->update($spaceId, $templateId, $expectedRevision, $name, $memo, $lines));
    }

    /**
     * Delete a template of a journal entry
     *
     * Entries made from it stay.
     *
     * @param int $spaceId Workspace identifier
     * @param int $templateId Template identifier
     * @param int $expectedRevision Revision last read
     * @return JSONResponse<Http::STATUS_OK, array{id: int, deleted: bool}, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Template deleted
     * 401: Authentication required
     * 403: Capability ledger.post denied
     * 404: Workspace or template not found
     * 409: The template changed meanwhile
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/spaces/{spaceId}/journal-templates/{templateId}')]
    public function delete(int $spaceId, int $templateId, int $expectedRevision): JSONResponse {
        return $this->run(fn() => $this->entries->delete($spaceId, $templateId, $expectedRevision));
    }
}
