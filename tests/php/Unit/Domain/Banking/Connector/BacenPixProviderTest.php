<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Connector;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpFailure;
use OCA\LibreFinance\Domain\Banking\Connector\Pix\BacenPixApi;
use OCA\LibreFinance\Domain\Banking\Connector\Pix\BacenPixProvider;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund;
use PHPUnit\Framework\TestCase;

final class BacenPixProviderTest extends TestCase {
    private const E2E = 'E08561701202011202103DLBG8NQRK2H';

    private static function context(?string $ref = '123'): BankConnectionContext {
        return new BankConnectionContext(1, 2, 'mybank', 'BRL', 'mybank/space-1/account-2', $ref);
    }

    /** @param array<string,mixed> $answers */
    private static function api(BankConnectionContext $bound, array $answers): BacenPixApi {
        return new class($bound, $answers) implements BacenPixApi {
            public array $calls = [];
            public function __construct(private BankConnectionContext $bound, private array $answers) {
            }
            public function boundContext(): BankConnectionContext {
                return $this->bound;
            }
            private function answer(string $name): array {
                $this->calls[] = $name;
                $a = $this->answers[$name];
                if ($a instanceof \Throwable) {
                    throw $a;
                }
                return $a;
            }
            public function pixReceived(DateTimeImmutable $start, DateTimeImmutable $end): array {
                return $this->answer('list');
            }
            public function pixByEndToEndId(string $endToEndId): array {
                return $this->answer('get');
            }
            public function pixRefund(string $endToEndId, string $refundId, int $amountCents, string $description): array {
                return $this->answer('refund');
            }
            public function pixRefundStatus(string $endToEndId, string $refundId): array {
                return $this->answer('status');
            }
        };
    }

    private static function provider(BacenPixApi $api): BacenPixProvider {
        return new BacenPixProvider('mybank', static fn (BankConnectionContext $c): object => $api);
    }

    public function testListKeepsTheCoreHalfOpenWindow(): void {
        $api = self::api(self::context(), ['list' => [
            ['endToEndId' => self::E2E, 'valor' => '1.00', 'horario' => '2026-12-01T00:00:00Z'],
            ['endToEndId' => 'E08561701202011202103DLBG8NQRK2X', 'valor' => '2.00', 'horario' => '2026-12-02T00:00:00Z'],
        ]]);
        $out = self::provider($api)->receivedPix(self::context(), new DateTimeImmutable('2026-12-01T00:00:00Z'),
            new DateTimeImmutable('2026-12-02T00:00:00Z'));
        $this->assertCount(1, $out);
        $this->assertSame(100, $out[0]->amountCents);
    }

    public function testBindingIsCheckedOnBothSides(): void {
        $api = self::api(new BankConnectionContext(1, 3, 'mybank', 'BRL', 'mybank/space-1/account-3', '123'), ['get' => []]);
        try {
            self::provider($api)->receivedPixById(self::context(), self::E2E);
            $this->fail('expected mismatch');
        } catch (DomainException $e) {
            $this->assertSame('pix_binding_mismatch', $e->getMessage());
        }
        try {
            self::provider(self::api(self::context(null), []))->receivedPixById(self::context(null), self::E2E);
            $this->fail('expected mismatch');
        } catch (DomainException $e) {
            $this->assertSame('pix_binding_mismatch', $e->getMessage());
        }
        $this->assertSame([], $api->calls);
    }

    public function testNotFoundIsNullAndOtherReadsAreClosedCodes(): void {
        $this->assertNull(self::provider(self::api(self::context(), ['get' => new HttpFailure(404)]))->receivedPixById(self::context(), self::E2E));
        foreach ([429 => 'pix_rate_limited', 403 => 'pix_access_rejected', 500 => 'pix_provider_unavailable', 0 => 'pix_provider_unavailable'] as $status => $code) {
            try {
                self::provider(self::api(self::context(), ['status' => new HttpFailure($status)]))->pixRefund(self::context(), self::E2E, 'R1');
                $this->fail('expected ' . $code);
            } catch (DomainException $e) {
                $this->assertSame($code, $e->getMessage());
            }
        }
    }

    public function testRefund(): void {
        $ok = self::provider(self::api(self::context(), ['refund' => ['id' => 'R1', 'valor' => '1.00', 'status' => 'EM_PROCESSAMENTO']]))
            ->refundPix(self::context(), self::E2E, 'R1', 100, 'Devolução');
        $this->assertSame(PixRefund::PROCESSING, $ok->status);
        $cases = [
            'pix_refund_unconfirmed' => ['id' => 'OTHER', 'valor' => '1.00'],
            'pix_refund_rejected' => new HttpFailure(422),
            'pix_not_found' => new HttpFailure(404),
            'pix_refund_unconfirmed ' => new HttpFailure(0),
            'pix_refund_not_sent' => new \RuntimeException('bank_request_not_sent'),
        ];
        foreach ($cases as $code => $answer) {
            try {
                self::provider(self::api(self::context(), ['refund' => $answer]))->refundPix(self::context(), self::E2E, 'R1', 100, '');
                $this->fail('expected ' . $code);
            } catch (DomainException $e) {
                $this->assertSame(trim($code), $e->getMessage());
            }
        }
        $failing = new BacenPixProvider('mybank', static fn () => throw new \RuntimeException('/secret/path'));
        try {
            $failing->refundPix(self::context(), self::E2E, 'R1', 100, '');
            $this->fail('expected not sent');
        } catch (DomainException $e) {
            $this->assertSame('pix_refund_not_sent', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }
}
