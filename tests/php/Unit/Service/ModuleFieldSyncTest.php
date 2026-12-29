<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\PublicAPI\ModuleFieldDescriptor;
use OCA\LibreFinance\Service\ModuleFieldSync;
use PHPUnit\Framework\TestCase;

final class ModuleFieldSyncTest extends TestCase {
    private static function origin(string $label = 'Origin', array $kinds = ['bill', 'journal']): ModuleFieldDescriptor {
        return new ModuleFieldDescriptor('librefinance_example', 'origin', $kinds, 'contact', $label,
            'Who asked for it.', 'Example', appliesTo: in_array('journal', $kinds, true) ? ['journal' => 'outflow'] : [],
            defaultFrom: ['entity' => 'contact', 'key' => 'default_origin']);
    }

    /** A stored row as the database returns it (strings and integers mixed). */
    private static function stored(int $id, array $row): array {
        return $row + ['id' => (string)$id, 'active' => 1, 'sort_order' => '0', 'options_json' => '[]',
            'help_text' => null, 'section_label' => null, 'applies_to' => null, 'default_from' => null,
            'owner_app' => null, 'field_type' => 'text', 'label' => 'Label'];
    }

    public function testCreatesTheMissingFieldsOnEachKind(): void {
        $plan = ModuleFieldSync::plan([self::origin()], []);
        self::assertSame([], $plan['update']);
        self::assertCount(2, $plan['insert']);
        [$bill, $journal] = $plan['insert'];
        self::assertSame(['bill', 'origin', 'librefinance_example', 'contact', null, '{"entity":"contact","key":"default_origin"}'],
            [$bill['entity_kind'], $bill['field_key'], $bill['owner_app'], $bill['field_type'], $bill['applies_to'], $bill['default_from']]);
        self::assertSame(['journal', 'outflow', null], [$journal['entity_kind'], $journal['applies_to'], $journal['default_from']]);
        self::assertSame('Example', $bill['section_label']);
        self::assertSame('Who asked for it.', $bill['help_text']);
    }

    public function testNothingToDoWhenInStep(): void {
        $rows = array_values(array_map(static fn(array $row, int $i): array => ['id' => $i + 1] + $row,
            array_values(ModuleFieldSync::wanted([self::origin()])), [0, 1]));
        self::assertSame(['insert' => [], 'update' => [], 'skipped' => []], ModuleFieldSync::plan([self::origin()], $rows));
    }

    public function testUpdatesWhatTheModuleChanged(): void {
        $rows = [self::stored(7, ['entity_kind' => 'bill', 'field_key' => 'origin', 'owner_app' => 'librefinance_example',
            'field_type' => 'contact', 'label' => 'Old', 'help_text' => 'Who asked for it.', 'section_label' => 'Example',
            'default_from' => '{"entity":"contact","key":"default_origin"}', 'module_id' => 'librefinance_example'])];
        $plan = ModuleFieldSync::plan([self::origin('New', ['bill'])], $rows);
        self::assertSame([], $plan['insert']);
        self::assertSame([['id' => 7, 'values' => ['label' => 'New']]], $plan['update']);
    }

    public function testStoresTheModuleThatHandlesTheValues(): void {
        $field = new ModuleFieldDescriptor('librefinance_example_provider', 'origin', ['bill'], 'text', 'Origin',
            sectionLabel: 'Example', moduleId: 'librefinance_example');
        self::assertSame('librefinance_example', ModuleFieldSync::wanted([$field])['bill:origin']['module_id']);
        self::assertSame('librefinance_example_provider', ModuleFieldSync::wanted([$field])['bill:origin']['owner_app']);
        // A row stored before module_id existed takes it on the next sync.
        $row = ['id' => 4, 'module_id' => null] + ModuleFieldSync::wanted([$field])['bill:origin'];
        self::assertSame([['id' => 4, 'values' => ['module_id' => 'librefinance_example']]],
            ModuleFieldSync::plan([$field], [$row])['update']);
    }

