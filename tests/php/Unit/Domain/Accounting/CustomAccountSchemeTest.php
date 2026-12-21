<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Accounting;

use OCA\LibreFinance\Domain\Accounting\CustomAccountScheme;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

final class CustomAccountSchemeTest extends TestCase {
    /** The unit environment ships no nextcloud/ocp types: declare the one boundary used. */
    public static function setUpBeforeClass(): void {
        if (!interface_exists('OCP\\IL10N')) {
            eval('namespace OCP; interface IL10N { public function t(string $text, $parameters = []): string; }');
        }
    }

    private function scheme(): CustomAccountScheme {
        $l10n = $this->createStub(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        return new CustomAccountScheme($l10n);
    }

    public function testIdentityIsBuiltIn(): void {
        $scheme = $this->scheme();
        $this->assertSame('custom', $scheme->id());
        $this->assertSame('librefinance', $scheme->appId());
        $this->assertSame('Custom reporting codes', $scheme->label());
        $this->assertNull($scheme->describeCode('1.01'));
    }

    public function testAcceptsPrintableCodesUpTo64Characters(): void {
        $scheme = $this->scheme();
        $this->assertTrue($scheme->isValidCode('1.01.01.01'));
        $this->assertTrue($scheme->isValidCode('Receitas de serviços'));
        $this->assertTrue($scheme->isValidCode(str_repeat('9', 64)));
    }

    public function testRejectsEmptyPaddedLongOrControlCodes(): void {
        $scheme = $this->scheme();
        $this->assertFalse($scheme->isValidCode(''));
        $this->assertFalse($scheme->isValidCode(' 1.01'));
        $this->assertFalse($scheme->isValidCode('1.01 '));
        $this->assertFalse($scheme->isValidCode(str_repeat('9', 65)));
        $this->assertFalse($scheme->isValidCode("1.01\n2"));
    }
}
