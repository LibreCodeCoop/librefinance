<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceFieldTest\AppInfo;

use OCA\LibreFinance\PublicAPI\RegisterFiscalDocumentSourcesEvent;
use OCA\LibreFinance\PublicAPI\RegisterModuleFieldsEvent;
use OCA\LibreFinanceFieldTest\Listener\RegisterFields;
use OCA\LibreFinanceFieldTest\Listener\RegisterFiscalSources;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/** Synthetic module of the integration tests: it adds module fields to core records and fiscal document sources. */
class Application extends App implements IBootstrap {
    public function __construct(array $urlParams = []) {
        parent::__construct('librefinance_fieldtest', $urlParams);
    }

    public function register(IRegistrationContext $context): void {
        $context->registerEventListener(RegisterModuleFieldsEvent::class, RegisterFields::class);
        $context->registerEventListener(RegisterFiscalDocumentSourcesEvent::class, RegisterFiscalSources::class);
    }

    public function boot(IBootContext $context): void {
    }
}
