<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Listener;

use OCA\LibreFinance\Flow\CategoryCheck;
use OCA\LibreFinance\Flow\FinancialRecord;
use OCA\LibreFinance\Flow\RecordTypeCheck;
use OCA\LibreFinance\Flow\WorkspaceCheck;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;
use OCP\WorkflowEngine\Events\LoadSettingsScriptsEvent;
use OCP\WorkflowEngine\Events\RegisterChecksEvent;
use OCP\WorkflowEngine\Events\RegisterEntitiesEvent;
use Psr\Container\ContainerInterface;

/**
 * Adds LibreFinance to Nextcloud Flow. Flow sends these events only when it is enabled.
 *
 * @template-implements IEventListener<Event>
 */
final class FlowListener implements IEventListener {
    public function __construct(private ContainerInterface $container) {}

    public function handle(Event $event): void {
        if ($event instanceof RegisterEntitiesEvent) {
            $event->registerEntity($this->container->get(FinancialRecord::class));
        } elseif ($event instanceof RegisterChecksEvent) {
            foreach ([WorkspaceCheck::class, RecordTypeCheck::class, CategoryCheck::class] as $check) {
                $event->registerCheck($this->container->get($check));
            }
        } elseif ($event instanceof LoadSettingsScriptsEvent) {
            Util::addScript('librefinance', 'flow', 'workflowengine');
        }
    }
}
