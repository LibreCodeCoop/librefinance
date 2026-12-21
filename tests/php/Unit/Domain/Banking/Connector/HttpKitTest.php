<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Connector;

use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Connector\ConnectionBinding;
use OCA\LibreFinance\Domain\Banking\Connector\FailureCodes;
use OCA\LibreFinance\Domain\Banking\Connector\Http\BearerTokens;
use OCA\LibreFinance\Domain\Banking\Connector\Http\CurlTransport;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpFailure;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpRequest;
use OCA\LibreFinance\Domain\Banking\Connector\Http\HttpResponse;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use PHPUnit\Framework\TestCase;

final class HttpKitTest extends TestCase {
    public function testRequestAcceptsOnlyAllowlistedHttpsAndCleanHeaders(): void {
        $ok = new HttpRequest('GET', 'https://api.example.test/x?y=1', ['Authorization: Bearer abc'], null, null, ['api.example.test']);
        $this->assertSame('GET', $ok->method);
        foreach ([
            ['GET', 'http://api.example.test/x', []],
            ['GET', 'https://evil.test/x', []],
            ['GET', 'https://user:pw@api.example.test/x', []],
            ['TRACE', 'https://api.example.test/x', []],
            ['GET', 'https://api.example.test/x', ["X-A: b\r\nX-Injected: c"]],
        ] as [$method, $url, $headers]) {
            try {
                new HttpRequest($method, $url, $headers, null, null, ['api.example.test']);
                $this->fail('accepted ' . $url);
            } catch (InvalidArgumentException $e) {
                $this->assertSame('invalid_bank_http_request', $e->getMessage());
            }
        }
    }

    public function testResponseJsonAndFailures(): void {
        $this->assertSame(['a' => 1], (new HttpResponse(200, '{"a":1}'))->json());
        $this->assertSame([], (new HttpResponse(204, ''))->json());
        try {
            (new HttpResponse(422, '{"error_messages":[{"code":"40002","description":"must be a future date","parameter_name":"qr_codes[0].expiration_date"}]}',
                ['retry-after' => '5']))->json(true);
            $this->fail('expected failure');
        } catch (HttpFailure $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('bank_api_request_failed', $e->getMessage());
            $this->assertSame('qr_codes[0].expiration_date: must be a future date', $e->problem);
            $this->assertSame(5, $e->retryDelaySeconds());
        }
        $this->expectExceptionObject(new \RuntimeException('bank_api_response_invalid'));
        (new HttpResponse(200, '"text"'))->json();
    }

    public function testProblemTextFromBacenViolations(): void {
        $this->assertSame('Cobrança inválida. (valor.original: formato)',
            HttpFailure::problemFrom('{"title":"x","detail":"Cobrança inválida.","violacoes":[{"razao":"formato","propriedade":"valor.original"}]}'));
        $this->assertNull(HttpFailure::problemFrom('not json'));
        $this->assertSame(3600, HttpFailure::parseRetryAfter('99999'));
        $this->assertSame(120, HttpFailure::parseRetryAfter('Thu, 01 Jan 2026 00:02:00 GMT', 1767225600));
        $this->assertNull(HttpFailure::parseRetryAfter('tomorrow'));
    }

    public function testProxyRule(): void {
        $this->assertNull(CurlTransport::proxyFrom(''));
        $this->assertSame('http://proxy.test:3128', CurlTransport::proxyFrom('http://proxy.test:3128/'));
        $this->expectExceptionObject(new InvalidArgumentException('bank_proxy_invalid'));
        CurlTransport::proxyFrom('http://user:pw@proxy.test:3128');
    }

    public function testTokensAreCachedPerScopeUntilAMinuteBeforeExpiry(): void {
        $now = 1000;
        $issued = [];
        $tokens = new BearerTokens(function (string $scope) use (&$issued): array {
            $issued[] = $scope;
            return ['access_token' => 'tok-' . $scope . '-' . count($issued), 'expires_in' => 120];
        }, function () use (&$now): int {
            return $now;
        });
        $this->assertSame('tok-pix.read-1', $tokens->token('pix.read'));
        $this->assertSame('tok-pix.read-1', $tokens->token('pix.read'));
        $this->assertSame('tok-cob.read-2', $tokens->token('cob.read'));
        $now += 61;
        $this->assertSame('tok-pix.read-3', $tokens->token('pix.read'));
        $tokens->forget('pix.read');
        $this->assertSame('tok-pix.read-4', $tokens->token('pix.read'));
        $bad = new BearerTokens(fn () => ['access_token' => "a\nb"]);
        $this->expectExceptionObject(new \RuntimeException('bank_api_token_invalid'));
        $bad->token('x');
    }

    public function testFailureCodes(): void {
        $this->assertSame('charge_not_found', FailureCodes::read('charge', new HttpFailure(404)));
        $this->assertSame('charge_rejected', FailureCodes::write('charge', new HttpFailure(404), 'charge_unconfirmed'));
        $this->assertSame('charge_unconfirmed', FailureCodes::write('charge', new HttpFailure(502), 'charge_unconfirmed'));
        $this->assertSame('charge_not_sent', FailureCodes::write('charge', new \RuntimeException('bank_request_not_sent'), 'charge_unconfirmed', 'charge_not_sent'));
        $this->assertSame('charge_payer_invalid', FailureCodes::write('charge', new DomainException('charge_payer_invalid'), 'charge_unconfirmed'));
        $this->assertSame('charge_not_found', FailureCodes::cancel('charge', new HttpFailure(404), 'charge_unconfirmed'));
        $this->assertSame('charge_rejected', FailureCodes::cancel('charge', new HttpFailure(409), 'charge_unconfirmed'));
        // A create that conflicts may already exist: never "nothing created".
        $this->assertSame('charge_unconfirmed', FailureCodes::write('charge', new HttpFailure(409), 'charge_unconfirmed'));
        $this->assertSame('pix_provider_unavailable', FailureCodes::read('pix', new DomainException('charge_not_found')));
    }

    public function testBinding(): void {
        $ctx = new BankConnectionContext(1, 2, 'mybank', 'BRL', 'mybank/space-1/account-2', '9');
        ConnectionBinding::assertContext($ctx, 'mybank', 'balance');
        try {
            ConnectionBinding::assertContext($ctx, 'other', 'balance');
            $this->fail('expected mismatch');
        } catch (DomainException $e) {
            $this->assertSame('balance_binding_mismatch', $e->getMessage());
        }
        $client = ConnectionBinding::client($ctx, 'mybank', 'balance', fn () => $ctx, BankConnectionContext::class, fn ($c) => $c);
        $this->assertSame($ctx, $client);
        try {
            ConnectionBinding::client($ctx, 'mybank', 'balance', fn () => null, BankConnectionContext::class, fn ($c) => $c);
            $this->fail('expected unavailable');
        } catch (DomainException $e) {
            $this->assertSame('balance_provider_unavailable', $e->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        ConnectionBinding::assertContext($ctx, 'mybank', 'nfse');
    }
}
