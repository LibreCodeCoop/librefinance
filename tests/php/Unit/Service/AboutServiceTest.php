<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\Service\AboutService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AboutServiceTest extends TestCase {
    public function testAnEmptyContactIsNoContact(): void {
        self::assertNull(AboutService::normalize([]));
        self::assertNull(AboutService::normalize(['name' => '  ', 'url' => '', 'email' => '']));
    }

    public function testAValidContactIsTrimmedAndComplete(): void {
        self::assertSame(['name' => 'Help desk', 'url' => 'https://help.example.org/finance', 'email' => 'help@example.org',
            'phone' => '+55 (00) 0000-0000', 'notes' => "Weekdays\n9 to 17"], AboutService::normalize([
                'name' => ' Help desk ', 'url' => 'https://help.example.org/finance', 'email' => 'help@example.org',
                'phone' => '+55 (00) 0000-0000', 'notes' => "Weekdays\n9 to 17", 'other' => 'ignored']));
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function invalid(): iterable {
        yield 'no way to get help' => [['name' => 'Help desk']];
        yield 'nobody named' => [['email' => 'help@example.org']];
        yield 'script address' => [['name' => 'x', 'url' => 'javascript:alert(1)']];
        yield 'data address' => [['name' => 'x', 'url' => 'data:text/html,x']];
        yield 'not an address' => [['name' => 'x', 'url' => 'https://']];
        yield 'bad e-mail' => [['name' => 'x', 'email' => 'help@']];
        yield 'bad telephone' => [['name' => 'x', 'phone' => 'call me']];
        yield 'too long' => [['name' => str_repeat('x', 121), 'notes' => 'y']];
        yield 'control character' => [['name' => "x\ny", 'notes' => 'y']];
        yield 'wrong type' => [['name' => ['x'], 'notes' => 'y']];
    }

    /** @param array<string,mixed> $contact */
    #[DataProvider('invalid')]
    public function testAnInvalidContactIsRefused(array $contact): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_support_contact');
        AboutService::normalize($contact);
    }
}
