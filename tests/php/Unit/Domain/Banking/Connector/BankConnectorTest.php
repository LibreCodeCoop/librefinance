<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Connector;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Connector\BankConnector;
use OCA\LibreFinance\Domain\Banking\Connector\StatementSourceInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BalanceProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ChargePayer;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderBalance;
use PHPUnit\Framework\TestCase;

final class BankConnectorTest extends TestCase {
    private static function context(): BankConnectionContext {
        return new BankConnectionContext(1, 2, 'mybank', 'BRL', 'mybank/space-1/account-2', '123');
    }

    public function testEmptyConnectorImplementsEveryCapabilityAndFailsClosed(): void {
        $c = new BankConnector('librefinance_mybank', 'mybank', 'My Bank');
        $this->assertInstanceOf(BankProviderInterface::class, $c);
        $this->assertInstanceOf(PixProviderInterface::class, $c);
        $this->assertInstanceOf(BalanceProviderInterface::class, $c);
        $this->assertInstanceOf(ChargeProviderInterface::class, $c);
        $this->assertInstanceOf(OutboundPaymentProviderInterface::class, $c);
        $this->assertSame(['librefinance_mybank', 'mybank', 'My Bank'], [$c->appId(), $c->id(), $c->name()]);
        $this->assertSame([], $c->capabilities());
        $ctx = self::context();
        $this->assertSame([], $c->chargeMethods($ctx));
        $this->assertSame([], $c->refundableMethods($ctx));
        $this->assertSame([], $c->chargeReversals($ctx, self::charge(), null)->refunds);
        $this->assertSame([], $c->outboundCapabilities($ctx));
        $this->assertNull($c->receipt($ctx, 'REF1'));
        $from = new DateTimeImmutable('2026-12-01');
        $through = new DateTimeImmutable('2026-12-02');
        $calls = [
            'sync_reader_unavailable' => fn () => $c->fetch($ctx, $from, $through),
            'pix_provider_unavailable' => fn () => $c->receivedPix($ctx, $from, $through),
            'pix_refund_not_sent' => fn () => $c->refundPix($ctx, 'E12345678202612011200abcdefghijk', 'R1', 1, ''),
            'balance_provider_unavailable' => fn () => $c->currentBalance($ctx),
            'charge_provider_unavailable' => fn () => $c->charge($ctx, self::charge(), null),
            'charge_refund_not_sent' => fn () => $c->refundCharge($ctx, self::charge(), null, 'LF1', 100),
            'charge_method_unavailable' => fn () => $c->createCharge($ctx, self::charge()),
        ];
        foreach ($calls as $code => $call) {
            try {
                $call();
                $this->fail('expected ' . $code);
            } catch (DomainException $e) {
                $this->assertSame($code, $e->getMessage());
            }
        }
        try {
            $c->paymentStatus($ctx, 'k', null);
            $this->fail('expected unsupported');
        } catch (OutboundPaymentException $e) {
            $this->assertSame(OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED, $e->code());
        }
    }

    public function testDelegatesToParts(): void {
        $entry = new BankStatementEntry('x1', '2026-12-01', 100, 'Pix');
        $statements = new class($entry) implements StatementSourceInterface {
            public function __construct(private BankStatementEntry $entry) {
            }
            public function fetch(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): iterable {
                return [$this->entry];
            }
        };
        $balance = new class implements BalanceProviderInterface {
            public function currentBalance(BankConnectionContext $context): ProviderBalance {
                return new ProviderBalance(4200, 1700000000);
            }
        };
        $c = new BankConnector('librefinance_mybank', 'mybank', 'My Bank', statements: $statements, balance: $balance);
        $this->assertSame(['statements', 'balance'], $c->capabilities());
        $ctx = self::context();
        $this->assertSame([$entry], $c->fetch($ctx, new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-02')));
        $this->assertSame(4200, $c->currentBalance($ctx)->balanceMinor);
    }

    public function testRejectsInvalidIdentityAndNestedProviders(): void {
        foreach ([['Bad', 'mybank', 'x'], ['librefinance_x', 'My-Bank', 'x'], ['librefinance_x', 'mybank', ' ']] as [$app, $id, $name]) {
            try {
                new BankConnector($app, $id, $name);
                $this->fail('expected invalid');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('invalid_bank_connector', $e->getMessage());
            }
        }
        $nested = new BankConnector('librefinance_a', 'a1', 'A');
        $this->expectException(InvalidArgumentException::class);
        new BankConnector('librefinance_b', 'b1', 'B', pix: $nested);
    }

    public function testDeclaresTheBankTimeZoneOnlyWhenGiven(): void {
        $this->assertSame('', (new BankConnector('librefinance_mybank', 'mybank', 'My Bank'))->bankTimeZone());
        $c = new BankConnector('librefinance_mybank', 'mybank', 'My Bank', timeZone: 'America/Sao_Paulo');
        $this->assertInstanceOf(\OCA\LibreFinance\Domain\Banking\Providers\BankTimeZoneInterface::class, $c);
        $this->assertSame('America/Sao_Paulo', $c->bankTimeZone());
        $this->expectException(\InvalidArgumentException::class);
        new BankConnector('librefinance_mybank', 'mybank', 'My Bank', timeZone: 'Mars/Olympus');
    }

    private static function charge(): ChargeRequest {
        return new ChargeRequest('pix', str_repeat('A', 26), 'INV1', 100, null, 3600, 'Fatura', new ChargePayer('Cliente', null), '2026-12-01');
    }
}
