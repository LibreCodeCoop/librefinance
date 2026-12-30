<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Mail;

use DomainException;
use OCA\LibreFinance\Domain\Mail\MailTemplates;
use PHPUnit\Framework\TestCase;

final class MailTemplatesTest extends TestCase {
    public function testDefaultsAreValidTemplates(): void {
        self::assertSame(MailTemplates::defaults(), MailTemplates::normalize(MailTemplates::defaults()));
        self::assertSame(MailTemplates::defaults(), MailTemplates::normalize([]));
        self::assertSame(MailTemplates::defaults(), MailTemplates::normalize(['en' => ['after' => ['subject' => '  ', 'body' => '']]]));
    }

    public function testValuesAreFilledOnceAndUnknownBracesStay(): void {
        self::assertSame('{number} X {other}', MailTemplates::fill('{customer} {number} {other}', ['customer' => '{number}', 'number' => 'X']));
    }

    public function testASubjectIsOneLine(): void {
        self::assertSame('Fatura 1 Bcc: x@example.test', MailTemplates::subject("Fatura {number}", ['number' => "1\r\nBcc: x@example.test"]));
        self::assertSame(250, mb_strlen(MailTemplates::subject('{number}', ['number' => str_repeat('é', 400)])));
    }

    public function testRefusesUnknownFieldsKindsAndLanguages(): void {
        foreach ([['en' => ['after' => ['body' => 'Pay {iban}']]], ['en' => ['spam' => []]], ['fr' => []], ['en' => ['invoice' => ['subject' => "a\nb"]]],
            ['en' => ['invoice' => ['body' => str_repeat('x', 4001)]]], 'text'] as $input) {
            try {
                MailTemplates::normalize($input);
                self::fail(json_encode($input) ?: '');
            } catch (DomainException $e) {
                self::assertSame('invalid_mail_template', $e->getMessage());
            }
        }
    }
}
