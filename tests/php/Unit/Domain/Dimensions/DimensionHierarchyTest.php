<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Dimensions;

use DomainException;
use OCA\LibreFinance\Domain\Dimensions\DimensionHierarchy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DimensionHierarchyTest extends TestCase {
    private static function value(string $id, string $code, ?string $parent = null, string $label = 'Label'): array {
        return ['id' => $id, 'code' => $code, 'label' => $label, 'parentId' => $parent];
    }

    private static function tree(): DimensionHierarchy {
        return DimensionHierarchy::fromValues('ws-1', 'def-1', [
            self::value('v1', 'ROOT'),
            self::value('v2', 'CHILD', 'v1'),
            self::value('v3', 'LEAF', 'v2'),
        ]);
    }

    public function testValidTreeAndAncestry(): void {
        $tree = self::tree();
        self::assertSame(['v2', 'v1'], $tree->ancestors('v3'));
        self::assertSame(3, $tree->depth('v3'));
        self::assertSame(1, $tree->depth('v1'));
        self::assertTrue($tree->has('v2'));
        self::assertFalse($tree->has('missing'));
        self::assertCount(3, $tree->toArray());
    }

    public function testParentMayAppearAfterChild(): void {
        $tree = DimensionHierarchy::fromValues('ws-1', 'def-1', [
            self::value('b', 'B', 'a'), self::value('a', 'A'),
        ]);
        self::assertSame(['a'], $tree->ancestors('b'));
    }

    public function testLabelIsDisplayOnlyAndDuplicatesAreAllowed(): void {
        $tree = DimensionHierarchy::fromValues('ws-1', 'def-1', [
            self::value('v1', 'A', null, ' Same '), self::value('v2', 'B', null, 'Same'),
        ]);
        self::assertSame('Same', $tree->get('v1')['label']);
        self::assertSame('A', $tree->get('v1')['code']);
    }

    public function testRevisionKeepsStableIdentityAndCode(): void {
        $revised = self::tree()->withRevision('v3', 'Renamed', 'v1');
        self::assertSame('Renamed', $revised->get('v3')['label']);
        self::assertSame('LEAF', $revised->get('v3')['code']);
        self::assertSame(['v1'], $revised->ancestors('v3'));
        self::assertSame('Label', self::tree()->get('v3')['label']);
    }

    public function testWithValueAddsChild(): void {
        $tree = self::tree()->withValue(self::value('v4', 'NEW', 'v3'));
        self::assertSame(4, $tree->depth('v4'));
    }

    public function testRevisionCycleRejected(): void {
        $this->expectExceptionObject(new DomainException('hierarchy_cycle'));
        self::tree()->withRevision('v1', 'Root', 'v3');
    }

    public function testSelfParentRejected(): void {
        $this->expectExceptionObject(new DomainException('hierarchy_cycle'));
        DimensionHierarchy::fromValues('ws-1', 'def-1', [self::value('v1', 'A', 'v1')]);
    }

    public function testUnknownRevisionTargetRejected(): void {
        $this->expectExceptionObject(new DomainException('unknown_value'));
        self::tree()->withRevision('nope', 'X', null);
    }

    public function testDepthBoundAcceptedAndExceeded(): void {
        $values = [];
        for ($i = 1; $i <= DimensionHierarchy::MAX_DEPTH; $i++) {
            $values[] = self::value("n$i", "C$i", $i === 1 ? null : 'n' . ($i - 1));
        }
        $tree = DimensionHierarchy::fromValues('ws-1', 'def-1', $values);
        self::assertSame(DimensionHierarchy::MAX_DEPTH, $tree->depth('n' . DimensionHierarchy::MAX_DEPTH));
        $this->expectExceptionObject(new DomainException('hierarchy_too_deep'));
        $tree->withValue(self::value('extra', 'EXTRA', 'n' . DimensionHierarchy::MAX_DEPTH));
    }

    public function testValueCountBound(): void {
        $values = [];
        for ($i = 0; $i <= DimensionHierarchy::MAX_VALUES; $i++) {
            $values[] = self::value("v$i", "C$i");
        }
        $this->expectExceptionObject(new DomainException('too_many_values'));
        DimensionHierarchy::fromValues('ws-1', 'def-1', $values);
    }

    public static function invalidInputs(): array {
        return [
            'duplicate code' => [[self::value('a', 'X'), self::value('b', 'X')], 'duplicate_code'],
            'duplicate code case-insensitive' => [[self::value('a', 'X'), self::value('b', 'x')], 'duplicate_code'],
            'duplicate id' => [[self::value('a', 'X'), self::value('a', 'Y')], 'duplicate_value_id'],
            'foreign parent' => [[self::value('a', 'X', 'elsewhere')], 'foreign_parent'],
            'two-node cycle' => [[self::value('a', 'X', 'b'), self::value('b', 'Y', 'a')], 'hierarchy_cycle'],
            'foreign workspace' => [[self::value('a', 'X') + ['workspaceId' => 'ws-2']], 'foreign_scope'],
            'foreign definition' => [[self::value('a', 'X') + ['definitionId' => 'def-2']], 'foreign_scope'],
            'blank label' => [[self::value('a', 'X', null, '  ')], 'invalid_label'],
            'bad code' => [[self::value('a', 'has space')], 'invalid_code'],
            'empty id' => [[self::value('', 'X')], 'invalid_value_id'],
            'non-string parent' => [[['id' => 'a', 'code' => 'X', 'label' => 'L', 'parentId' => 5]], 'invalid_parent'],
            'non-array entry' => [['nope'], 'invalid_value'],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidInputsRejected(array $values, string $error): void {
        $this->expectExceptionObject(new DomainException($error));
        DimensionHierarchy::fromValues('ws-1', 'def-1', $values);
    }

    public function testInvalidScopeIdentifiersRejected(): void {
        $this->expectExceptionObject(new DomainException('invalid_workspace'));
        DimensionHierarchy::fromValues('', 'def-1', []);
    }

    public function testInvalidDefinitionRejected(): void {
        $this->expectExceptionObject(new DomainException('invalid_definition'));
        DimensionHierarchy::fromValues('ws-1', 'bad id', []);
    }

    public static function invalidRevisions(): array {
        return [
            'unknown parent' => ['v3', 'Label', 'elsewhere', 'foreign_parent'],
            'empty parent' => ['v3', 'Label', '', 'invalid_parent'],
            'blank label' => ['v3', '   ', 'v1', 'invalid_label'],
            'overlong label' => ['v3', str_repeat('x', DimensionHierarchy::MAX_LABEL_LENGTH + 1), 'v1', 'invalid_label'],
            'self parent' => ['v3', 'Label', 'v3', 'hierarchy_cycle'],
        ];
    }

    #[DataProvider('invalidRevisions')]
    public function testInvalidRevisionsRejected(string $id, string $label, ?string $parent, string $error): void {
        $this->expectExceptionObject(new DomainException($error));
        self::tree()->withRevision($id, $label, $parent);
    }

    public function testLabelLengthBoundary(): void {
        $label = str_repeat('x', DimensionHierarchy::MAX_LABEL_LENGTH);
        $tree = DimensionHierarchy::fromValues('ws-1', 'def-1', [self::value('a', 'X', null, $label)]);
        self::assertSame($label, $tree->get('a')['label']);
    }

    public function testCodeLengthBoundary(): void {
        $code = str_repeat('c', DimensionHierarchy::MAX_CODE_LENGTH);
        $tree = DimensionHierarchy::fromValues('ws-1', 'def-1', [self::value('a', $code)]);
        self::assertSame($code, $tree->get('a')['code']);
        $this->expectExceptionObject(new DomainException('invalid_code'));
        DimensionHierarchy::fromValues('ws-1', 'def-1', [self::value('a', $code . 'c')]);
    }

    public function testNonStringScopeValueRejected(): void {
        $this->expectExceptionObject(new DomainException('foreign_scope'));
        DimensionHierarchy::fromValues('ws-1', 'def-1', [self::value('a', 'X') + ['workspaceId' => 5]]);
    }

    public function testEmptyParentIdRejected(): void {
        $this->expectExceptionObject(new DomainException('invalid_parent'));
        DimensionHierarchy::fromValues('ws-1', 'def-1', [self::value('a', 'X', '')]);
    }

    public function testWithValueAndRevisionLeaveOriginalUnchanged(): void {
        $tree = self::tree();
        $before = $tree->toArray();
        $tree->withValue(self::value('v4', 'NEW', 'v3'));
        $tree->withRevision('v3', 'Renamed', 'v1');
        self::assertSame($before, $tree->toArray());
        self::assertFalse($tree->has('v4'));
    }

    public function testWithValueRejectsDuplicateCodeAndId(): void {
        try {
            self::tree()->withValue(self::value('v9', 'root'));
            self::fail('duplicate code expected');
        } catch (DomainException $e) {
            self::assertSame('duplicate_code', $e->getMessage());
        }
        $this->expectExceptionObject(new DomainException('duplicate_value_id'));
        self::tree()->withValue(self::value('v1', 'OTHER'));
    }

    public function testArchiveKeepsValueResolvableAndBumpsRevision(): void {
        $archived = self::tree()->withArchived('v2', true);
        self::assertSame('archived', $archived->get('v2')['status']);
        self::assertSame(2, $archived->get('v2')['revision']);
        self::assertSame(['v2', 'v1'], $archived->ancestors('v3'));
        self::assertFalse($archived->isSelectable('v2'));
        self::assertFalse($archived->isSelectable('v3'));
        self::assertTrue($archived->isSelectable('v1'));
        self::assertTrue($archived->withArchived('v2', false)->isSelectable('v3'));
        self::assertSame('active', self::tree()->get('v2')['status']);
    }

    public function testRevisionBumpsAndStaleRevisionRejected(): void {
        $revised = self::tree()->withRevision('v3', 'New', 'v1', 1);
        self::assertSame(2, $revised->get('v3')['revision']);
        $this->expectExceptionObject(new DomainException('stale_revision'));
        $revised->withRevision('v3', 'Other', 'v1', 1);
    }

    public function testArchiveUnknownValueRejected(): void {
        $this->expectExceptionObject(new DomainException('unknown_value'));
        self::tree()->withArchived('nope', true);
    }

    public static function invalidMetadata(): array {
        return [
            'bad status' => [['status' => 'deleted'], 'invalid_status'],
            'zero revision' => [['revision' => 0], 'invalid_revision'],
            'string revision' => [['revision' => '1'], 'invalid_revision'],
            'bad date' => [['effectiveFrom' => '2026-02-30'], 'invalid_effective_date'],
            'non-string date' => [['effectiveTo' => 20260101], 'invalid_effective_date'],
            'reversed range' => [['effectiveFrom' => '2026-05-01', 'effectiveTo' => '2026-04-01'], 'invalid_effective_range'],
        ];
    }

    #[DataProvider('invalidMetadata')]
    public function testInvalidMetadataRejected(array $extra, string $error): void {
        $this->expectExceptionObject(new DomainException($error));
        DimensionHierarchy::fromValues('ws-1', 'def-1', [self::value('a', 'X') + $extra]);
    }

    public function testEffectiveDatesAndNumericIdentifiersAccepted(): void {
        $tree = DimensionHierarchy::fromValues('12', '34', [
            self::value('56', 'X') + ['effectiveFrom' => '2026-01-01', 'effectiveTo' => '2026-01-01'],
        ]);
        self::assertSame('2026-01-01', $tree->get('56')['effectiveFrom']);
        self::assertSame('12', $tree->workspaceId);
    }

    public function testMatchingExplicitScopeAccepted(): void {
        $tree = DimensionHierarchy::fromValues('ws-1', 'def-1', [
            self::value('a', 'X') + ['workspaceId' => 'ws-1', 'definitionId' => 'def-1'],
        ]);
        self::assertTrue($tree->has('a'));
    }
}
