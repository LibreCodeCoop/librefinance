<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\PublicAPI;

use OCA\LibreFinance\PublicAPI\ModuleFieldDescriptor;
use OCA\LibreFinance\PublicAPI\ModuleFieldDescriptors;
use PHPUnit\Framework\TestCase;

final class ModuleFieldDescriptorsTest extends TestCase {
    private static function field(string $app, string $key, string $label = 'Label'): ModuleFieldDescriptor {
        return new ModuleFieldDescriptor($app, $key, ['bill'], 'text', $label, sectionLabel: 'Section');
    }

    public function testOneFieldPerAppAndKeySorted(): void {
        $fields = new ModuleFieldDescriptors();
        $fields->add(self::field('librefinance_zeta', 'origin'));
        $fields->add(self::field('librefinance_alpha', 'origin', 'First'));
        $fields->add(self::field('librefinance_alpha', 'origin', 'Second'));

        $all = $fields->all();
        self::assertCount(2, $all);
        self::assertSame(['librefinance_alpha', 'librefinance_zeta'], array_map(static fn($f) => $f->appId, $all));
        self::assertSame('First', $all[0]->label);
    }

    public function testAtMostTheLimit(): void {
        $fields = new ModuleFieldDescriptors();
        for ($i = 0; $i < ModuleFieldDescriptors::MAX_FIELDS + 3; $i++) {
            $fields->add(self::field('librefinance_example', 'f' . $i));
        }
        self::assertCount(ModuleFieldDescriptors::MAX_FIELDS, $fields->all());
    }
}
