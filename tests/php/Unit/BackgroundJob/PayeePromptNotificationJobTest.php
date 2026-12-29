<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\BackgroundJob;

use PHPUnit\Framework\TestCase;

/**
 * The unit environment ships no Nextcloud TimedJob base class, so the job's scheduling contract is asserted on
 * its source; who is notified, once per cycle, is exercised by the installed integration test
 * (tests/integration/domains/portal-payment-prompt.php).
 */
final class PayeePromptNotificationJobTest extends TestCase {
    private function source(): string {
        $source = file_get_contents(dirname(__DIR__, 3) . '/../lib/BackgroundJob/PayeePromptNotificationJob.php');
        self::assertIsString($source);
        return $source;
    }

    public function testJobIsASixHourTimedJobThatForbidsParallelRuns(): void {
        $source = $this->source();
        self::assertStringContainsString('extends TimedJob', $source);
        self::assertStringContainsString('public const INTERVAL = 21600;', $source);
        self::assertStringContainsString('setAllowParallelRuns(false)', $source);
        self::assertStringContainsString('IJob::TIME_INSENSITIVE', $source);
    }

    public function testJobOnlyDelegatesToTheService(): void {
        $source = $this->source();
        self::assertStringContainsString('$this->prompts->notifyDue()', $source);
        foreach (['IDBConnection', 'IManager', 'setUserValue'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $source, $forbidden);
        }
    }

    public function testJobLogsOnlyCounters(): void {
        $source = $this->source();
        foreach (['uid', 'getMessage', 'destination', 'pix'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $source, $forbidden);
        }
    }

    public function testJobIsRegisteredByTheManifest(): void {
        $manifest = file_get_contents(dirname(__DIR__, 3) . '/../appinfo/info.xml');
        self::assertIsString($manifest);
        self::assertStringContainsString('<job>OCA\LibreFinance\BackgroundJob\PayeePromptNotificationJob</job>', $manifest);
    }
}
