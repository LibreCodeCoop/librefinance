<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use OCA\LibreFinance\Domain\Invoicing\CreditPolicy;
use PHPUnit\Framework\TestCase;

final class CreditPolicyTest extends TestCase {
    public function testOwingExactlyTheLimitIsAllowed(): void {
        self::assertFalse(CreditPolicy::exceeded(1000, 1000));
        self::assertTrue(CreditPolicy::exceeded(1001, 1000));
        self::assertTrue(CreditPolicy::exceeded(1, 0));
        self::assertTrue(CreditPolicy::allows(1000, 1000, 'approval', []));
    }

    public function testAboveTheLimitOnlyAWarningOrAnApprovalLetsItPass(): void {
        self::assertTrue(CreditPolicy::allows(1001, 1000, 'warn', []));
        self::assertFalse(CreditPolicy::allows(1001, 1000, 'approval', []));
        self::assertTrue(CreditPolicy::allows(1001, 1000, 'approval', [1001]));
    }

    public function testAnApprovalCoversOnlyWhatTheApproverSaw(): void {
        self::assertTrue(CreditPolicy::allows(1500, 1000, 'approval', [1200, 1500]));
        self::assertFalse(CreditPolicy::allows(1501, 1000, 'approval', [1200, 1500]));
    }
}
