<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Mail;

use DomainException;
use OCA\LibreFinance\Domain\Mail\MailSettingsService;
use PHPUnit\Framework\TestCase;

final class MailSettingsServiceTest extends TestCase {
    public function testDefaultsAreCompleteAndStable(): void {
        $settings = MailSettingsService::normalize([]);
        self::assertSame([[3], [1, 7], 3], [$settings['before'], $settings['after'], $settings['limitPerContact']]);
        self::assertSame($settings, MailSettingsService::normalize($settings));
    }

    public function testRefusesUnknownFieldsAndLimits(): void {
        foreach ([['enabled' => true], ['limitPerContact' => 0], ['limitPerContact' => 21], ['limitPerContact' => '3']] as $input) {
            try {
                MailSettingsService::normalize($input);
                self::fail(json_encode($input) ?: '');
            } catch (DomainException $e) {
                self::assertSame('invalid_mail_settings', $e->getMessage());
            }
        }
    }
}
