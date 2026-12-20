<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers;

use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentDestinationTest extends TestCase {
    private const EVP = '123e4567-e89b-42d3-a456-426614174000';

    /** @return array<string, mixed> */
    private static function account(array $overrides = []): array {
        return array_merge([
            'method' => 'pix_account', 'ispb' => '02038232', 'bankCode' => '756', 'branch' => '0001',
            'account' => '12345678', 'accountDigit' => '9', 'accountType' => 'checking',
            'holderName' => 'Cooperativa Exemplo', 'holderTaxId' => '11222333000181',
        ], $overrides);
    }

    public static function validKeyProvider(): array {
        return [
            'cpf' => ['cpf', '52998224725', '***.982.247-**'],
            'cnpj' => ['cnpj', '11222333000181', '**.222.333/0001-**'],
            'alphanumeric cnpj' => ['cnpj', '12ABC34501DE35', '**.ABC.345/01DE-**'],
            'email' => ['email', 'financeiro@example.org', 'f***@example.org'],
            'mobile phone' => ['phone', '+5511987654321', '+55*******4321'],
            'landline phone' => ['phone', '+551132654321', '+55******4321'],
            'evp' => ['evp', self::EVP, '123e****4000'],
        ];
    }

    #[DataProvider('validKeyProvider')]
    public function testValidPixKey(string $type, string $key, string $masked): void {
        $destination = PaymentDestination::pixKey($type, $key);
        $this->assertSame('pix_key', $destination->method);
        $this->assertTrue($destination->isPix());
        $this->assertSame($masked, $destination->masked());
        $this->assertSame(['method' => 'pix_key', 'keyType' => $type, 'key' => $key, 'ispb' => null,
            'bankCode' => null, 'branch' => null, 'account' => null, 'accountDigit' => null,
            'accountType' => null, 'holderName' => null, 'holderTaxId' => null], $destination->toArray());
    }

    public static function invalidKeyProvider(): array {
        return [
            'unknown type' => ['iban', 'X'],
            'cpf wrong check digit' => ['cpf', '52998224724'],
            'cpf with punctuation' => ['cpf', '529.982.247-25'],
            'cpf used as cnpj' => ['cnpj', '52998224725'],
            'cnpj wrong check digit' => ['cnpj', '11222333000182'],
            'email without domain' => ['email', 'financeiro@'],
            'email uppercase' => ['email', 'Financeiro@example.org'],
            'email too long' => ['email', str_repeat('a', 66) . '@example.org'],
            'phone without country' => ['phone', '11987654321'],
            'phone foreign country' => ['phone', '+351912345678'],
            'phone ddd with zero' => ['phone', '+5501987654321'],
            'phone too long' => ['phone', '+55119876543210'],
            'evp uppercase' => ['evp', strtoupper(self::EVP)],
            'evp without dashes' => ['evp', str_replace('-', '', self::EVP)],
            'evp with newline' => ['evp', self::EVP . "\n"],
            'empty key' => ['email', ''],
        ];
    }

    #[DataProvider('invalidKeyProvider')]
    public function testInvalidPixKey(string $type, string $key): void {
        $this->assertFalse(PaymentDestination::isValidPixKey($type, $key));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_pix_key');
        PaymentDestination::pixKey($type, $key);
    }

    public function testPixKeyRefusesAccountFields(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_payment_destination');
        new PaymentDestination('pix_key', 'cpf', '52998224725', branch: '1');
    }

    public static function validAccountProvider(): array {
        return [
            'pix by account with bank code' => [[], '756 ag 0001 cc ****5678-9'],
            'pix by account without bank code' => [['bankCode' => null, 'accountDigit' => null], 'ISPB 02038232 ag 0001 cc ****5678'],
            'ted savings' => [['method' => 'ted', 'accountType' => 'savings', 'holderTaxId' => '52998224725'], '756 ag 0001 cc ****5678-9'],
            'internal without bank ids' => [['method' => 'internal', 'ispb' => null, 'bankCode' => null], 'ag 0001 cc ****5678-9'],
            'short account shows one digit' => [['account' => '12', 'accountDigit' => 'X', 'branch' => '1'], '756 ag 1 cc ****2-X'],
            'payment account' => [['accountType' => 'payment'], '756 ag 0001 cc ****5678-9'],
            'salary account' => [['accountType' => 'salary', 'account' => str_repeat('9', 20)], '756 ag 0001 cc ****9999-9'],
            'name with accents' => [['holderName' => 'João da Conceição Ltda.'], '756 ag 0001 cc ****5678-9'],
        ];
    }

    #[DataProvider('validAccountProvider')]
    public function testValidAccount(array $overrides, string $masked): void {
        $fields = self::account($overrides);
        $destination = new PaymentDestination(...$fields);
        $this->assertSame($masked, $destination->masked());
        $this->assertSame($fields['method'] === 'pix_account', $destination->isPix());
        $canonical = $destination->toArray();
        $this->assertSame(['method', 'keyType', 'key', 'ispb', 'bankCode', 'branch', 'account', 'accountDigit',
            'accountType', 'holderName', 'holderTaxId'], array_keys($canonical));
        $this->assertSame($canonical, (new PaymentDestination(...$canonical))->toArray());
    }

    public static function invalidAccountProvider(): array {
        return [
            'unknown method' => [['method' => 'boleto']],
            'pix account without ispb' => [['ispb' => null]],
            'ted without bank code' => [['method' => 'ted', 'bankCode' => null]],
            'ispb with 7 digits' => [['ispb' => '0203823']],
            'bank code with 4 digits' => [['bankCode' => '0756']],
            'branch missing' => [['branch' => null]],
            'branch with 5 digits' => [['branch' => '00001']],
            'branch with dash' => [['branch' => '0001-2']],
            'account missing' => [['account' => null]],
            'account with 21 digits' => [['account' => str_repeat('1', 21)]],
            'account with letters' => [['account' => '1234X']],
            'account digit too long' => [['accountDigit' => '123']],
            'account digit empty' => [['accountDigit' => '']],
            'unknown account type' => [['accountType' => 'investment']],
            'account type missing' => [['accountType' => null]],
            'holder name missing' => [['holderName' => null]],
            'holder name empty' => [['holderName' => '']],
            'holder name with spaces around' => [['holderName' => ' Ana ']],
            'holder name too long' => [['holderName' => str_repeat('a', 141)]],
            'holder name with newline' => [['holderName' => "Ana\nBeatriz"]],
            'holder tax id invalid' => [['holderTaxId' => '11222333000182']],
            'holder tax id missing' => [['holderTaxId' => null]],
            'account with a pix key' => [['keyType' => 'cpf', 'key' => '52998224725']],
        ];
    }

    #[DataProvider('invalidAccountProvider')]
    public function testInvalidAccount(array $overrides): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_payment_destination');
        new PaymentDestination(...self::account($overrides));
    }

    public function testHolderNameAtLimit(): void {
        $name = str_repeat('é', 140);
        $this->assertSame($name, (new PaymentDestination(...self::account(['holderName' => $name])))->holderName);
    }
}
