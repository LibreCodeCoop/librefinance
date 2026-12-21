<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\Domain\Accounting\CustomAccountScheme;
use OCA\LibreFinance\PublicAPI\AccountSchemeInterface;
use OCA\LibreFinance\Service\AccountSchemeRegistry;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

final class AccountSchemeRegistryTest extends TestCase {
    /** The unit environment ships no nextcloud/ocp types: declare the one boundary used. */
    public static function setUpBeforeClass(): void {
        if (!interface_exists('OCP\\IL10N')) {
            eval('namespace OCP; interface IL10N { public function t(string $text, $parameters = []): string; }');
        }
    }

    private function custom(): CustomAccountScheme {
        $l10n = $this->createStub(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        return new CustomAccountScheme($l10n);
    }

    private static function scheme(string $id, string $appId = 'example_app'): AccountSchemeInterface {
        return new class($id, $appId) implements AccountSchemeInterface {
            public function __construct(private string $id, private string $appId) {}
            public function id(): string {
                return $this->id;
            }
            public function appId(): string {
                return $this->appId;
            }
            public function label(): string {
                return 'Synthetic ' . $this->id;
            }
            public function isValidCode(string $code): bool {
                return $code === 'X';
            }
            public function describeCode(string $code): ?string {
                return null;
            }
        };
    }

    public function testKeepsValidSchemesOfEnabledAppsSortedById(): void {
        $result = AccountSchemeRegistry::evaluate(
            [self::scheme('zeta'), $this->custom(), self::scheme('alpha.ref')],
            static fn (string $app): bool => true, false);
        $this->assertSame(['alpha.ref', 'custom', 'zeta'], array_keys($result));
    }

    public function testDuplicatedIdRefusesEveryClaimant(): void {
        $result = AccountSchemeRegistry::evaluate(
            [self::scheme('ref', 'app_a'), self::scheme('ref', 'app_b'), $this->custom()],
            static fn (string $app): bool => true, false);
        $this->assertSame(['custom'], array_keys($result));
    }

    public function testBuiltInIdCannotBeClaimedByAnotherApp(): void {
        $custom = $this->custom();
        $result = AccountSchemeRegistry::evaluate([$custom, self::scheme('custom')],
            static fn (string $app): bool => true, false);
        $this->assertSame($custom, $result['custom']);
    }

    public function testInvalidIdsAndDisabledAppsAreDropped(): void {
        $result = AccountSchemeRegistry::evaluate(
            [self::scheme('Bad Id'), self::scheme('off', 'disabled_app'), self::scheme('on')],
            static fn (string $app): bool => $app !== 'disabled_app', false);
        $this->assertSame(['on'], array_keys($result));
    }

    public function testOverflowKeepsOnlyTheBuiltInScheme(): void {
        $result = AccountSchemeRegistry::evaluate([$this->custom(), self::scheme('ref')],
            static fn (string $app): bool => true, true);
        $this->assertSame(['custom'], array_keys($result));
    }
}
