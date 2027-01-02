<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\PaymentReceiptService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceReceiptLayout from ResponseDefinitions
 * @psalm-import-type LibreFinancePaymentReceipt from ResponseDefinitions
 * @psalm-import-type LibreFinanceReceiptPrint from ResponseDefinitions
 */
final class PaymentReceiptController extends ApiController {
    public function __construct(string $appName, IRequest $request, private PaymentReceiptService $receipts) {
        parent::__construct($appName, $request);
    }

    /**
     * Read how this workspace prints payment receipts
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReceiptLayout, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Paper width, logo, customer document and footer
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace or journal not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/receipt-layout')]
    public function layout(int $spaceId): JSONResponse {
        return $this->respond(fn(): array => $this->receipts->settings($spaceId));
    }

    /**
     * Save how this workspace prints payment receipts
     *
     * @param int $spaceId Workspace identifier
     * @param int $paperMm Paper width: 58 or 80 millimetres
     * @param bool $showLogo Print the logo of the company
     * @param string $customerDocument hidden, or short to print only the last four characters
     * @param ?string $footer Closing message, up to 200 characters
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceReceiptLayout, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Saved layout
     * 401: Authentication required
     * 403: Capability workspace.configure denied
     * 404: Workspace or journal not found
     * 422: Invalid layout
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/receipt-layout')]
    public function configure(int $spaceId, int $paperMm, bool $showLogo, string $customerDocument,
        ?string $footer = null): JSONResponse {
        return $this->respond(fn(): array => $this->receipts->configure($spaceId, $paperMm, $showLogo, $customerDocument, $footer));
    }

    /**
     * Read the non-fiscal receipt of a recorded payment; nothing is printed or changed
     *
     * @param int $spaceId Workspace identifier
     * @param int $journalId Journal identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinancePaymentReceipt, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 200: Receipt content
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace or journal not found
     * 409: The journal is a transfer, a reversal or not a payment
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/journals/{journalId}/receipt')]
    public function show(int $spaceId, int $journalId): JSONResponse {
        return $this->respond(fn(): array => $this->receipts->receipt($spaceId, $journalId));
    }

    /**
     * Number the next print of a receipt; no financial record changes
     *
     * @param int $spaceId Workspace identifier
     * @param int $journalId Journal identifier
     * @return JSONResponse<Http::STATUS_CREATED, LibreFinanceReceiptPrint, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, LibreFinanceError, array{}>
     *
     * 201: Print number; every print after the first is a copy
     * 401: Authentication required
     * 403: Capability ledger.read denied
     * 404: Workspace or journal not found
     * 409: The journal is a transfer, a reversal or not a payment
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'POST', url: '/api/spaces/{spaceId}/journals/{journalId}/receipt/prints')]
    public function print(int $spaceId, int $journalId): JSONResponse {
        return $this->respond(fn(): array => $this->receipts->print($spaceId, $journalId), Http::STATUS_CREATED);
    }
}
