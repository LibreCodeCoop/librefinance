<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OutboundPaymentTest extends TestCase {
    private static function account(): PaymentDestination {
        return new PaymentDestination('ted', ispb: '02038232', bankCode: '756', branch: '1', account: '123',
            accountType: 'checking', holderName: 'Ana', holderTaxId: '52998224725');
    }

    public function testValidPayment(): void {
        $when = new DateTimeImmutable('2026-12-20T09:00:00-03:00');
        $payment = new OutboundPayment('PROD202612A1', 150_00, self::account(), 'Produção dezembro', '52998224725', $when);
        $this->assertSame('PROD202612A1', $payment->requestKey);
        $this->assertSame(15000, $payment->amountCents);
        $this->assertSame('2026-12-20T12:00:00+00:00', $payment->toArray()['scheduledFor']);
        $this->assertSame(self::account()->toArray(), $payment->toArray()['destination']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $payment->fingerprint());
    }

    public function testLimitsAreAccepted(): void {
        $key = str_repeat('A', 35);
        $max = new OutboundPayment($key, OutboundPayment::MAX_AMOUNT_CENTS, PaymentDestination::pixKey('cpf', '52998224725'),
            str_repeat('x', 140));
        $this->assertSame(9_000_000_000_000, $max->amountCents);
        $this->assertSame('', (new OutboundPayment('a', 1, self::account()))->description);
    }

    public function testFingerprintIgnoresRequestKeyAndTracksEveryField(): void {
        $destination = PaymentDestination::pixKey('evp', '123e4567-e89b-42d3-a456-426614174000');
        $base = new OutboundPayment('k1', 100, $destination, 'a');
        $this->assertSame($base->fingerprint(), (new OutboundPayment('k2', 100, $destination, 'a'))->fingerprint());
        $this->assertSame($base->fingerprint(), (new OutboundPayment('k1', 100,
            PaymentDestination::pixKey('evp', '123e4567-e89b-42d3-a456-426614174000'), 'a'))->fingerprint());
        $variants = [
            new OutboundPayment('k1', 101, $destination, 'a'),
            new OutboundPayment('k1', 100, $destination, 'b'),
            new OutboundPayment('k1', 100, $destination, 'a', '52998224725'),
            new OutboundPayment('k1', 100, $destination, 'a', null, new DateTimeImmutable('2026-12-20T09:00:00Z')),
            new OutboundPayment('k1', 100, PaymentDestination::pixKey('cpf', '52998224725'), 'a'),
        ];
        foreach ($variants as $variant) {
            $this->assertNotSame($base->fingerprint(), $variant->fingerprint());
        }
        $sameInstant = new OutboundPayment('k1', 100, $destination, 'a', null, new DateTimeImmutable('2026-12-20T06:00:00-03:00'));
        $this->assertSame($variants[3]->fingerprint(), $sameInstant->fingerprint());
    }

    public function testCapabilities(): void {
        $this->assertSame(['pix_key', 'pix_account', 'ted', 'internal', 'bank_scheduling', 'pix_key_lookup', 'bank_receipt'],
            OutboundPayment::capabilities());
    }

    public function testDeterministicUuid(): void {
        $pattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';
        $item = OutboundPayment::deterministicUuid('PROD202612A1', 'item');
        $this->assertMatchesRegularExpression($pattern, $item);
        $this->assertSame($item, OutboundPayment::deterministicUuid('PROD202612A1', 'item'));
        $this->assertSame('5936997d-6dc5-469a-82bc-9c7e1b574e9f', OutboundPayment::deterministicUuid('k1', 'item'));
        $this->assertNotSame($item, OutboundPayment::deterministicUuid('PROD202612A1', 'batch'));
        $this->assertNotSame($item, OutboundPayment::deterministicUuid('PROD202612A2', 'item'));
        $this->assertNotSame($item, OutboundPayment::deterministicUuid('prod202612a1', 'item'));
        foreach (['a', str_repeat('Z', 35), 'K9'] as $key) {
            $this->assertMatchesRegularExpression($pattern, OutboundPayment::deterministicUuid($key, 'x'));
        }
    }

    public static function invalidUuidProvider(): array {
        return [
            'empty key' => ['', 'item'],
            'key with dash' => ['a-b', 'item'],
            'key too long' => [str_repeat('A', 36), 'item'],
            'empty namespace' => ['k1', ''],
        ];
    }

    #[DataProvider('invalidUuidProvider')]
    public function testDeterministicUuidRejectsInvalidInput(string $key, string $namespace): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_outbound_payment');
        OutboundPayment::deterministicUuid($key, $namespace);
    }

    public static function invalidProvider(): array {
        return [
            'empty key' => ['', 100, '', null],
            'key with dash' => ['abc-123', 100, '', null],
            'key too long' => [str_repeat('A', 36), 100, '', null],
            'key with newline' => ["abc\n", 100, '', null],
            'zero amount' => ['k', 0, '', null],
            'negative amount' => ['k', -1, '', null],
            'amount above limit' => ['k', OutboundPayment::MAX_AMOUNT_CENTS + 1, '', null],
            'description too long' => ['k', 100, str_repeat('x', 141), null],
            'description with control character' => ['k', 100, "a\tb", null],
            'description with spaces around' => ['k', 100, ' a', null],
            'payee tax id invalid' => ['k', 100, '', '52998224724'],
            'payee differs from holder' => ['k', 100, '', '11144477735'],
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testInvalid(string $key, int $amount, string $description, ?string $payee): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_outbound_payment');
        new OutboundPayment($key, $amount, self::account(), $description, $payee);
    }
}
