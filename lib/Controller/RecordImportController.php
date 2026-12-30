<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\Domain\Records\RecordImportService;
use OCA\LibreFinance\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Contacts and catalog items from a CSV spreadsheet and back.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceSheetPreview from ResponseDefinitions
 * @psalm-import-type LibreFinanceSheetDecision from ResponseDefinitions
 * @psalm-import-type LibreFinanceSheetResult from ResponseDefinitions
 */
final class RecordImportController extends ApiController {
    public function __construct(string $appName, IRequest $request, private RecordImportService $records) {
        parent::__construct($appName, $request);
    }

    /**
     * Read a CSV sheet of contacts or items and show what each row would do. Nothing is saved
     *
     * @param int $spaceId Workspace identifier
     * @param string $kind contacts or items
     * @param string $fileBase64 The CSV file, base64 encoded (up to 1 MiB, 2000 rows and 80 columns)
     * @param ?array<string, int> $mapping Column number (from 0) of each field; null recognizes the headings
     * @param string $decimal Decimal separator, "," or "."; empty chooses by the column separator
     * @param string $dates dmy or mdy: how 03/04/2026 is read; empty is dmy. ISO dates are always accepted
     * @param string $defaultKind Type of the rows without one; empty is customer or product
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSheetPreview, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Columns, the fields they fill and every row as new, duplicate, imported before or invalid
     * 401: Authentication required
     * 403: Capability contacts.manage or items.manage denied
     * 404: Workspace not found
     * 422: Not a CSV file, over a limit, or invalid options
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/record-imports/preview')]
    public function preview(int $spaceId, string $kind = '', string $fileBase64 = '', ?array $mapping = null,
        string $decimal = '', string $dates = '', string $defaultKind = ''): JSONResponse {
        // Outside the closure: an arrow function does not capture names given as text.
        $options = compact('mapping', 'decimal', 'dates', 'defaultKind');
        return $this->respond(fn (): array => $this->records->preview($spaceId, $kind, $fileBase64, $options));
    }

    /**
     * Save up to 100 rows of a previewed sheet, each one as decided
     *
     * A row is saved alone, so a problem in one does not undo the others. Sending the same rows again creates
     * nothing twice. An update replaces only what the sheet has a value for, and only while the record is as
     * the preview showed it.
     *
     * @param int $spaceId Workspace identifier
     * @param string $kind contacts or items
     * @param string $fileBase64 The same file as in the preview
     * @param string $sha256 Hash the preview returned
     * @param list<LibreFinanceSheetDecision> $decisions What to do with each row
     * @param ?array<string, int> $mapping As in the preview
     * @param string $decimal As in the preview
     * @param string $dates As in the preview
     * @param string $defaultKind As in the preview
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceSheetResult, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Each row as created, updated, skipped or rejected
     * 401: Authentication required
     * 403: Capability contacts.manage or items.manage denied
     * 404: Workspace not found
     * 409: The workspace is archived
     * 422: Not the previewed file, or invalid decisions
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/record-imports')]
    public function apply(int $spaceId, string $kind = '', string $fileBase64 = '', string $sha256 = '',
        array $decisions = [], ?array $mapping = null, string $decimal = '', string $dates = '',
        string $defaultKind = ''): JSONResponse {
        // Outside the closure: an arrow function does not capture names given as text.
        $options = compact('mapping', 'decimal', 'dates', 'defaultKind');
        return $this->respond(fn (): array => $this->records->apply($spaceId, $kind, $fileBase64, $sha256, $options, $decisions));
    }

    /**
     * Download the contacts or the items as the CSV the import reads
     *
     * @param int $spaceId Workspace identifier
     * @param string $kind contacts or items
     * @param bool $template Only the headings, to fill in
     * @return DataDownloadResponse<Http::STATUS_OK, 'text/csv; charset=utf-8', array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: CSV file; cells that a spreadsheet would run as a formula start with an apostrophe
     * 401: Authentication required
     * 403: Capability contacts.read or items.read denied
     * 404: Workspace not found
     * 422: Unknown kind of record
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/record-exports/{kind}')]
    public function export(int $spaceId, string $kind, bool $template = false): DataDownloadResponse|JSONResponse {
        $file = null;
        $answer = $this->respond(function () use ($spaceId, $kind, $template, &$file): array {
            $file = $this->records->export($spaceId, $kind, $template);
            return [];
        });
        if ($file === null) {
            return $answer;
        }
        $response = new DataDownloadResponse($file['content'], $file['name'], 'text/csv; charset=utf-8');
        $response->addHeader('Cache-Control', 'private, no-store');
        $response->addHeader('X-Content-Type-Options', 'nosniff');
        return $response;
    }
}
