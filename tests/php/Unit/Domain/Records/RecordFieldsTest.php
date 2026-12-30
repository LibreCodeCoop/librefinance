<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Records;

use DomainException;
use OCA\LibreFinance\Domain\Records\CellReader;
use OCA\LibreFinance\Domain\Records\RecordFields;
use PHPUnit\Framework\TestCase;

final class RecordFieldsTest extends TestCase {
    private const CUSTOM = [
        ['id' => 4, 'key' => 'segment', 'label' => 'Segmento', 'type' => 'select', 'options' => ['Varejo', 'Indústria']],
        ['id' => 5, 'key' => 'other_city', 'label' => 'Cidade', 'type' => 'text', 'options' => []],
        ['id' => 6, 'key' => 'owner', 'label' => 'Owner', 'type' => 'contact', 'options' => []],
    ];

    private static function fields(string $kind = 'contacts'): RecordFields {
        return new RecordFields($kind, self::CUSTOM, static fn(string $text): string => ['Name' => 'Nome', 'Yes' => 'Sim'][$text] ?? $text);
    }

    public function testRecognizesHeadingsInBothLanguages(): void {
        self::assertSame(['name' => 0, 'taxId' => 1, 'billing.city' => 3, 'custom_4' => 4, 'custom_5' => 5],
            self::fields()->match(['NOME', 'CPF/CNPJ', 'whatever', 'Cidade', 'segmento', 'Cidade (other_city)']));
        self::assertSame(['sku' => 1, 'name' => 0, 'unitPrice' => 2], self::fields('items')->match(['Produto', 'Código', 'Preço']));
    }

    public function testEveryExportedHeadingIsRecognized(): void {
        foreach (['contacts', 'items'] as $kind) {
            $labels = self::fields($kind)->labels();
            self::assertSame(array_flip(array_keys($labels)), self::fields($kind)->match(array_values($labels)));
            self::assertArrayNotHasKey('custom_6', $labels, 'a reference to another contact is not a sheet column');
        }
    }

    public function testMappingIsChecked(): void {
        self::assertSame(['name' => 1], self::fields()->mapping(['name' => 1], 2));
        foreach ([['name' => 2], ['unknown' => 0], ['name' => '1'], ['name' => 0, 'email' => 0]] as $bad) {
            try {
                self::fields()->mapping($bad, 2);
                self::fail(json_encode($bad));
            } catch (DomainException $e) {
                self::assertSame('invalid_sheet_mapping', $e->getMessage());
            }
        }
    }

    public function testCells(): void {
        $reader = new CellReader(',', 'dmy');
        $read = static fn(string $field, string $cell, string $kind = 'contacts') => self::fields($kind)->value($field, $cell, $reader, 'BRL', 2);
        self::assertSame('00123456000109', $read('taxId', '00123456000109'));
        self::assertSame('vendor', $read('kind', 'Fornecedor'));
        self::assertSame('BR', $read('billing.country', 'Brasil'));
        self::assertSame('Indústria', $read('custom_4', 'industria'));
        self::assertSame(1050, $read('unitPrice', '10,50', 'items'));
        self::assertNull($read('email', ''));
        foreach ([['taxId', '1,23457E+13', 'number_lost_digits'], ['kind', 'friend', 'invalid_contact_kind'],
            ['custom_4', 'x', 'invalid_custom_field_value'], ['active', 'x', 'invalid_active']] as [$field, $cell, $code]) {
            try {
                $read($field, $cell);
                self::fail($field);
            } catch (DomainException $e) {
                self::assertSame($code, $e->getMessage());
            }
        }
    }

    public function testStoredValuesReadBack(): void {
        $reader = new CellReader(',', 'dmy');
        $translate = static fn(string $text): string => $text;
        foreach ([['contacts', 'kind', 'both'], ['contacts', 'active', false], ['items', 'salePrice', 0], ['items', 'unitPrice', 123456]] as [$kind, $field, $value]) {
            $text = self::fields($kind)->text($field, $value, $reader, 2, $translate);
            self::assertSame($value, self::fields($kind)->value($field, $text, $reader, 'BRL', 2));
        }
        self::assertSame('', self::fields()->text('email', null, $reader, 2, $translate));
    }

    public function testUnknownKind(): void {
        $this->expectExceptionMessage('invalid_record_kind');
        self::fields('invoices');
    }
}
