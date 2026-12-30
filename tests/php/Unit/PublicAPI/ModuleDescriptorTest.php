<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\PublicAPI;

use InvalidArgumentException;
use OCA\LibreFinance\PublicAPI\ModuleDescriptor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModuleDescriptorTest extends TestCase {
    public function testLegacyConstructor(): void {
        $descriptor = new ModuleDescriptor('librefinance_example', 'Example', 'Synthetic module', 'librefinance_example.page.index');

        self::assertSame(1, $descriptor->contractVersion);
        self::assertTrue($descriptor->isCompatible());
    }

    public function testExplicitVersionPreservesPermissionFloor(): void {
        $descriptor = new ModuleDescriptor('librefinance_example', 'Example', 'Synthetic module', 'librefinance_example.page.index', 'manager', 1);

        self::assertTrue($descriptor->isCompatible());
        self::assertSame('manager', $descriptor->requiredRole);
    }

    public function testFutureVersionIsIncompatible(): void {
        $descriptor = new ModuleDescriptor('librefinance_example', 'Example', 'Synthetic module', 'librefinance_example.page.index', 'viewer', 2);

        self::assertSame(2, $descriptor->contractVersion);
        self::assertFalse($descriptor->isCompatible());
    }

    public function testBuiltInRoute(): void {
        $descriptor = new ModuleDescriptor('librefinance_reports', 'Reports', 'Synthetic reports', 'librefinance.page.index');

        self::assertTrue($descriptor->isCompatible());
    }

    public static function invalidDescriptors(): array {
        return [
            'zero version' => [['librefinance_example', 'Example', 'Description', 'librefinance_example.page.index', 'viewer', 0]],
            'negative version' => [['librefinance_example', 'Example', 'Description', 'librefinance_example.page.index', 'viewer', -1]],
            'version overflow' => [['librefinance_example', 'Example', 'Description', 'librefinance_example.page.index', 'viewer', 65536]],
            'foreign app ID' => [['unrelated_app', 'Example', 'Description', 'unrelated_app.page.index']],
            'foreign app route' => [['librefinance_example', 'Example', 'Description', 'librefinance_other.page.index']],
            'invalid permission floor' => [['librefinance_example', 'Example', 'Description', 'librefinance_example.page.index', 'owner']],
            'missing label' => [['librefinance_example', '', 'Description', 'librefinance_example.page.index']],
        ];
    }

    public static function newlineValidationDescriptors(): array {
        return [
            "invalid app ID with literal terminal newline and matching prefix route" => [
                "librefinance_example\n",
                "librefinance_example\n.page.index",
                "Invalid module ID",
            ],
            "valid app ID and routeName with literal terminal newline" => [
                "librefinance_example",
                "librefinance_example.page.index\n",
                "Module route must belong to its app",
            ],
        ];
    }

    public static function versionBoundaries(): array {
        return [
            'zero is invalid' => [0, false, false],
            'one is supported' => [1, true, true],
            'two is registrable but incompatible' => [2, true, false],
            'maximum is registrable but incompatible' => [65535, true, false],
            'above maximum is invalid' => [65536, false, false],
        ];
    }

    #[DataProvider('versionBoundaries')]
    public function testVersionBoundaries(int $version, bool $valid, bool $compatible): void {
        if (!$valid) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Invalid module contract version');
        }
        $descriptor = new ModuleDescriptor('librefinance_example', 'Example', 'Synthetic module',
            'librefinance_example.page.index', 'viewer', $version);

        self::assertSame($version, $descriptor->contractVersion);
        self::assertSame($compatible, $descriptor->isCompatible());
    }

    public static function routeOwnership(): array {
        return [
            'foreign app route' => ['librefinance_example', 'librefinance_other.page.index'],
            'core page for non-allowlisted app' => ['librefinance_example', 'librefinance.page.index'],
            'uppercase route' => ['librefinance_example', 'librefinance_example.Page.index'],
            'script injection in route' => ['librefinance_example', 'librefinance_example.<script>alert(1)'],
            'path separator in route' => ['librefinance_example', 'librefinance_example.page/index'],
            'quote in route' => ['librefinance_example', 'librefinance_example.page"onload'],
            'space in route' => ['librefinance_example', 'librefinance_example.page index'],
            'bare app prefix without dot' => ['librefinance_example', 'librefinance_examplepage'],
        ];
    }

    #[DataProvider('routeOwnership')]
    public function testRouteOwnershipIsEnforced(string $appId, string $route): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Module route must belong to its app');
        new ModuleDescriptor($appId, 'Example', 'Synthetic module', $route);
    }

    public function testAllowlistedBuiltInAppsMayUseCorePage(): void {
        foreach (['librefinance_reports', 'librefinance_obligations', 'librefinance_banking',
            'librefinance_invoicing', 'librefinance_import', 'librefinance_stock'] as $appId) {
            $descriptor = new ModuleDescriptor($appId, 'Built-in', 'Synthetic', 'librefinance.page.index');
            self::assertSame('librefinance.page.index', $descriptor->routeName);
        }
    }

    public function testInvalidRoleMessage(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid module permission');
        new ModuleDescriptor('librefinance_example', 'Example', 'Synthetic module',
            'librefinance_example.page.index', 'owner');
    }

    public function testEveryDocumentedRoleIsAccepted(): void {
        foreach (['viewer', 'auditor', 'operator', 'manager'] as $role) {
            $descriptor = new ModuleDescriptor('librefinance_example', 'Example', 'Synthetic module',
                'librefinance_example.page.index', $role);
            self::assertSame($role, $descriptor->requiredRole);
        }
    }

    // RegisterModulesEvent extends OCP\EventDispatcher\Event, which the pure unit
    // suite cannot load. Its duplicate-registration (LogicException keeping the
    // first descriptor) and future-version (registrable, incompatible, ordered)
    // cases are therefore asserted against the real class in
    // tests/integration/modules.php instead of being skipped here.

    public function testImportSourceContractIsIndependentOfModuleContract(): void {
        // Import source contract v1 lives beside, not inside, the module contract: a module
        // descriptor can never carry import sources nor a destination write grant.
        self::assertSame(1, ModuleDescriptor::SUPPORTED_CONTRACT_VERSION);
        self::assertSame([1], \OCA\LibreFinance\PublicAPI\ImportSourceRegistry::SUPPORTED_CONTRACT_VERSIONS);
        $properties = array_map(static fn(\ReflectionProperty $p): string => $p->getName(),
            (new \ReflectionClass(ModuleDescriptor::class))->getProperties());
        self::assertSame(['appId', 'name', 'description', 'routeName', 'requiredRole', 'contractVersion'], $properties);
        $methods = array_map(static fn(\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(\OCA\LibreFinance\PublicAPI\ImportSourceInterface::class))->getMethods());
        self::assertSame(['sourceId', 'contractVersion', 'appId', 'formats', 'capabilities', 'createSource'], $methods);
    }

    #[DataProvider('invalidDescriptors')]
    public function testRejectsInvalidDescriptor(array $arguments): void {
        $this->expectException(InvalidArgumentException::class);
        new ModuleDescriptor(...$arguments);
    }

    #[DataProvider('newlineValidationDescriptors')]
    public function testRejectsNewlineValidation(string $appId, string $routeName, string $expectedMessage): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches("/^" . preg_quote($expectedMessage, '/') . "$/");
        new ModuleDescriptor($appId, "Example", "Synthetic module", $routeName);
    }
}
