<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\Service\CustomFieldService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CustomFieldServiceTest extends TestCase {
    private const STORED = [
        101 => [7 => '12', 8 => '"a"'],
        102 => [7 => '13'],
        103 => [8 => '"c"'],
    ];

    public function testAModuleFieldServesItsAppAndTheModuleItNames(): void {
        self::assertTrue(CustomFieldService::servesModule('librefinance_a', null, 'librefinance_a'));
        self::assertTrue(CustomFieldService::servesModule('librefinance_a', 'librefinance_a', 'librefinance_a'));
        self::assertTrue(CustomFieldService::servesModule('librefinance_a_plugin', 'librefinance_a', 'librefinance_a'));
        self::assertTrue(CustomFieldService::servesModule('librefinance_a_plugin', 'librefinance_a', 'librefinance_a_plugin'));
        self::assertFalse(CustomFieldService::servesModule('librefinance_a_plugin', 'librefinance_a', 'librefinance_b'));
        self::assertFalse(CustomFieldService::servesModule('librefinance_a_plugin', null, 'librefinance_a'));
        self::assertFalse(CustomFieldService::servesModule(null, null, 'librefinance_a'));
    }

    public function testItemValuesFollowTheStoredLineTheyName(): void {
        // The second item was removed and the first two swapped places; a new item is added.
        $lines = [['id' => 103], ['id' => 101], ['description' => 'new']];
        self::assertSame([0 => [8 => '"c"'], 1 => [7 => '12', 8 => '"a"']],
            CustomFieldService::carryLineValues([101, 102, 103], $lines, self::STORED, []));
    }

    public function testSubmittedItemValuesReplaceAndClear(): void {
        $lines = [['id' => 101], ['id' => 102]];
        $submitted = [0 => [7 => 'null'], 1 => [8 => '"b"']];
        self::assertSame([0 => [8 => '"a"'], 1 => [7 => '13', 8 => '"b"']],
            CustomFieldService::carryLineValues([101, 102, 103], $lines, self::STORED, $submitted));
    }

    public function testLinesWithoutIdsKeepValuesByPosition(): void {
        $lines = [['description' => 'x'], ['description' => 'y']];
        self::assertSame([0 => [7 => '12', 8 => '"a"'], 1 => [7 => '13']],
            CustomFieldService::carryLineValues([101, 102, 103], $lines, self::STORED, []));
    }

    public function testAStoredLineGivesItsValuesOnce(): void {
        $lines = [['id' => 101], ['id' => 101]];
        self::assertSame([0 => [7 => '12', 8 => '"a"']],
            CustomFieldService::carryLineValues([101, 102], $lines, self::STORED, []));
    }

    public function testAnIdOfAnotherDocumentCarriesNothing(): void {
        self::assertSame([], CustomFieldService::carryLineValues([101], [['id' => 999]], self::STORED, []));
    }

    public function testFilterTokens(): void {
        self::assertSame([12, '__any__'], CustomFieldService::filterToken('12:__any__', 'bad'));
        self::assertSame([3, 'a:b'], CustomFieldService::filterToken('3:a:b', 'bad'));
    }

    /** @return array<string,array{mixed}> */
    public static function badTokens(): array {
        return ['no value' => ['12:'], 'no id' => [':x'], 'zero id' => ['0:x'], 'not a string' => [12],
            'too long' => ['1:' . str_repeat('x', 201)], 'no colon' => ['12']];
    }

    #[DataProvider('badTokens')]
    public function testBadFilterTokensAreRefused(mixed $token): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('bad');
        CustomFieldService::filterToken($token, 'bad');
    }

    public function testOutflowFieldsApplyWhereMoneyLeaves(): void {
        self::assertSame('out', CustomFieldService::direction(-10));
        self::assertSame('in', CustomFieldService::direction(10));
        self::assertNull(CustomFieldService::direction(0));
        self::assertTrue(CustomFieldService::applies('outflow', 'out'));
        self::assertFalse(CustomFieldService::applies('outflow', 'in'));
        self::assertFalse(CustomFieldService::applies('outflow', null));
        self::assertTrue(CustomFieldService::applies('inflow', 'in'));
        self::assertTrue(CustomFieldService::applies('any', null));
    }

    public function testContactValuesAreIds(): void {
        self::assertTrue(CustomFieldService::acceptsExactly('text', [], 'x'));
        $validate = new \ReflectionMethod(CustomFieldService::class, 'validateOne');
        self::assertSame(42, $validate->invoke(null, ['type' => 'contact', 'options' => []], 42));
        self::assertSame(42, $validate->invoke(null, ['type' => 'contact', 'options' => []], '42'));
        foreach ([0, -1, '0', 'x', 1.5, true] as $bad) {
            try {
                $validate->invoke(null, ['type' => 'contact', 'options' => []], $bad);
                self::fail('accepted ' . var_export($bad, true));
            } catch (DomainException $e) {
                self::assertSame('invalid_custom_field_value', $e->getMessage());
            }
        }
    }
}
