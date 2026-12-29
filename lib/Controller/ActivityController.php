<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use DomainException;
use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\ActivityFeedService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Cash movements and expected commitments, with bank evidence kept distinct.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceActivityList from ResponseDefinitions
 */
final class ActivityController extends Controller {
    public function __construct(string $appName, IRequest $request,
        private ActivityFeedService $feed) {
        parent::__construct($appName, $request);
    }

    /**
     * List the cash activity feed (posted, planned and pending statement items), 50 per page
     *
     * @param int $spaceId Workspace identifier
     * @param string $cursor Opaque cursor from nextCursor of the previous page
     * @param string $direction Filter: all, in or out
     * @param string $state Filter: all, planned, posted or pending
     * @param int $accountId Bank account filter, 0 for all
     * @param string $search Description or reference text, up to 120 characters
     * @param string $from Inclusive start date (YYYY-MM-DD), empty for none
     * @param string $through Inclusive end date (YYYY-MM-DD), empty for none
     * @param int $categoryId Category filter including its subcategories, 0 for all
     * @param int $contactId Contact filter (planned items and invoice payments), 0 for all
     * @param int $amountMin Minimum amount magnitude in minor units, 0 for none
     * @param int $amountMax Maximum amount magnitude in minor units, 0 for none
     * @param string $exclude Comma-separated filters to invert (is not, not between): category, contact, amount
     * @param string $order Sort: date_desc (default), date_asc, amount_desc or amount_asc (signed amount shown); the cursor belongs to one order
     * @param bool $unlinked Only money in or out that may still be linked to a document: no planned item, transfer, reversal or movement that already settles something
     * @param list<string> $customField Filters by custom field of the posted movements (journal), each "<fieldId>:<value>": __any__ (some value), __none__ (no value; planned items and statement lines included) or a value of the field's type (true or false, a contact by id); at most 5
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceActivityList, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Page of activity items
     * 401: Authentication required
     * 403: Capability workspace.read denied or module disabled
     * 404: Workspace not found or not visible
     * 422: Invalid filter, order or cursor
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/activity')]
    public function index(int $spaceId, string $cursor = '',
        string $direction = 'all', string $state = 'all',
        int $accountId = 0, string $search = '', string $from = '', string $through = '',
        int $categoryId = 0, int $contactId = 0, int $amountMin = 0, int $amountMax = 0,
        string $exclude = '', string $order = 'date_desc', bool $unlinked = false, array $customField = []): JSONResponse {
        try {
            return new JSONResponse($this->feed->list($spaceId, $cursor,
                $direction, $state, $accountId, $search, $from, $through,
                $categoryId, $contactId, $amountMin, $amountMax, $exclude, $order, $unlinked, array_values($customField)));
        } catch (DomainException $e) {
            return new JSONResponse(['error' => $e->getMessage()], match ($e->getMessage()) {
                'authentication_required' => 401,
                'permission_denied', 'module_disabled' => 403,
                'space_not_found' => 404,
                default => 422,
            });
        }
    }
}
