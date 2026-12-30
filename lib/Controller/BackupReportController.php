<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\BackupReportService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Only instance administrators reach this controller (no NoAdminRequired).
 *
 * @psalm-import-type LibreFinanceBackupStatus from ResponseDefinitions
 */
final class BackupReportController extends ApiController {
    public function __construct(string $appName, IRequest $request, private BackupReportService $reports) {
        parent::__construct($appName, $request);
    }

    /**
     * Read the last reported backup and restore test (instance administrator only)
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBackupStatus, array{}>
     *
     * 200: What was reported, when and by which tool; LibreFinance does not check the backup itself
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[FrontpageRoute(verb: 'GET', url: '/api/backup-status')]
    public function status(): JSONResponse {
        return new JSONResponse($this->reports->status());
    }

    /**
     * Show or hide links to paid services in LibreFinance (instance administrator only)
     *
     * @param bool $visible Show the links
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceBackupStatus, array{}>
     *
     * 200: Choice saved
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[FrontpageRoute(verb: 'PUT', url: '/api/backup-status/paid-services')]
    public function services(bool $visible): JSONResponse {
        $this->reports->showPaidServices($visible);
        return new JSONResponse($this->reports->status());
    }
}
