<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

use InvalidArgumentException;

/**
 * Who owns a Pix key, as the DICT lookup returns it. The tax id comes masked
 * (e.g. "***.982.247-**" for a CPF), so it can only be cross-checked against a
 * known tax id with matchesTaxId(), never recovered.
 */
final readonly class PixKeyOwner {
    public function __construct(
        public string $keyType,
        public string $key,
        public string $holderName,
        public string $holderTaxIdMasked,
        public string $ispb,
        public ?string $branch = null,
        public ?string $accountType = null,
    ) {
        $mask = self::maskCharacters($holderTaxIdMasked);
        if (!PaymentDestination::isValidPixKey($keyType, $key)
            || !PaymentDestination::isValidName($holderName)
            || !preg_match('/^[0-9A-Z*.\/-]{11,18}$/D', $holderTaxIdMasked)
            || !in_array(strlen($mask), [11, 14], true)
            || !preg_match(PaymentDestination::ISPB_PATTERN, $ispb)
            || ($branch !== null && !preg_match('/^[0-9]{1,4}$/D', $branch))
            || ($accountType !== null && !in_array($accountType, PaymentDestination::ACCOUNT_TYPES, true))) {
            throw new InvalidArgumentException('invalid_pix_key_owner');
        }
    }

    /**
     * True when $taxId (CPF or CNPJ, no punctuation) has the same length as the
     * masked id and agrees with every visible character. A fully masked id
     * proves nothing and never matches.
     */
    public function matchesTaxId(string $taxId): bool {
        $mask = self::maskCharacters($this->holderTaxIdMasked);
        if (!BrazilianTaxId::isValid($taxId) || strlen($taxId) !== strlen($mask)) {
            return false;
        }
        $visible = 0;
        for ($i = 0, $n = strlen($mask); $i < $n; $i++) {
            if ($mask[$i] === '*') {
                continue;
            }
            if ($mask[$i] !== $taxId[$i]) {
                return false;
            }
            $visible++;
        }
        return $visible > 0;
    }

    private static function maskCharacters(string $masked): string {
        return (string)preg_replace('/[^0-9A-Z*]/', '', $masked);
    }
}
