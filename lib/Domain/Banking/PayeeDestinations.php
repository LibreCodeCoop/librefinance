<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\BrazilianTaxId;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentDestination;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner;

/**
 * Pure rules of a contact's payment destinations (lf_payee_destinations): user input to a validated
 * PaymentDestination, the stored columns, and the API presentation. Without the payees.read capability
 * the presentation carries only masked values: no full Pix key, account number or holder tax id.
 */
final class PayeeDestinations {
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_HISTORY = 'history';
    public const SOURCES = [self::SOURCE_MANUAL, self::SOURCE_HISTORY];

    /** Stored destination columns, in PaymentDestination::toArray() order. */
    public const COLUMNS = ['method', 'key_type', 'pix_key', 'ispb', 'bank_code', 'branch', 'account',
        'account_digit', 'account_type', 'holder_name', 'holder_tax_id'];

    private function __construct() {
    }

    /**
     * Validated destination from user input (API names: method, keyType, pixKey, ispb, bankCode, branch,
     * account, accountDigit, accountType, holderName, holderTaxId). Formatting people type is accepted and
     * removed: punctuation of a CPF/CNPJ, spaces, an e-mail or EVP key in uppercase, a Brazilian phone key
     * without +55. A Pix key destination ignores the account fields and vice versa.
     * Throws DomainException invalid_pix_key or invalid_payment_destination.
     *
     * @param array<string,mixed> $input
     */
    public static function fromInput(array $input): PaymentDestination {
        $text = static function (string $name) use ($input): ?string {
            $value = $input[$name] ?? null;
            if (!is_string($value)) {
                return null;
            }
            $value = trim($value);
            return $value === '' ? null : $value;
        };
        $method = $text('method') ?? '';
        try {
            if ($method === PaymentDestination::PIX_KEY) {
                $keyType = $text('keyType');
                $key = $text('pixKey');
                if ($keyType === null || $key === null) {
                    throw new InvalidArgumentException('invalid_pix_key');
                }
                return PaymentDestination::pixKey($keyType, self::normalizePixKey($keyType, $key));
            }
            $digits = static fn (?string $v): ?string => $v === null ? null : preg_replace('/[\s.-]/', '', $v);
            $holderName = $text('holderName');
            return new PaymentDestination(
                $method,
                ispb: $digits($text('ispb')),
                bankCode: $digits($text('bankCode')),
                branch: $digits($text('branch')),
                account: $digits($text('account')),
                accountDigit: $text('accountDigit'),
                accountType: $text('accountType'),
                holderName: $holderName === null ? null : (string)preg_replace('/\s+/u', ' ', $holderName),
                holderTaxId: self::normalizeTaxId($text('holderTaxId')),
            );
        } catch (InvalidArgumentException $e) {
            throw new DomainException($e->getMessage() === 'invalid_pix_key' ? 'invalid_pix_key' : 'invalid_payment_destination', 0, $e);
        }
    }

    public static function normalizePixKey(string $keyType, string $key): string {
        $key = trim($key);
        return match ($keyType) {
            'cpf', 'cnpj' => (string)self::normalizeTaxId($key),
            'email', 'evp' => strtolower($key),
            'phone' => self::normalizePhone($key),
            default => $key,
        };
    }

    /** A tax id as stored: letters and digits only, uppercase; null when nothing is left. */
    public static function normalizeTaxId(?string $taxId): ?string {
        if ($taxId === null) {
            return null;
        }
        $value = strtoupper((string)preg_replace('/[^0-9A-Za-z]/', '', $taxId));
        return $value === '' ? null : $value;
    }

    private static function normalizePhone(string $phone): string {
        $value = (string)preg_replace('/[\s().-]/', '', $phone);
        // A Brazilian number typed without the country code: area code + 8 or 9 digits.
        if (preg_match('/^[1-9]{2}[0-9]{8,9}$/D', $value)) {
            return '+55' . $value;
        }
        return $value;
    }

