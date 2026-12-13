<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\BackgroundJob;

use PHPUnit\Framework\TestCase;

/**
 * The unit environment ships no Nextcloud TimedJob base class, so the job's
 * scheduling contract is asserted on its source; its behavior (bounded
 * batches, claims, retries) is exercised by the installed integration tests.
 */
final class GenerateRecurringCommercialDocumentsJobTest extends TestCase {
    private function source(): string {
        $source = file_get_contents(dirname(__DIR__, 3) . '/../lib/BackgroundJob/GenerateRecurringCommercialDocumentsJob.php');
        self::assertIsString($source);
        return $source;
    }

    public function testJobIsATimedJobThatForbidsParallelRuns(): void {
        $source = $this->source();
        self::assertStringContainsString('extends TimedJob', $source);
        self::assertStringContainsString('setAllowParallelRuns(false)', $source);
        self::assertStringContainsString('setInterval(900)', $source);
    }

    public function testJobOnlyGeneratesDraftsThroughTheTemplateService(): void {
        $source = $this->source();
        self::assertStringContainsString('->generateDue($today, self::BATCH)', $source);
        foreach (['->issue(', '->allocate(', '->settle(', 'Journal'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $source, $forbidden);
        }
    }

    public function testBatchesAreBounded(): void {
        $source = $this->source();
        self::assertStringContainsString('private const BATCH = 50;', $source);
        self::assertStringContainsString('private const MAX_BATCHES = 10;', $source);
        self::assertStringContainsString('if ($result[\'processed\'] < self::BATCH)', $source);
    }
}
