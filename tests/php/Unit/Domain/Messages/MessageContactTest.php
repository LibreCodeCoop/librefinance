<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Messages;

use DomainException;
use OCA\LibreFinance\Domain\Messages\MessageContact;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(MessageContact::class)]
final class MessageContactTest extends TestCase {
    #[DataProvider('accepted')]
    public function testAddressesOfOnePerson(string $channel, string $address, string $expected): void {
        self::assertSame($expected, MessageContact::normalize($channel, $address));
    }

    /** @return iterable<array{string,string,string}> */
    public static function accepted(): iterable {
        yield ['sms', ' +55 (11) 90000-0000 ', '+5511900000000'];
        yield ['signal', '+4915550000000', '+4915550000000'];
        yield ['telegram', '@synthetic_user', 'synthetic_user'];
        yield ['telegram', '123456789', '123456789'];
        yield ['xmpp', 'person@example.org', 'person@example.org'];
    }

    #[DataProvider('refused')]
    public function testOtherAddressesAreRefused(string $channel, string $address, string $error): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($error);
        MessageContact::normalize($channel, $address);
    }

    /** @return iterable<array{string,string,string}> */
    public static function refused(): iterable {
        yield 'without country code' => ['sms', '11900000000', 'invalid_message_contact'];
        yield 'group of Signal' => ['signal', 'c3ludGhldGljLWdyb3Vw', 'invalid_message_contact'];
        yield 'group of Telegram' => ['telegram', '-1001234567890', 'invalid_message_contact'];
        yield 'address that changes the request' => ['xmpp', 'person@example.org/../admin?x=', 'invalid_message_contact'];
        yield 'line break' => ['whatsappbusiness', "+5511900000000\n+1", 'invalid_message_contact'];
        yield 'unknown channel' => ['email', 'person@example.org', 'invalid_message_channel'];
    }

    public function testTheMaskHidesTheAddress(): void {
        self::assertSame('***********000', MessageContact::mask('+5511900000000'));
        self::assertSame('****r', MessageContact::mask('user'.'r'));
        self::assertStringNotContainsString('person', MessageContact::mask('person@example.org'));
    }
}
