<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCA\LibreFinance\PublicAPI\LoadModuleScreensEvent;
use OCA\LibreFinance\Service\AppearanceService;
use OCA\LibreFinance\Service\ListPreferencesService;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Util;

final class PageController extends Controller {
    public function __construct(string $appName, IRequest $request,
        private IEventDispatcher $events, private IAppManager $apps,
        private IInitialState $initialState, private ListPreferencesService $listPreferences,
        private AppearanceService $appearance) {
        parent::__construct($appName, $request);
    }

    /**
     * @NoAdminRequired
     */
    #[\OCP\AppFramework\Http\Attribute\NoAdminRequired]
    #[NoCSRFRequired]
    #[FrontpageRoute(verb: 'GET', url: '/')]
    public function index(): TemplateResponse {
        // The workspace no longer hosts any iframe. Use Nextcloud's default
        // Content Security Policy without relaxing frame-src.
        // Nextcloud Text is optional. Dispatch its supported load event if installed;
        // the Vue field has a Markdown textarea fallback if unavailable.
        if (class_exists(\OCA\Text\Event\LoadEditor::class)) {
            $this->events->dispatchTyped(new \OCA\Text\Event\LoadEditor());
        }
        // Module apps add the scripts of their own screens. Core still shows a
        // screen only where the server lists its module as enabled for the space.
        $screens = new LoadModuleScreensEvent();
        $this->events->dispatchTyped($screens);
        foreach ($screens->scripts() as $appId => $file) {
            if ($this->apps->isEnabledForUser($appId)) {
                Util::addScript($appId, $file, 'librefinance');
            }
        }
        // The lists open with the user's own columns, sort and filters, without waiting for a request.
        $this->initialState->provideInitialState('list-preferences', $this->listPreferences->all());
        // The page is already sent in the user's own theme, so it never shows another one first.
        $appearance = $this->appearance->read();
        $this->initialState->provideInitialState('appearance', $appearance);
        return new TemplateResponse($this->appName, 'index', [
            'theme' => $appearance['enforced'] || $appearance['theme'] === 'nextcloud' ? '' : $appearance['theme'],
        ]);
    }
}
