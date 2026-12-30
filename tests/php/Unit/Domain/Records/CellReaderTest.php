<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Records;

use DomainException;
use OCA\LibreFinance\Domain\Records\CellReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CellReaderTest extends TestCase {
    #[DataProvider('money')]
    public function testMoneyIsExactOrAnError(string $decimal, string $cell, int $precision, ?int $minor): void {
        if ($minor === null) {
            $this->expectException(DomainException::class);
            $this->expectExceptionMessage('bad_price');
        }
        self::assertSame($minor, (new CellReader($decimal, 'dmy'))->money($cell, 'BRL', $precision, 'bad_price'));
    }

    public static function money(): array {
        return [
            [',', '1.234,56', 2, 123456], [',', 'R$ 1.234,5', 2, 123450], [',', '1.234', 2, 123400], [',', '0', 2, 0],
            [',', '10.50', 2, null], [',', '1234.5', 2, null], [',', '1,234', 2, null], [',', '1,230', 2, 123],
            ['.', '1,234.56', 2, 123456], ['.', '1.5', 2, 150], ['.', '1,5', 2, null], ['.', 'BRL 007', 2, 700],
            ['.', '1.234', 3, 1234], ['.', '1500', 0, 1500], ['.', '1.5', 0, null],
            ['.', '-5', 2, null], ['.', '1e3', 2, null], ['.', 'free', 2, null], ['.', '12,34,567', 2, null],
            ['.', '999999999999999', 2, null],
        ];
    }

    public function testAmountsReadBack(): void {
        $reader = new CellReader(',', 'dmy');
        self::assertSame(['0,05', '1234,56', '15'], [$reader->amount(5, 2), $reader->amount(123456, 2), $reader->amount(15, 0)]);
        self::assertSame('1.5', $reader->decimal($reader->number('1.5'), 'x'));
        self::assertSame('-0.25', $reader->decimal('-0,25', 'x'));
    }

    public function testDates(): void {
        $dmy = new CellReader(',', 'dmy');
        self::assertSame('2026-04-03', $dmy->date('03/04/2026', 'x'));
        self::assertSame('2026-04-03', $dmy->date('2026-04-03', 'x'));
        self::assertSame('2026-03-04', (new CellReader('.', 'mdy'))->date('3/4/2026', 'x'));
        foreach (['31/02/2026', '03/04/26', '2026/04/03', 'yesterday', '45000'] as $bad) {
            try {
                $dmy->date($bad, 'bad_date');
                self::fail($bad);
            } catch (DomainException $e) {
                self::assertSame('bad_date', $e->getMessage());
            }
        }
    }

    public function testYesAndNoInBothLanguages(): void {
        $reader = new CellReader(',', 'dmy');
        foreach (['Sim', 'yes', '1', 'ATIVO'] as $yes) {
            self::assertTrue($reader->boolean($yes, 'x'));
        }
        foreach (['Não', 'no', '0', 'Inativo'] as $no) {
            self::assertFalse($reader->boolean($no, 'x'));
        }
        $this->expectExceptionMessage('bad');
        $reader->boolean('maybe', 'bad');
    }

    public function testFoldAndOptions(): void {
        self::assertSame('sao joao ltda', CellReader::fold("  São  JOÃO\tLtda "));
        $this->expectExceptionMessage('invalid_sheet_options');
        new CellReader(';', 'dmy');
    }
}