    /** @return array<string,?string> the stored destination columns */
    public static function columns(PaymentDestination $destination): array {
        return array_combine(self::COLUMNS, array_values($destination->toArray()));
    }

    /** @param array<string,mixed> $row a lf_payee_destinations row */
    public static function fromRow(array $row): PaymentDestination {
        $v = static fn (string $column): ?string => ($row[$column] ?? null) === null ? null : (string)$row[$column];
        return new PaymentDestination((string)$row['method'], $v('key_type'), $v('pix_key'), $v('ispb'),
            $v('bank_code'), $v('branch'), $v('account'), $v('account_digit'), $v('account_type'),
            $v('holder_name'), $v('holder_tax_id'));
    }

    /** Masked CPF or CNPJ, e.g. "***.982.247-**"; null for anything else. */
    public static function maskTaxId(?string $taxId): ?string {
        if ($taxId === null || !BrazilianTaxId::isValid($taxId)) {
            return null;
        }
        return PaymentDestination::maskPixKey(strlen($taxId) === 11 ? 'cpf' : 'cnpj', $taxId);
    }

    /**
     * API form of a stored row. $full (payees.read) shows the Pix key, the account number and digit and the
     * holder tax id; otherwise they are null and only the masked forms are given.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function present(array $row, bool $full): array {
        $destination = self::fromRow($row);
        $verifiedAt = ($row['verified_at'] ?? null) === null ? null : (int)$row['verified_at'];
        $taxIdMatch = $row['verified_tax_id_match'] ?? null;
        return [
            'id' => (int)$row['id'],
            'contactId' => (int)$row['contact_id'],
            'method' => $destination->method,
            'keyType' => $destination->keyType,
            'pixKey' => $full ? $destination->key : null,
            'ispb' => $destination->ispb,
            'bankCode' => $destination->bankCode,
            'branch' => $destination->branch,
            'account' => $full ? $destination->account : null,
            'accountDigit' => $full ? $destination->accountDigit : null,
            'accountType' => $destination->accountType,
            'holderName' => $destination->holderName,
            'holderTaxId' => $full ? $destination->holderTaxId : null,
            'holderTaxIdMasked' => self::maskTaxId($destination->holderTaxId),
            'masked' => $destination->masked(),
            'preferred' => (bool)($row['is_preferred'] ?? false),
            'verification' => $verifiedAt === null ? null : [
                'verifiedAt' => $verifiedAt,
                'holderName' => ($row['verified_holder_name'] ?? null) === null ? null : (string)$row['verified_holder_name'],
                'provider' => ($row['verified_by_provider'] ?? null) === null ? null : (string)$row['verified_by_provider'],
                'taxIdMatch' => $taxIdMatch === null ? null : (bool)$taxIdMatch,
            ],
            'source' => (string)$row['source'],
            'createdBy' => (string)$row['created_by'],
            'createdAt' => (int)$row['created_at'],
            'updatedAt' => (int)$row['updated_at'],
            'archivedAt' => ($row['archived_at'] ?? null) === null ? null : (int)$row['archived_at'],
        ];
    }

    /**
     * What a DICT answer proves about a Pix key destination: the holder name, and whether the holder's
     * masked tax id agrees with the contact's CPF/CNPJ (null when the contact has no valid one).
     * An answer for another key is not an answer: payment_provider_unavailable.
     *
     * @return array{holderName:string,taxIdMatch:?bool}
     */
    public static function verification(PaymentDestination $destination, PixKeyOwner $owner, ?string $contactTaxId): array {
        if ($destination->method !== PaymentDestination::PIX_KEY || $owner->keyType !== $destination->keyType
            || $owner->key !== $destination->key) {
            throw new DomainException('payment_provider_unavailable');
        }
        $taxId = self::normalizeTaxId($contactTaxId);
        return [
            'holderName' => $owner->holderName,
            'taxIdMatch' => $taxId !== null && BrazilianTaxId::isValid($taxId) ? $owner->matchesTaxId($taxId) : null,
        ];
    }
}
