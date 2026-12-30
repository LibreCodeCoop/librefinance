<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Listener;

use OCA\LibreFinance\Service\CatalogService;
use OCA\LibreFinance\Service\DueReminderSettings;
use OCA\LibreFinance\Service\MessageService;
use OCA\LibreFinance\Service\PortalService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/** @template-implements IEventListener<UserDeletedEvent> */
final class PortalUserDeletedListener implements IEventListener {
    public function __construct(private PortalService $portal, private CatalogService $catalog,
        private DueReminderSettings $reminders, private MessageService $messages) {}

    public function handle(Event $event): void {
        if (!$event instanceof UserDeletedEvent) {
            return;
        }
        // A re-created account with the same id must not inherit the old portal access, contacts or reminders.
        $this->portal->forgetUser($event->getUser()->getUID());
        $this->catalog->forgetUser($event->getUser()->getUID());
        $this->reminders->forgetUser($event->getUser()->getUID());
        $this->messages->forgetUser($event->getUser()->getUID());
    }
}
