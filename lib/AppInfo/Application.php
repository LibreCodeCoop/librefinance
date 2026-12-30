<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\AppInfo;

use OCP\AppFramework\App;
use OCA\LibreFinance\Search\FinanceSearchProvider;
use OCA\LibreFinance\Listener\FlowListener;
use OCA\LibreFinance\Listener\GroupDeletedListener;
use OCA\LibreFinance\Listener\PortalUserDeletedListener;
use OCA\LibreFinance\Notification\Notifier;
use OCP\User\Events\UserDeletedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\WorkflowEngine\Events\LoadSettingsScriptsEvent;
use OCP\WorkflowEngine\Events\RegisterChecksEvent;
use OCP\WorkflowEngine\Events\RegisterEntitiesEvent;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

final class Application extends App implements IBootstrap {
    public const APP_ID = 'librefinance';

    public function __construct(array $urlParams = []) {
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(IRegistrationContext $context): void {
        $context->registerSearchProvider(FinanceSearchProvider::class);
        $context->registerEventListener(GroupDeletedEvent::class, GroupDeletedListener::class);
        $context->registerEventListener(UserDeletedEvent::class, PortalUserDeletedListener::class);
        foreach ([RegisterEntitiesEvent::class, RegisterChecksEvent::class, LoadSettingsScriptsEvent::class] as $flowEvent) {
            $context->registerEventListener($flowEvent, FlowListener::class);
        }
        $context->registerNotifierService(Notifier::class);
    }
    public function boot(IBootContext $context): void {}
}
