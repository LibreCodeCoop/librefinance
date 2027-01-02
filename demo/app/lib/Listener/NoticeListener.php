<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceDemo\Listener;

use OCA\LibreFinanceDemo\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Keeps the notice of the demo on every screen of a visitor.
 *
 * @template-implements IEventListener<BeforeTemplateRenderedEvent>
 */
final class NoticeListener implements IEventListener {
    public function __construct(private IInitialState $state, private IAppManager $apps) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof BeforeTemplateRenderedEvent || !$event->isLoggedIn()) {
            return;
        }
        $this->state->provideInitialState('version', $this->apps->getAppVersion('librefinance'));
        Util::addStyle(Application::APP_ID, 'notice');
        Util::addScript(Application::APP_ID, 'notice');
    }
}
