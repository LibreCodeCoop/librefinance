<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\PublicAPI\AccountTemplateInterface;
use OCA\LibreFinance\Service\AccountTemplateRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountTemplateRegistryTest extends TestCase {
    private const BUILTINS = ['starter-business', 'starter-household'];

    /** @param list<array<string,mixed>>|null $accounts */
    private static function template(string $id, string $appId = 'example_app', ?array $accounts = null,
        string $validFrom = '2026-01-01', bool $throws = false): AccountTemplateInterface {
        $accounts ??= [
            ['code' => 'G1', 'name' => 'Ativo', 'class' => 'asset', 'kind' => 'group'],
            ['code' => 'L1', 'name' => 'Caixa', 'class' => 'asset', 'parent' => 'G1',
                'nature' => 'asset', 'mappings' => ['example.ref' => '1.01']],
        ];
        return new class($id, $appId, $accounts, $validFrom, $throws) implements AccountTemplateInterface {
            public function __construct(private string $id, private string $appId, private array $accounts,
                private string $validFrom, private bool $throws) {}
            public function id(): string {
                return $this->id;
            }
            public function appId(): string {
                return $this->appId;
            }
            public function label(): string {
                return 'Synthetic ' . $this->id;
            }
            public function version(): int {
                return 3;
            }
            public function accounts(): array {
                if ($this->throws) {
                    throw new \RuntimeException('broken descriptor');
                }
                return $this->accounts;
            }
            public function mappingsValidFrom(): string {
                return $this->validFrom;
            }
        };
    }

    private static function all(): callable {
        return static fn (string $app): bool => true;
    }

    public function testBuiltInsComeFirstThenRegisteredById(): void {
        $result = AccountTemplateRegistry::evaluate([self::template('zeta'), self::template('alpha.br')], self::all(), false);
        $this->assertSame([...self::BUILTINS, 'alpha.br', 'zeta'], array_keys($result));
        $this->assertSame('librefinance', $result['starter-business']['appId']);
        $this->assertNull($result['starter-business']['label']);
        $this->assertSame('example_app', $result['alpha.br']['appId']);
        $this->assertSame('Synthetic alpha.br', $result['alpha.br']['label']);
        $this->assertSame(3, $result['alpha.br']['version']);
        $this->assertSame('2026-01-01', $result['alpha.br']['mappingsValidFrom']);
    }

    public function testBuiltInIdsAndCoreAppIdAreReserved(): void {
        $result = AccountTemplateRegistry::evaluate(
            [self::template('starter-business'), self::template('own', 'librefinance')], self::all(), false);
        $this->assertSame(self::BUILTINS, array_keys($result));
        $this->assertSame(1, $result['starter-business']['version']);
    }

    public function testDuplicatedIdRefusesEveryClaimant(): void {
        $result = AccountTemplateRegistry::evaluate(
            [self::template('chart', 'app_a'), self::template('chart', 'app_b')], self::all(), false);
        $this->assertSame(self::BUILTINS, array_keys($result));
    }

    public function testDisabledAppsInvalidIdsAndThrowingDescriptorsAreDropped(): void {
        $result = AccountTemplateRegistry::evaluate([
            self::template('off', 'disabled_app'), self::template('Bad Id'),
            self::template('broken', throws: true), self::template('on'),
        ], static fn (string $app): bool => $app !== 'disabled_app', false);
        $this->assertSame([...self::BUILTINS, 'on'], array_keys($result));
    }

    public function testOverflowKeepsOnlyBuiltIns(): void {
        $result = AccountTemplateRegistry::evaluate([self::template('chart')], self::all(), true);
        $this->assertSame(self::BUILTINS, array_keys($result));
    }

    /** @return iterable<string, array{0:list<array<string,mixed>>}> */
    public static function invalidAccounts(): iterable {
        yield 'unknown parent' => [[['code' => 'L1', 'name' => 'Caixa', 'class' => 'asset', 'parent' => 'NOPE']]];
        yield 'empty chart' => [[]];
        yield 'bad nature' => [[['code' => 'L1', 'name' => 'Caixa', 'class' => 'asset', 'nature' => 'income']]];
        yield 'bad scheme id' => [[['code' => 'L1', 'name' => 'Caixa', 'class' => 'asset', 'mappings' => ['Bad Scheme' => '1']]]];
        yield 'empty code' => [[['code' => 'L1', 'name' => 'Caixa', 'class' => 'asset', 'mappings' => ['ref' => ' ']]]];
        yield 'list mappings' => [[['code' => 'L1', 'name' => 'Caixa', 'class' => 'asset', 'mappings' => ['1.01']]]];
        yield 'too many mappings' => [[['code' => 'L1', 'name' => 'Caixa', 'class' => 'asset',
            'mappings' => ['a' => '1', 'b' => '1', 'c' => '1', 'd' => '1', 'e' => '1', 'f' => '1']]]];
    }

    /** @param list<array<string,mixed>> $accounts */
    #[DataProvider('invalidAccounts')]
    public function testInvalidTemplatesAreDropped(array $accounts): void {
        $result = AccountTemplateRegistry::evaluate([self::template('bad', accounts: $accounts)], self::all(), false);
        $this->assertSame(self::BUILTINS, array_keys($result));
    }

    public function testMappingsNeedAValidStartDate(): void {
        $result = AccountTemplateRegistry::evaluate([
            self::template('baddate', validFrom: '2026-02-30'),
            self::template('nomappings', accounts: [['code' => 'L1', 'name' => 'Caixa', 'class' => 'asset']],
                validFrom: 'ignored'),
        ], self::all(), false);
        $this->assertSame([...self::BUILTINS, 'nomappings'], array_keys($result));
        $this->assertNull($result['nomappings']['mappingsValidFrom']);
    }
}
