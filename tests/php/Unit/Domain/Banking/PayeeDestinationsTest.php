<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\PayeeDestinations;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PayeeDestinationsTest extends TestCase {
    private const EVP = '123e4567-e89b-42d3-a456-426614174000';

    /** @return array<string,mixed> */
    private static function account(array $overrides = []): array {
        return array_merge([
            'method' => 'pix_account', 'ispb' => '02038232', 'bankCode' => '756', 'branch' => '0001',
            'account' => '12345678', 'accountDigit' => '9', 'accountType' => 'checking',
            'holderName' => 'Ana Souza', 'holderTaxId' => '52998224725',
        ], $overrides);
    }

    /** @return array<string,mixed> a stored row for $destination */
    private static function row(PaymentDestination $destination, array $overrides = []): array {
        return array_merge(PayeeDestinations::columns($destination), [
            'id' => '7', 'contact_id' => '3', 'is_preferred' => '1', 'verified_at' => null,
            'verified_holder_name' => null, 'verified_by_provider' => null, 'verified_tax_id_match' => null,
            'source' => 'manual', 'created_by' => 'manager', 'created_at' => '1766100000',
            'updated_at' => '1766100000', 'archived_at' => null,
        ], $overrides);
    }

    public static function typedKeyProvider(): array {
        return [
            'cpf with punctuation' => ['cpf', ' 529.982.247-25 ', '52998224725'],
            'cnpj with punctuation' => ['cnpj', '11.222.333/0001-81', '11222333000181'],
            'alphanumeric cnpj in lowercase' => ['cnpj', '12.abc.345/01de-35', '12ABC34501DE35'],
            'email in uppercase' => ['email', 'Financeiro@Example.org', 'financeiro@example.org'],
            'phone without country code' => ['phone', '(11) 98765-4321', '+5511987654321'],
            'phone with country code' => ['phone', '+55 11 98765-4321', '+5511987654321'],
            'evp in uppercase' => ['evp', strtoupper(self::EVP), self::EVP],
        ];
    }

    #[DataProvider('typedKeyProvider')]
    public function testPixKeyAsPeopleTypeIt(string $type, string $typed, string $stored): void {
        $destination = PayeeDestinations::fromInput(['method' => 'pix_key', 'keyType' => $type, 'pixKey' => $typed,
            // Account fields sent along with a Pix key are ignored, not stored.
            'branch' => '0001', 'holderName' => 'Ana']);
        $this->assertEquals(PaymentDestination::pixKey($type, $stored), $destination);
    }

    public function testBankAccountAsPeopleTypeIt(): void {
        $destination = PayeeDestinations::fromInput(self::account([
            'branch' => ' 0001 ', 'account' => '1.234.567-8', 'holderName' => " Ana \t Souza ",
            'holderTaxId' => '529.982.247-25', 'keyType' => 'cpf', 'pixKey' => '52998224725',
        ]));
        $this->assertSame(['method' => 'pix_account', 'keyType' => null, 'key' => null, 'ispb' => '02038232',
            'bankCode' => '756', 'branch' => '0001', 'account' => '12345678', 'accountDigit' => '9',
            'accountType' => 'checking', 'holderName' => 'Ana Souza', 'holderTaxId' => '52998224725'],
            $destination->toArray());
    }

    public static function invalidInputProvider(): array {
        return [
            'unknown method' => [['method' => 'boleto'], 'invalid_payment_destination'],
            'no method' => [[], 'invalid_payment_destination'],
            'pix key without type' => [['method' => 'pix_key', 'pixKey' => '52998224725'], 'invalid_pix_key'],
            'pix key without key' => [['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '  '], 'invalid_pix_key'],
            'cpf key with wrong check digit' => [['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '529.982.247-24'], 'invalid_pix_key'],
            'phone key of another country' => [['method' => 'pix_key', 'keyType' => 'phone', 'pixKey' => '+351912345678'], 'invalid_pix_key'],
            'ted without bank code' => [self::account(['method' => 'ted', 'bankCode' => null]), 'invalid_payment_destination'],
            'account holder with wrong tax id' => [self::account(['holderTaxId' => '52998224724']), 'invalid_payment_destination'],
            'account without holder' => [self::account(['holderName' => ' ']), 'invalid_payment_destination'],
            'branch with letters' => [self::account(['branch' => '00A1']), 'invalid_payment_destination'],
            'unknown account type' => [self::account(['accountType' => 'investment']), 'invalid_payment_destination'],
            'not a string' => [self::account(['account' => 12345678]), 'invalid_payment_destination'],
        ];
    }

    #[DataProvider('invalidInputProvider')]
    public function testInvalidInputIsRejected(array $input, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        PayeeDestinations::fromInput($input);
    }

    public function testStoredRowRoundTrip(): void {
        $destination = PayeeDestinations::fromInput(self::account(['method' => 'ted']));
        $this->assertEquals($destination, PayeeDestinations::fromRow(self::row($destination)));
        $this->assertSame(PayeeDestinations::COLUMNS, array_keys(PayeeDestinations::columns($destination)));
    }

    public function testFullPresentationShowsEverything(): void {
        $destination = PayeeDestinations::fromInput(self::account());
        $shown = PayeeDestinations::present(self::row($destination), true);
        $this->assertSame('12345678', $shown['account']);
        $this->assertSame('9', $shown['accountDigit']);
        $this->assertSame('52998224725', $shown['holderTaxId']);
        $this->assertSame('***.982.247-**', $shown['holderTaxIdMasked']);
        $this->assertSame('756 ag 0001 cc ****5678-9', $shown['masked']);
        $this->assertSame(7, $shown['id']);
        $this->assertSame(3, $shown['contactId']);
        $this->assertTrue($shown['preferred']);
        $this->assertNull($shown['verification']);
        $this->assertNull($shown['archivedAt']);
    }

    public function testMaskedPresentationHidesPersonalData(): void {
        $account = PayeeDestinations::present(self::row(PayeeDestinations::fromInput(self::account())), false);
        $this->assertNull($account['account']);
        $this->assertNull($account['accountDigit']);
        $this->assertNull($account['holderTaxId']);
        $this->assertSame('***.982.247-**', $account['holderTaxIdMasked']);
        $this->assertSame('756 ag 0001 cc ****5678-9', $account['masked']);
        $key = PayeeDestinations::present(self::row(PaymentDestination::pixKey('cpf', '52998224725')), false);
        $this->assertNull($key['pixKey']);
        $this->assertSame('***.982.247-**', $key['masked']);
        $this->assertSame('cpf', $key['keyType']);
        // No full value of the destination is anywhere in the masked form.
        $this->assertStringNotContainsString('52998224725', json_encode($key, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('12345678', json_encode($account, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('52998224725', json_encode($account, JSON_THROW_ON_ERROR));
    }

    public function testVerificationPresentation(): void {
        $shown = PayeeDestinations::present(self::row(PaymentDestination::pixKey('evp', self::EVP), [
            'verified_at' => '1766100100', 'verified_holder_name' => 'Ana Souza',
            'verified_by_provider' => 'sicoob', 'verified_tax_id_match' => '0',
        ]), false);
        $this->assertSame(['verifiedAt' => 1766100100, 'holderName' => 'Ana Souza', 'provider' => 'sicoob',
            'taxIdMatch' => false], $shown['verification']);
    }

    public static function verificationProvider(): array {
        return [
            'same cpf' => ['529.982.247-25', true],
            'other cpf' => ['11144477735', false],
            'contact without tax id' => [null, null],
            'contact tax id that is not a cpf or cnpj' => ['ABC', null],
        ];
    }

    #[DataProvider('verificationProvider')]
    public function testVerificationComparesTheContactTaxId(?string $contactTaxId, ?bool $match): void {
        $destination = PaymentDestination::pixKey('evp', self::EVP);
        $owner = new PixKeyOwner('evp', self::EVP, 'Ana Souza', '***.982.247-**', '02038232');
        $this->assertSame(['holderName' => 'Ana Souza', 'taxIdMatch' => $match],
            PayeeDestinations::verification($destination, $owner, $contactTaxId));
    }

    public function testAnswerAboutAnotherKeyIsNotAVerification(): void {
        $destination = PaymentDestination::pixKey('cpf', '52998224725');
        $owner = new PixKeyOwner('evp', self::EVP, 'Ana Souza', '***.982.247-**', '02038232');
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('payment_provider_unavailable');
        PayeeDestinations::verification($destination, $owner, '52998224725');
    }

    public function testMaskTaxId(): void {
        $this->assertSame('**.222.333/0001-**', PayeeDestinations::maskTaxId('11222333000181'));
        $this->assertNull(PayeeDestinations::maskTaxId('123'));
        $this->assertNull(PayeeDestinations::maskTaxId(null));
    }
    public function testOnlyAPortalDestinationNeedsConfirmation(): void {
        $key = PaymentDestination::pixKey('cpf', '52998224725');
        $this->assertSame('confirmed', PayeeDestinations::status(self::row($key)));
        $this->assertSame('confirmed', PayeeDestinations::status(self::row($key, ['source' => 'history'])));
        $this->assertSame('pending', PayeeDestinations::status(self::row($key, ['source' => 'portal'])));
        $this->assertSame('confirmed', PayeeDestinations::status(self::row($key, ['source' => 'portal',
            'confirmed_at' => '1766200000', 'confirmed_by' => 'finance'])));
        $this->assertSame('rejected', PayeeDestinations::status(self::row($key, ['source' => 'portal',
            'archived_at' => '1766200000', 'rejected_by' => 'finance', 'rejection_reason' => 'Conta de terceiro'])));
        $this->assertNotContains(PayeeDestinations::SOURCE_PORTAL, PayeeDestinations::SOURCES,
            'the finance team never creates a portal destination directly');
    }

    public function testOnlyAnActiveConfirmedDestinationPays(): void {
        $key = PaymentDestination::pixKey('cpf', '52998224725');
        $this->assertTrue(PayeeDestinations::isUsable(self::row($key)));
        $this->assertFalse(PayeeDestinations::isUsable(self::row($key, ['archived_at' => '1766200000'])));
        $this->assertFalse(PayeeDestinations::isUsable(self::row($key, ['source' => 'portal'])));
        $this->assertTrue(PayeeDestinations::isUsable(self::row($key, ['source' => 'portal', 'confirmed_at' => '1766200000'])));
        $this->assertFalse(PayeeDestinations::isUsable(self::row($key, ['source' => 'portal', 'confirmed_at' => '1766200000',
            'archived_at' => '1766300000'])));
    }

    public static function belongingProvider(): array {
        $other = '11144477735';
        return [
            'account of the contact' => [self::account(), '529.982.247-25', true],
            'account of someone else' => [self::account(['holderTaxId' => $other]), '52998224725', false],
            'account of a contact without tax id' => [self::account(), null, false],
            'account of a contact with an invalid tax id' => [self::account(['holderTaxId' => '52998224725']), '52998224724', false],
            'cpf key of the contact' => [['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '52998224725'], '529.982.247-25', true],
            'cpf key of someone else' => [['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => $other], '52998224725', false],
            'cnpj key of a person' => [['method' => 'pix_key', 'keyType' => 'cnpj', 'pixKey' => '11222333000181'], '52998224725', false],
            'cpf key of a contact without tax id' => [['method' => 'pix_key', 'keyType' => 'cpf', 'pixKey' => '52998224725'], null, false],
            'e-mail key names no tax id' => [['method' => 'pix_key', 'keyType' => 'email', 'pixKey' => 'ana@example.org'], '52998224725', true],
            'random key of a contact without tax id' => [['method' => 'pix_key', 'keyType' => 'evp', 'pixKey' => self::EVP], null, true],
        ];
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('belongingProvider')]
    public function testAMemberSendsOnlyTheirOwnDestination(array $input, ?string $contactTaxId, bool $belongs): void {
        $this->assertSame($belongs, PayeeDestinations::belongsTo(PayeeDestinations::fromInput($input), $contactTaxId));
    }

    public function testThePortalSeesMaskedValuesOnly(): void {
        $account = PayeeDestinations::fromInput(self::account());
        $view = PayeeDestinations::presentForPortal(self::row($account, ['source' => 'portal', 'is_preferred' => '0',
            'preference_requested_at' => '1766200000']));
        $this->assertSame('pending', $view['status']);
        $this->assertTrue($view['sentByMember']);
        $this->assertTrue($view['preferenceRequested']);
        $this->assertFalse($view['preferred']);
        $this->assertSame('756 ag 0001 cc ****5678-9', $view['masked']);
        $this->assertSame('***.982.247-**', $view['holderTaxIdMasked']);
        $this->assertArrayNotHasKey('account', $view);
        $this->assertArrayNotHasKey('pixKey', $view);
        $this->assertArrayNotHasKey('holderTaxId', $view);
        $this->assertArrayNotHasKey('rejectionReason', $view);
        $this->assertArrayNotHasKey('createdBy', $view);
        $json = json_encode($view);
        $this->assertStringNotContainsString('12345678', (string)$json);
        $this->assertStringNotContainsString('52998224725', (string)$json);

        $key = PaymentDestination::pixKey('email', 'ana.souza@example.org');
        $view = PayeeDestinations::presentForPortal(self::row($key));
        $this->assertSame('confirmed', $view['status']);
        $this->assertFalse($view['sentByMember']);
        $this->assertStringNotContainsString('ana.souza@', (string)json_encode($view));
    }

    public function testTheFinanceViewCarriesTheConfirmation(): void {
        $key = PaymentDestination::pixKey('cpf', '52998224725');
        $view = PayeeDestinations::present(self::row($key, ['source' => 'portal', 'confirmed_at' => '1766200000',
            'confirmed_by' => 'finance', 'preference_requested_at' => null]), true);
        $this->assertSame(['confirmed', 1766200000, 'finance', null, null, false], [$view['status'], $view['confirmedAt'],
            $view['confirmedBy'], $view['rejectedBy'], $view['rejectionReason'], $view['preferenceRequested']]);
        $view = PayeeDestinations::present(self::row($key, ['source' => 'portal', 'archived_at' => '1766200000',
            'rejected_by' => 'finance', 'rejection_reason' => 'Conta de terceiro']), false);
        $this->assertSame(['rejected', 'finance', 'Conta de terceiro'], [$view['status'], $view['rejectedBy'], $view['rejectionReason']]);
    }
}
