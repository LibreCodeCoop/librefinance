<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\PublicAPI;

use OCA\LibreFinance\Import\Source\AkauntingRestExportSource;
use OCA\LibreFinance\Import\Source\DiscoveryPage;
use OCA\LibreFinance\Import\Source\DiscoverySource;
use OCA\LibreFinance\PublicAPI\ImportSourceInterface;
use OCA\LibreFinance\PublicAPI\ImportSourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportSourceRegistryTest extends TestCase {
    private const MODULES = [
        ['id' => 'librefinance_import', 'enabled' => true],
        ['id' => 'librefinance_banking', 'enabled' => true],
        ['id' => 'librefinance_reports', 'enabled' => false],
    ];

    private static function provider(string $id = 'synthetic', int $version = 1,
        string $app = 'librefinance_synthetic', array $formats = ['synthetic-v1'],
        array $capabilities = ['librefinance_import']): ImportSourceInterface {
        return new class($id, $version, $app, $formats, $capabilities) implements ImportSourceInterface {
            public function __construct(private mixed $id, private mixed $version, private mixed $app,
                private mixed $formats, private mixed $capabilities) {}
            public function sourceId(): string { return $this->id; }
            public function contractVersion(): int { return $this->version; }
            public function appId(): string { return $this->app; }
            public function formats(): array { return $this->formats; }
            public function capabilities(): array { return $this->capabilities; }
            public function createSource(string $format, string $bundleJson): DiscoverySource {
                throw new \LogicException('not used');
            }
        };
    }

    /** @param list<ImportSourceInterface> $sources */
    private static function classify(array $sources, array $enabledApps = ['librefinance_synthetic'],
        array $modules = self::MODULES): array {
        $result = ImportSourceRegistry::evaluate($sources,
            static fn(string $app): bool => in_array($app, $enabledApps, true), $modules);
        return array_column(array_column($result, 'entry'), null, 'id') + ['_raw' => $result];
    }

    public function testSyntheticProviderIsAvailableAndSelectable(): void {
        $entries = self::classify([self::provider()]);
        self::assertSame('available', $entries['synthetic']['status']);
        self::assertTrue($entries['synthetic']['selectable']);
        self::assertSame([['id' => 'synthetic-v1']], $entries['synthetic']['formats']);
        self::assertFalse($entries['synthetic']['legacy']);
        self::assertNotNull($entries['_raw'][0]['source']);
        self::assertArrayNotHasKey('write', $entries['synthetic']);
    }

    public function testDuplicateIdRefusesEveryClaimant(): void {
        $entries = self::classify([self::provider(), self::provider('synthetic', 1, 'librefinance_other')],
            ['librefinance_synthetic', 'librefinance_other']);
        foreach ($entries['_raw'] as $row) {
            self::assertSame('duplicate', $row['entry']['status']);
            self::assertFalse($row['entry']['selectable']);
            self::assertNull($row['source']);
        }
    }

    public function testDisabledOwningApp(): void {
        $entries = self::classify([self::provider()], []);
        self::assertSame('disabled', $entries['synthetic']['status']);
        self::assertSame('app_disabled', $entries['synthetic']['reason']);
        self::assertFalse($entries['synthetic']['selectable']);
    }

    public function testDisabledWorkspaceModule(): void {
        $entries = self::classify([self::provider('synthetic', 1, 'librefinance_synthetic',
            ['synthetic-v1'], ['librefinance_reports'])]);
        self::assertSame('disabled', $entries['synthetic']['status']);
        self::assertSame('module_disabled', $entries['synthetic']['reason']);
    }

    public function testIncompatibleVersion(): void {
        $entries = self::classify([self::provider('synthetic', 2)]);
        self::assertSame('incompatible', $entries['synthetic']['status']);
        self::assertFalse($entries['synthetic']['selectable']);
    }

    public function testUnauthorizedCapabilityNotVisibleToCaller(): void {
        $entries = self::classify([self::provider('synthetic', 1, 'librefinance_synthetic',
            ['synthetic-v1'], ['librefinance_secret'])]);
        self::assertSame('unauthorized', $entries['synthetic']['status']);
        self::assertSame('capability_not_authorized', $entries['synthetic']['reason']);
    }

    public function testCoreImportModuleIsAlwaysRequired(): void {
        $entries = self::classify([self::provider('synthetic', 1, 'librefinance_synthetic', ['synthetic-v1'], [])],
            ['librefinance_synthetic'], [['id' => 'librefinance_import', 'enabled' => false]]);
        self::assertSame('disabled', $entries['synthetic']['status']);
        $entries = self::classify([self::provider('synthetic', 1, 'librefinance_synthetic', ['synthetic-v1'], [])],
            ['librefinance_synthetic'], []);
        self::assertSame('unauthorized', $entries['synthetic']['status']);
    }

    #[DataProvider('invalidProviders')]
    public function testInvalidDescriptorsAreNeverSelectable(ImportSourceInterface $provider, string $reason): void {
        $result = ImportSourceRegistry::evaluate([$provider], static fn(): bool => true, self::MODULES);
        self::assertSame('invalid', $result[0]['entry']['status']);
        self::assertSame($reason, $result[0]['entry']['reason']);
        self::assertFalse($result[0]['entry']['selectable']);
        self::assertNull($result[0]['source']);
    }

    public static function invalidProviders(): array {
        return [
            'uppercase id' => [self::provider('Bad'), 'invalid_source_id'],
            'path id' => [self::provider('../x'), 'invalid_source_id'],
            'short id' => [self::provider('ab'), 'invalid_source_id'],
            'bad app' => [self::provider('synthetic', 1, 'Bad App'), 'invalid_app_id'],
            'zero version' => [self::provider('synthetic', 0), 'invalid_contract_version'],
            'huge version' => [self::provider('synthetic', 70000), 'invalid_contract_version'],
            'no formats' => [self::provider('synthetic', 1, 'librefinance_synthetic', []), 'invalid_formats'],
            'bad format' => [self::provider('synthetic', 1, 'librefinance_synthetic', ['Bad Format']), 'invalid_formats'],
            'bad capability' => [self::provider('synthetic', 1, 'librefinance_synthetic', ['a-v1'], ['write']), 'invalid_capabilities'],
        ];
    }

    public function testNonProviderObjectIsInvalid(): void {
        $result = ImportSourceRegistry::evaluate([new \stdClass()], static fn(): bool => true, self::MODULES);
        self::assertSame('invalid', $result[0]['entry']['status']);
        self::assertSame('invalid-1', $result[0]['entry']['id']);
    }

    public function testThrowingAppCheckFailsClosed(): void {
        $result = ImportSourceRegistry::evaluate([self::provider()],
            static function (): bool { throw new \RuntimeException('x'); }, self::MODULES);
        self::assertSame('disabled', $result[0]['entry']['status']);
    }

    public function testLegacyAkauntingAdapterUsesTheContract(): void {
        $legacy = AkauntingRestExportSource::legacyProvider();
        $result = ImportSourceRegistry::evaluate([$legacy],
            static fn(string $app): bool => $app === 'librefinance', self::MODULES);
        self::assertSame('akaunting', $result[0]['entry']['id']);
        self::assertTrue($result[0]['entry']['legacy']);
        self::assertSame('available', $result[0]['entry']['status']);
        self::assertSame([['id' => AkauntingRestExportSource::PROFILE]], $result[0]['entry']['formats']);
        // Without optional apps the manual neutral import keeps working: no provider is required.
        self::assertSame([], ImportSourceRegistry::evaluate([], static fn(): bool => true, self::MODULES));
    }

    public function testProvidersAreOrderedAndPageObjectIsReadOnlyContract(): void {
        $result = ImportSourceRegistry::evaluate([self::provider('zeta'), self::provider('alpha')],
            static fn(): bool => true, self::MODULES);
        self::assertSame(['alpha', 'zeta'], array_column(array_column($result, 'entry'), 'id'));
        self::assertTrue(interface_exists(ImportSourceInterface::class));
        self::assertInstanceOf(DiscoveryPage::class, new DiscoveryPage('ok', 's'));
    }
}
