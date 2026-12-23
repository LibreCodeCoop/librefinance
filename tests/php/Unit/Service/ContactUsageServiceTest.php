<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\Service\ContactUsageService;
use PHPUnit\Framework\TestCase;

/** The setting's rules; the dates run against a database in tests/integration/contact-usage.php. */
final class ContactUsageServiceTest extends TestCase {
    public function testYearsFallBackToTheDefault(): void {
        self::assertSame(2, ContactUsageService::years(null));
        self::assertSame(2, ContactUsageService::years(''));
        self::assertSame(2, ContactUsageService::years(-1));
        self::assertSame(2, ContactUsageService::years(11));
        self::assertSame(0, ContactUsageService::years('0'));
        self::assertSame(10, ContactUsageService::years(10));
    }
}
