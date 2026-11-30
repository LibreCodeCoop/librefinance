<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Accounting;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccountHierarchy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountHierarchyTest extends TestCase {
    private static function acc(string $code, string $class = 'asset', array $extra = []): array {
        return ['code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class, ...$extra];
    }

    public function testFlatLegacyAccountsRemainPostableLeaves(): void {
        $out = AccountHierarchy::validate([self::acc('1000'), self::acc(' cash-2 ', 'asset', ['is_bank' => true])]);
        $this->assertSame('leaf', $out[0]['kind']);
        $this->assertNull($out[0]['parent']);
        $this->assertSame('CASH-2', $out[1]['code']);
        $this->assertTrue($out[1]['is_bank']);
    }

    public function testParentsPrecedeChildrenAndOrderIsStable(): void {
        $out = AccountHierarchy::validate([
            self::acc('C1', 'asset', ['parent' => 'G2']),
            self::acc('G2', 'asset', ['kind' => 'group', 'parent' => 'G1']),
            self::acc('G1', 'asset', ['kind' => 'group']),
            self::acc('L0', 'asset'),
        ]);
        $this->assertSame(['G1', 'L0', 'G2', 'C1'], array_column($out, 'code'));
    }

    public static function invalidCases(): array {
        $g = ['kind' => 'group'];
        return [
            'duplicate code case-insensitive' => [[self::acc('A1'), self::acc('a1')], 'duplicate_account_code'],
            'bad code' => [[self::acc('bad code')], 'invalid_account_code'],
            'long code' => [[self::acc(str_repeat('A', 33))], 'invalid_account_code'],
            'bad class' => [[self::acc('A1', 'income')], 'invalid_account_class'],
            'bad kind' => [[self::acc('A1', 'asset', ['kind' => 'folder'])], 'invalid_account_kind'],
            'empty name' => [[['code' => 'A1', 'name' => ' ', 'class' => 'asset']], 'invalid_account'],
            'bank liability' => [[self::acc('A1', 'liability', ['is_bank' => true])], 'invalid_bank_class'],
            'bank group' => [[self::acc('A1', 'asset', $g + ['is_bank' => true])], 'invalid_bank_class'],
            'self parent' => [[self::acc('A1', 'asset', $g + ['parent' => 'A1'])], 'hierarchy_cycle'],
            'two cycle' => [[
                self::acc('A', 'asset', $g + ['parent' => 'B']), self::acc('B', 'asset', $g + ['parent' => 'A']),
            ], 'hierarchy_cycle'],
            'unknown parent' => [[self::acc('A1', 'asset', ['parent' => 'NOPE'])], 'unknown_parent'],
            'leaf as parent' => [[self::acc('L'), self::acc('C', 'asset', ['parent' => 'L'])], 'parent_not_group'],
            'class mismatch' => [[self::acc('G', 'asset', $g), self::acc('C', 'expense', ['parent' => 'G'])], 'parent_class_mismatch'],
            'cross workspace' => [[
                self::acc('G', 'asset', $g + ['space_id' => 1]), self::acc('C', 'asset', ['parent' => 'G', 'space_id' => 2]),
            ], 'parent_space_mismatch'],
            'bad space' => [[self::acc('A1', 'asset', ['space_id' => 0])], 'invalid_account'],
        ];
    }

    #[DataProvider('invalidCases')]
    public function testInvalidInputs(array $accounts, string $error): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($error);
        AccountHierarchy::validate($accounts);
    }

    public function testDepthIsBounded(): void {
        $accounts = [];
        for ($i = 1; $i <= 9; $i++) {
            $accounts[] = self::acc('G' . $i, 'asset', ['kind' => 'group', 'parent' => $i > 1 ? 'G' . ($i - 1) : null]);
        }
        $this->expectExceptionMessage('hierarchy_too_deep');
        AccountHierarchy::validate($accounts);
    }

    private static function template(): array {
        return ['id' => 'synthetic.basic', 'version' => 1, 'accounts' => [
            self::acc('1', 'asset', ['kind' => 'group']),
            self::acc('11', 'asset', ['parent' => '1']),
            self::acc('12', 'asset', ['parent' => '1', 'is_bank' => true]),
            self::acc('4', 'revenue'),
        ]];
    }

    public function testPreviewDoesNotMutateAndRequiresConfirmation(): void {
        $template = self::template();
        $copy = $template;
        $preview = AccountHierarchy::previewTemplate($template);
        $this->assertSame($copy, $template);
        $this->assertSame(['1', '4', '11', '12'], array_column($preview['create'], 'code'));
        $this->assertSame([], $preview['unchanged']);
        $this->assertTrue($preview['requires_confirmation']);
        $this->assertSame($preview['digest'], AccountHierarchy::previewTemplate($template)['digest']);
    }

    public function testReplayCreatesNothingAndKeepsExistingFlatAccounts(): void {
        $existing = [self::acc('1', 'asset', ['kind' => 'group']), self::acc('11'), self::acc('99', 'expense')];
        $preview = AccountHierarchy::previewTemplate(self::template(), $existing);
        $this->assertSame(['4', '12'], array_column($preview['create'], 'code'));
        $this->assertSame(['1', '11'], $preview['unchanged']);

        $all = array_merge($existing, $preview['create']);
        $replay = AccountHierarchy::previewTemplate(self::template(), $all);
        $this->assertSame([], $replay['create']);
        $this->assertCount(4, $replay['unchanged']);
    }

    public function testExistingLeafIsNotConvertedToGroup(): void {
        $this->expectExceptionMessage('template_code_conflict');
        AccountHierarchy::previewTemplate(self::template(), [self::acc('1', 'asset')]);
    }

    public function testExistingClassChangeRejected(): void {
        $this->expectExceptionMessage('template_code_conflict');
        AccountHierarchy::previewTemplate(self::template(), [self::acc('4', 'expense')]);
    }

    public function testRetainedAncestryDepthIsChecked(): void {
        $existing = [];
        for ($i = 1; $i <= 8; $i++) {
            $existing[] = self::acc('G' . $i, 'asset', ['kind' => 'group', 'parent' => $i > 1 ? 'G' . ($i - 1) : null]);
        }
        $template = ['id' => 'synthetic.deep', 'version' => 1, 'accounts' => [
            self::acc('G8', 'asset', ['kind' => 'group']),
            self::acc('C', 'asset', ['parent' => 'G8']),
        ]];
        $this->expectExceptionMessage('hierarchy_too_deep');
        AccountHierarchy::previewTemplate($template, $existing);
    }

    public function testRetainedAncestryAtMaxDepthIsAccepted(): void {
        $existing = [];
        for ($i = 1; $i <= 7; $i++) {
            $existing[] = self::acc('G' . $i, 'asset', ['kind' => 'group', 'parent' => $i > 1 ? 'G' . ($i - 1) : null]);
        }
        $template = ['id' => 'synthetic.deep', 'version' => 1, 'accounts' => [
            self::acc('G7', 'asset', ['kind' => 'group']),
            self::acc('C', 'asset', ['parent' => 'G7']),
        ]];
        $preview = AccountHierarchy::previewTemplate($template, $existing);
        $this->assertSame(['C'], array_column($preview['create'], 'code'));
    }

    public function testRetainedParentSpaceMismatchRejected(): void {
        $existing = [self::acc('G', 'asset', ['kind' => 'group', 'space_id' => 1])];
        $template = ['id' => 'synthetic.space', 'version' => 1, 'accounts' => [
            self::acc('G', 'asset', ['kind' => 'group']),
            self::acc('C', 'asset', ['parent' => 'G']),
        ]];
        $this->expectExceptionMessage('parent_space_mismatch');
        AccountHierarchy::previewTemplate($template, $existing);
    }

    public function testRetainedParentMatchingSpaceAccepted(): void {
        $existing = [self::acc('G', 'asset', ['kind' => 'group', 'space_id' => 1])];
        $template = ['id' => 'synthetic.space', 'version' => 1, 'accounts' => [
            self::acc('G', 'asset', ['kind' => 'group', 'space_id' => 1]),
            self::acc('C', 'asset', ['parent' => 'G', 'space_id' => 1]),
        ]];
        $preview = AccountHierarchy::previewTemplate($template, $existing);
        $this->assertSame(['C'], array_column($preview['create'], 'code'));
    }

    public function testAmbiguousExistingCodesRejected(): void {
        $this->expectExceptionMessage('duplicate_account_code');
        AccountHierarchy::previewTemplate(self::template(), [self::acc('11'), self::acc('11')]);
    }

    public static function badTemplates(): array {
        $ok = self::template();
        return [
            'no id' => [array_diff_key($ok, ['id' => 1]), 'invalid_template_identity'],
            'uppercase id' => [['id' => 'Basic'] + $ok, 'invalid_template_identity'],
            'long id' => [['id' => str_repeat('a', 65)] + $ok, 'invalid_template_identity'],
            'string version' => [['version' => '1'] + $ok, 'invalid_template_identity'],
            'zero version' => [['version' => 0] + $ok, 'invalid_template_identity'],
            'no accounts' => [['accounts' => []] + $ok, 'invalid_template'],
            'cycle inside' => [['accounts' => [
                self::acc('A', 'asset', ['kind' => 'group', 'parent' => 'B']),
                self::acc('B', 'asset', ['kind' => 'group', 'parent' => 'A']),
            ]] + $ok, 'hierarchy_cycle'],
        ];
    }

    #[DataProvider('badTemplates')]
    public function testInvalidTemplates(array $template, string $error): void {
        $this->expectExceptionMessage($error);
        AccountHierarchy::previewTemplate($template);
    }

    public function testCatalogRejectsAmbiguousIdentity(): void {
        AccountHierarchy::validateCatalog([self::template(), ['id' => 'synthetic.other'] + self::template()]);
        $this->expectExceptionMessage('ambiguous_template_identity');
        AccountHierarchy::validateCatalog([self::template(), self::template()]);
    }

    public function testRollupCountsEachLeafOnce(): void {
        $accounts = self::template()['accounts'];
        $totals = AccountHierarchy::rollup($accounts, ['11' => 1050, '12' => -25, '4' => 700, '1' => 0]);
        $this->assertSame(1025, $totals['1']);
        $this->assertSame(1050, $totals['11']);
        $this->assertSame(700, $totals['4']);
    }

    public function testRollupRejectsGroupBalanceUnknownAndOverflow(): void {
        $accounts = self::template()['accounts'];
        foreach ([['1' => 5], ['ZZ' => 1], ['11' => 1.5]] as $balances) {
            try {
                AccountHierarchy::rollup($accounts, $balances);
                $this->fail('expected failure');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectExceptionMessage('balance_overflow');
        AccountHierarchy::rollup($accounts, ['11' => PHP_INT_MAX, '12' => 1]);
    }
}