    public function testNeverChangesTheTypeNorAnotherOwnersField(): void {
        $rows = [
            self::stored(3, ['entity_kind' => 'bill', 'field_key' => 'origin', 'owner_app' => 'librefinance_example',
                'field_type' => 'text']),
            self::stored(4, ['entity_kind' => 'journal', 'field_key' => 'origin']),
        ];
        $plan = ModuleFieldSync::plan([self::origin()], $rows);
        self::assertSame([[], []], [$plan['insert'], $plan['update']]);
        // Both are skipped with a reason, for the warning.
        self::assertSame([['bill', 'type_changed'], ['journal', 'key_taken']],
            array_map(static fn(array $s): array => [$s['kind'], $s['reason']], $plan['skipped']));
        self::assertSame('librefinance_example', $plan['skipped'][1]['app']);
    }

    public function testDeactivatesAFieldTheAppNoLongerRegisters(): void {
        $rows = [
            self::stored(5, ['entity_kind' => 'contact', 'field_key' => 'gone', 'owner_app' => 'librefinance_example']),
            self::stored(6, ['entity_kind' => 'contact', 'field_key' => 'other', 'owner_app' => 'librefinance_disabled']),
        ];
        $plan = ModuleFieldSync::plan([self::origin('Origin', ['bill'])], $rows);
        self::assertCount(1, $plan['insert']);
        self::assertSame([['id' => 5, 'values' => ['active' => false]]], $plan['update']);
    }

    public function testAPartialRegistrationDeactivatesNothing(): void {
        $rows = [self::stored(5, ['entity_kind' => 'contact', 'field_key' => 'gone', 'owner_app' => 'librefinance_example'])];
        // A listener threw: the registered set may be partial.
        self::assertSame([], ModuleFieldSync::plan([self::origin('Origin', ['bill'])], $rows, false)['update']);
        // The app had refused descriptors: its other fields stay as they are.
        self::assertSame([], ModuleFieldSync::plan([self::origin('Origin', ['bill'])], $rows, true,
            ['librefinance_example'])['update']);
        self::assertCount(1, ModuleFieldSync::plan([self::origin('Origin', ['bill'])], $rows, true,
            ['librefinance_other'])['update']);
    }

    public function testTwoAppsWithOneKeyOnAKind(): void {
        $other = new ModuleFieldDescriptor('librefinance_zeta', 'origin', ['bill'], 'text', 'Origin', sectionLabel: 'Zeta');
        $plan = ModuleFieldSync::plan([self::origin('Origin', ['bill']), $other], []);
        self::assertSame(['librefinance_example'], array_column($plan['insert'], 'owner_app'));
        self::assertSame([['kind' => 'bill', 'key' => 'origin', 'app' => 'librefinance_zeta', 'reason' => 'key_taken']],
            $plan['skipped']);
    }

    public function testReactivatesAFieldRegisteredAgain(): void {
        $row = ModuleFieldSync::wanted([self::origin('Origin', ['bill'])])['bill:origin'];
        $plan = ModuleFieldSync::plan([self::origin('Origin', ['bill'])], [['id' => 9] + ['active' => 0] + $row]);
        self::assertSame([['id' => 9, 'values' => ['active' => true]]], $plan['update']);
    }

    public function testRespectsTheLimitPerKind(): void {
        $rows = [];
        for ($i = 1; $i <= ModuleFieldSync::MAX_PER_KIND; $i++) {
            $rows[] = self::stored($i, ['entity_kind' => 'bill', 'field_key' => 'f' . $i]);
        }
        $plan = ModuleFieldSync::plan([self::origin()], $rows);
        self::assertSame(['journal'], array_column($plan['insert'], 'entity_kind'));
        self::assertSame([['bill', 'kind_limit']],
            array_map(static fn(array $s): array => [$s['kind'], $s['reason']], $plan['skipped']));
    }
}
