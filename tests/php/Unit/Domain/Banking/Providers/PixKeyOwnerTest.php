<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers;

use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PixKeyOwnerTest extends TestCase {
    public function testValidOwner(): void {
        $owner = new PixKeyOwner('email', 'ana@example.org', 'Ana Souza', '***.982.247-**', '02038232', '1', 'checking');
        $this->assertSame('Ana Souza', $owner->holderName);
        $this->assertSame('02038232', $owner->ispb);
        $minimal = new PixKeyOwner('cpf', '52998224725', 'Ana', '***.982.247-**', '02038232');
        $this->assertNull($minimal->branch);
        $this->assertNull($minimal->accountType);
    }

    public static function matchProvider(): array {
        return [
            'cpf matches visible digits' => ['***.982.247-**', '52998224725', true],
            'cpf mask without punctuation' => ['***982247**', '52998224725', true],
            'cpf with other middle digits' => ['***.982.247-**', '11144477735', false],
            'cnpj against cpf mask' => ['***.982.247-**', '11222333000181', false],
            'cnpj matches' => ['**.222.333/0001-**', '11222333000181', true],
            'cnpj unmasked' => ['11.222.333/0001-81', '11222333000181', true],
            'cnpj unmasked other' => ['11.222.333/0001-81', '12ABC34501DE35', false],
            'alphanumeric cnpj matches' => ['**.ABC.345/01DE-**', '12ABC34501DE35', true],
            'fully masked never matches' => ['***.***.***-**', '52998224725', false],
            'invalid tax id never matches' => ['***.982.247-**', '52998224724', false],
            'tax id with punctuation never matches' => ['***.982.247-**', '529.982.247-25', false],
        ];
    }

    #[DataProvider('matchProvider')]
    public function testMatchesTaxId(string $mask, string $taxId, bool $expected): void {
        $owner = new PixKeyOwner('evp', '123e4567-e89b-42d3-a456-426614174000', 'Ana', $mask, '02038232');
        $this->assertSame($expected, $owner->matchesTaxId($taxId));
    }

    public static function invalidProvider(): array {
        $valid = ['cpf', '52998224725', 'Ana', '***.982.247-**', '02038232', null, null];
        $with = static function (int $index, ?string $value) use ($valid): array {
            $valid[$index] = $value;
            return [$valid];
        };
        return [
            'invalid key' => $with(1, '52998224724'),
            'unknown key type' => $with(0, 'iban'),
            'empty name' => $with(2, ''),
            'name with newline' => $with(2, "Ana\n"),
            'mask too short' => $with(3, '***.982.247'),
            'mask with 12 characters' => $with(3, '***9822470**'),
            'mask with letters lowercase' => $with(3, '***.abc.247-**'),
            'mask with spaces' => $with(3, '*** 982 247 **'),
            'ispb with 7 digits' => $with(4, '0203823'),
            'branch too long' => $with(5, '00001'),
            'unknown account type' => $with(6, 'investment'),
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testInvalid(array $args): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_pix_key_owner');
        new PixKeyOwner(...$args);
    }
}
