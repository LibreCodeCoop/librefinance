<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Controller;

use OCA\LibreFinance\ResponseDefinitions;
use OCA\LibreFinance\Service\GovernanceService;
use OCA\LibreFinance\Service\MessageGateway;
use OCA\LibreFinance\Service\MessageService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Reminders in messaging apps, through the optional Two-Factor Gateway app.
 *
 * @psalm-import-type LibreFinanceError from ResponseDefinitions
 * @psalm-import-type LibreFinanceMessageContact from ResponseDefinitions
 * @psalm-import-type LibreFinanceMessageSpace from ResponseDefinitions
 * @psalm-import-type LibreFinanceMessageSettings from ResponseDefinitions
 */
final class MessageController extends ApiController {
    public function __construct(string $appName, IRequest $request, private MessageService $messages,
        private MessageGateway $gateway, private GovernanceService $governance) {
        parent::__construct($appName, $request);
    }

    /**
     * Read where the caller receives messages, and the channels that can be chosen
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMessageContact, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceError, array{}>
     *
     * 200: Available channels, the contact with a masked address, and the last message
     * 401: Authentication required
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/messages/contact')]
    public function contact(): JSONResponse {
        return $this->respond(fn(): array => $this->messages->mine());
    }

    /**
     * Choose where to receive messages; a code is sent to confirm the address
     *
     * @param 'signal'|'telegram'|'sms'|'xmpp'|'whatsappbusiness'|'gowhatsapp' $channel Channel of Two-Factor Gateway
     * @param string $address Phone number with country code, Telegram user or XMPP address of the caller
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMessageContact, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Code handed to the channel; it does not prove delivery
     * 401: Authentication required
     * 422: Unknown or unavailable channel, invalid address, or message not sent
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[UserRateLimit(limit: 5, period: 3600)]
    #[FrontpageRoute(verb: 'PUT', url: '/api/messages/contact')]
    public function choose(string $channel, string $address): JSONResponse {
        return $this->respond(function () use ($channel, $address): array {
            $this->messages->choose($channel, $address);
            return $this->messages->mine();
        });
    }

    /**
     * Confirm the address with the code that arrived in it
     *
     * @param string $code Code of six digits
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMessageContact, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Address confirmed
     * 401: Authentication required
     * 422: Wrong or expired code, or too many tries
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 3600)]
    #[FrontpageRoute(verb: 'POST', url: '/api/messages/contact/confirm')]
    public function confirm(string $code): JSONResponse {
        return $this->respond(function () use ($code): array {
            $this->messages->confirm($code);
            return $this->messages->mine();
        });
    }

    /**
     * Stop messages and delete the address of the caller
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMessageContact, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED, LibreFinanceError, array{}>
     *
     * 200: Address deleted
     * 401: Authentication required
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'DELETE', url: '/api/messages/contact')]
    public function forget(): JSONResponse {
        return $this->respond(function (): array {
            $this->messages->remove();
            return $this->messages->mine();
        });
    }

    /**
     * Read whether a workspace lets its members receive reminders in messaging apps
     *
     * @param int $spaceId Workspace identifier
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMessageSpace, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: State of the workspace and available channels
     * 401: Authentication required
     * 403: Capability modules.configure denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/spaces/{spaceId}/messages')]
    public function space(int $spaceId): JSONResponse {
        return $this->respond(fn(): array => $this->messages->space($spaceId));
    }

    /**
     * Turn messages of a workspace on or off; they are off by default
     *
     * @param int $spaceId Workspace identifier
     * @param bool $enabled Whether members who confirmed an address may receive reminders in it
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMessageSpace, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, LibreFinanceError, array{}>
     *
     * 200: Choice saved
     * 401: Authentication required
     * 403: Capability modules.configure denied
     * 404: Workspace not found
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/spaces/{spaceId}/messages')]
    public function enable(int $spaceId, bool $enabled): JSONResponse {
        return $this->respond(fn(): array => $this->messages->enable($spaceId, $enabled));
    }

    /**
     * Read the channels that LibreFinance may use
     *
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMessageSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN, LibreFinanceError, array{}>
     *
     * 200: Allowed channels, and those that Two-Factor Gateway has configured
     * 401: Authentication required
     * 403: Instance administrator required
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'GET', url: '/api/admin/messages')]
    public function settings(): JSONResponse {
        return $this->respond(function (): array {
            $this->governance->requireInstanceAdmin();
            return $this->gateway->settings();
        });
    }

    /**
     * Choose the channels that LibreFinance may use; none by default
     *
     * @param list<string> $channels Every allowed channel
     * @param string $templateName Approved WhatsApp Business template with the link as its only parameter
     * @param string $templateLanguage Language of the template, such as pt_BR
     * @return JSONResponse<Http::STATUS_OK, LibreFinanceMessageSettings, array{}>|JSONResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, LibreFinanceError, array{}>
     *
     * 200: Choice saved
     * 401: Authentication required
     * 403: Instance administrator required
     * 422: Unknown channel or invalid template
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    #[NoAdminRequired]
    #[FrontpageRoute(verb: 'PUT', url: '/api/admin/messages')]
    public function saveSettings(array $channels = [], string $templateName = '', string $templateLanguage = ''): JSONResponse {
        return $this->respond(function () use ($channels, $templateName, $templateLanguage): array {
            $this->governance->requireInstanceAdmin();
            $this->gateway->save($channels, $templateName, $templateLanguage);
            return $this->gateway->settings();
        });
    }
}
