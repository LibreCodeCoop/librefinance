<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Providers;

use InvalidArgumentException;

/**
 * The payer of a charge, taken from the invoice's contact. $taxId is digits only
 * (11 = CPF, 14 = CNPJ) or null. Address fields are as stored on the contact; the
 * provider decides which ones its bank requires and fails with
 * charge_payer_invalid when one is missing.
 */
final readonly class ChargePayer {
    public function __construct(
        public string $name,
        public ?string $taxId,
        public ?string $email = null,
        public ?string $addressLine = null,
        public ?string $district = null,
        public ?string $city = null,
        public ?string $region = null,
        public ?string $postalCode = null,
    ) {
        if (trim($name) === '' || mb_strlen($name) > 200 || preg_match('/[\x00-\x1F\x7F]/u', $name)
            || ($taxId !== null && !preg_match('/^(?:[0-9]{11}|[0-9]{14})$/D', $taxId))) {
            throw new InvalidArgumentException('invalid_charge_payer');
        }
        foreach ([$email, $addressLine, $district, $city, $region, $postalCode] as $value) {
            if ($value !== null && (mb_strlen($value) > 255 || preg_match('/[\x00-\x1F\x7F]/u', $value))) {
                throw new InvalidArgumentException('invalid_charge_payer');
            }
        }
    }
}
