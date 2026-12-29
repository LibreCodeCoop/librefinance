<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\PublicAPI;

use InvalidArgumentException;
use OCA\LibreFinance\PublicAPI\ModuleFieldDescriptor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModuleFieldDescriptorTest extends TestCase {
    public function testValidDescriptorIsNormalized(): void {
        $field = new ModuleFieldDescriptor('librefinance_example', 'origin', ['journal', 'bill', 'bill_line', 'bill'],
            'contact', 'Origin', 'Who asked for it.', 'Example module',
            appliesTo: ['journal' => 'outflow'], defaultFrom: ['entity' => 'contact', 'key' => 'default_origin']);

        self::assertSame(['bill', 'bill_line', 'journal'], $field->entityKinds);
        self::assertSame('outflow', $field->scopeFor('journal'));
        self::assertSame('any', $field->scopeFor('bill'));
        self::assertSame(['entity' => 'contact', 'key' => 'default_origin'], $field->defaultFor('bill'));
        self::assertNull($field->defaultFor('bill_line'));
        self::assertNull($field->defaultFor('journal'));
    }

    public function testModuleDefaultsToTheApp(): void {
        $own = new ModuleFieldDescriptor('librefinance_example', 'origin', ['bill'], 'text', 'Origin', sectionLabel: 'Example');
        self::assertSame('librefinance_example', $own->moduleId);
        $served = new ModuleFieldDescriptor('librefinance_example_provider', 'origin', ['bill'], 'text', 'Origin',
            sectionLabel: 'Example', moduleId: 'librefinance_example');
        self::assertSame(['librefinance_example_provider', 'librefinance_example'], [$served->appId, $served->moduleId]);
    }

    public function testSelectTakesItsOptions(): void {
        $field = new ModuleFieldDescriptor('librefinance_example', 'tier', ['contact'], 'select', 'Tier',
            sectionLabel: 'Example', options: ['Gold', 'Silver']);
        self::assertSame(['Gold', 'Silver'], $field->options);
    }

    /** @return array<string,array{callable():ModuleFieldDescriptor}> */
    public static function invalid(): array {
        $make = static fn(array $over): callable => static fn(): ModuleFieldDescriptor => new ModuleFieldDescriptor(
            $over['appId'] ?? 'librefinance_example', $over['key'] ?? 'origin', $over['kinds'] ?? ['bill'],
            $over['type'] ?? 'text', $over['label'] ?? 'Origin', $over['help'] ?? '',
            $over['section'] ?? 'Example', $over['options'] ?? [], $over['appliesTo'] ?? [],
            $over['defaultFrom'] ?? null, $over['sortOrder'] ?? 0, $over['moduleId'] ?? null);
        return [
            'core app' => [$make(['appId' => 'librefinance'])],
            'other app' => [$make(['appId' => 'files'])],
            'core module' => [$make(['moduleId' => 'librefinance'])],
            'other module' => [$make(['moduleId' => 'files'])],
            'key upper case' => [$make(['key' => 'Origin'])],
            'key too long' => [$make(['key' => 'a' . str_repeat('b', 40)])],
            'no kinds' => [$make(['kinds' => []])],
            'unknown kind' => [$make(['kinds' => ['bill', 'payment']])],
            'unknown type' => [$make(['type' => 'json'])],
            'empty label' => [$make(['label' => ' '])],
            'empty section' => [$make(['section' => ''])],
            'long help' => [$make(['help' => str_repeat('x', 256)])],
            'select without options' => [$make(['type' => 'select'])],
            'options on text' => [$make(['options' => ['a']])],
            'duplicated option' => [$make(['type' => 'select', 'options' => ['a', 'a']])],
            'scope on a kind without scopes' => [$make(['appliesTo' => ['bill' => 'outflow']])],
            'scope on a kind not carried' => [$make(['appliesTo' => ['journal' => 'outflow']])],
            'unknown scope' => [$make(['kinds' => ['journal'], 'appliesTo' => ['journal' => 'sideways']])],
            'default from an item' => [$make(['defaultFrom' => ['entity' => 'item', 'key' => 'x1']])],
            'default on a kind without contact' => [$make(['kinds' => ['journal'],
                'defaultFrom' => ['entity' => 'contact', 'key' => 'x1']])],
            'default with a bad key' => [$make(['defaultFrom' => ['entity' => 'contact', 'key' => 'X']])],
            'negative order' => [$make(['sortOrder' => -1])],
        ];
    }

    #[DataProvider('invalid')]
    public function testInvalidDescriptorIsRefused(callable $make): void {
        $this->expectException(InvalidArgumentException::class);
        $make();
    }
}
