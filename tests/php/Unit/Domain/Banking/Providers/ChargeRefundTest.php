<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers;

use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRefund;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChargeRefundTest extends TestCase {
    /** @return iterable<array{?string,int,string,?string}> */
    public static function invalid(): iterable {
        yield 'no identity' => [null, 100, ChargeRefund::REFUNDED, null];
        yield 'no amount' => ['LF1', 0, ChargeRefund::REFUNDED, null];
        yield 'unknown status' => ['LF1', 100, 'done', null];
        yield 'unsafe id' => ["LF1\n", 100, ChargeRefund::REFUNDED, null];
        yield 'unsafe reference' => [null, 100, ChargeRefund::REFUNDED, 'a b'];
    }

    #[DataProvider('invalid')]
    public function testRejectsInvalidRefunds(?string $id, int $cents, string $status, ?string $ref): void {
        $this->expectException(InvalidArgumentException::class);
        new ChargeRefund($id, $cents, $status, $ref);
    }

    public function testIsFoundByEitherIdentity(): void {
        $this->assertTrue((new ChargeRefund('LF1', 100, ChargeRefund::REFUNDED))->is('LF1', null));
        $outside = new ChargeRefund(null, 100, ChargeRefund::REFUNDED, 'R1');
        $this->assertTrue($outside->is('LF1', 'R1'));
        $this->assertFalse($outside->is('LF1', null));
    }
}
