<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers;

use OCA\LibreFinance\Domain\Banking\Providers\BrazilianTaxId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BrazilianTaxIdTest extends TestCase {
    public static function taxIdProvider(): array {
        return [
            'valid cpf' => ['52998224725', true, false],
            'another valid cpf' => ['11144477735', true, false],
            'cpf wrong first digit' => ['52998224715', false, false],
            'cpf wrong second digit' => ['52998224724', false, false],
            'cpf repeated digits' => ['11111111111', false, false],
            'cpf with punctuation' => ['529.982.247-25', false, false],
            'cpf with newline' => ["52998224725\n", false, false],
            'valid cnpj' => ['11222333000181', false, true],
            'valid alphanumeric cnpj' => ['12ABC34501DE35', false, true],
            'alphanumeric cnpj wrong digit' => ['12ABC34501DE36', false, false],
            'alphanumeric cnpj lowercase' => ['12abc34501de35', false, false],
            'cnpj wrong digit' => ['11222333000182', false, false],
            'cnpj repeated digits' => ['00000000000000', false, false],
            'cnpj letters in check digits' => ['12ABC34501DE3A', false, false],
            'empty' => ['', false, false],
        ];
    }

    #[DataProvider('taxIdProvider')]
    public function testValidation(string $taxId, bool $cpf, bool $cnpj): void {
        $this->assertSame($cpf, BrazilianTaxId::isCpf($taxId));
        $this->assertSame($cnpj, BrazilianTaxId::isCnpj($taxId));
        $this->assertSame($cpf || $cnpj, BrazilianTaxId::isValid($taxId));
    }
}
