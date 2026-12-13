<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\PublicAPI;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

class FinanceApiTest extends TestCase {
    /** A FinanceApi whose capability gate is open; no collaborator is ever reached by the date guard. */
    private function api(): FinanceApi {
        $api = new class() extends FinanceApi {
            public function __construct() {}

            public function requireModuleCapability(int $spaceId, string $moduleId, string $capability): void {}
        };
        return (new ReflectionClass($api))->newInstanceWithoutConstructor();
    }

    /** @return array<string,array{string}> */
    public static function impossibleDates(): array {
        return [
            'month and day out of range' => ['2026-99-99'],
            'february 30th' => ['2026-02-30'],
            'month 13' => ['2026-13-01'],
            'non leap day' => ['2025-02-29'],
            'zero year' => ['0000-01-01'],
            'bad shape' => ['2026-2-28'],
            'empty' => [''],
        ];
    }

    #[DataProvider('impossibleDates')]
    public function testBankClosingBalanceRejectsImpossibleCalendarDates(string $date): void {
        try {
            $this->api()->bankClosingBalance(1, $date);
            self::fail('invalid date accepted');
        } catch (DomainException $e) {
            self::assertSame('invalid_date', $e->getMessage());
        }
    }

    public function testBankClosingBalanceAcceptsARealDateAtTheGuard(): void {
        foreach (['2026-02-28', '2024-02-29'] as $date) {
            try {
                $this->api()->bankClosingBalance(1, $date);
            } catch (Throwable $e) {
                // Past the guard the uninitialised collaborators fail; only invalid_date would be a regression.
                self::assertNotSame('invalid_date', $e->getMessage(), $date);
            }
        }
        self::assertTrue(true);
    }
}
