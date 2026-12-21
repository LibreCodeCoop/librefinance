<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\PublicAPI;

use OCA\LibreFinance\PublicAPI\ModuleScreenScripts;
use PHPUnit\Framework\TestCase;

final class ModuleScreenScriptsTest extends TestCase {
    public function testModuleAppsAddOneScriptEach(): void {
        $event = new ModuleScreenScripts();
        $event->add('librefinance_br_accounting', 'librefinance_br_accounting-screens');
        $event->add('librefinance_nfse', 'screens');
        $event->add('librefinance_nfse', 'other');

        self::assertSame([
            'librefinance_br_accounting' => 'librefinance_br_accounting-screens',
            'librefinance_nfse' => 'screens',
        ], $event->all());
    }

    public function testInvalidRequestsAreIgnored(): void {
        $event = new ModuleScreenScripts();
        $event->add('files', 'main');
        $event->add('librefinance', 'main');
        $event->add('librefinance_Example', 'main');
        $event->add('librefinance_example', '../core/main');
        $event->add('librefinance_example', 'https://example.org/x');
        $event->add('librefinance_example', '');

        self::assertSame([], $event->all());
    }

    public function testAtMostTheLimitOfScripts(): void {
        $event = new ModuleScreenScripts();
        for ($i = 0; $i < ModuleScreenScripts::MAX_SCRIPTS + 5; $i++) {
            $event->add('librefinance_m' . $i, 'screens');
        }

        self::assertCount(ModuleScreenScripts::MAX_SCRIPTS, $event->all());
    }
}
