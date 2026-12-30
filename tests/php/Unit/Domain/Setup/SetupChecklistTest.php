<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Setup;

use DomainException;
use OCA\LibreFinance\Domain\Setup\SetupChecklist;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SetupChecklist::class)]
final class SetupChecklistTest extends TestCase {
    /** @return iterable<string,array{string,string,list<string>}> */
    public static function roles(): iterable {
        yield 'a household needs no company' => ['personal', 'owner', ['account', 'opening', 'categories', 'entry']];
        yield 'a manager cannot invite people' => ['organization', 'manager',
            ['company', 'account', 'opening', 'categories', 'contacts', 'entry']];
        yield 'an operator only posts' => ['business', 'operator', ['opening', 'entry']];
        yield 'a viewer has nothing to do' => ['organization', 'viewer', []];
        yield 'an auditor has nothing to do' => ['organization', 'auditor', []];
    }

    /** @param list<string> $expected */
    #[DataProvider('roles')]
    public function testStepsRespectPurposeAndRole(string $purpose, string $role, array $expected): void {
        self::assertSame($expected, array_column(SetupChecklist::steps($purpose, $role, [], []), 'id'));
    }

    public function testDoneComesFromTheRecordsAndSkippedFromThePerson(): void {
        $steps = SetupChecklist::steps('personal', 'owner', ['account' => true], ['opening']);
        self::assertSame(['id' => 'account', 'done' => true, 'skipped' => false], $steps[0]);
        self::assertSame(['id' => 'opening', 'done' => false, 'skipped' => true], $steps[1]);
    }

    public function testUnknownPurposeAndStepAreRefused(): void {
        self::assertSame(['entry'], SetupChecklist::skipped(['entry', 'entry']));
        foreach ([static fn() => SetupChecklist::purpose('bank'), static fn() => SetupChecklist::skipped(['x']),
            static fn() => SetupChecklist::skipped([['entry']])] as $call) {
            try {
                $call();
                self::fail('Accepted');
            } catch (DomainException $e) {
                self::assertStringStartsWith('invalid_setup_', $e->getMessage());
            }
        }
    }
}
