<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use InvalidArgumentException;

/**
 * One tax line of a fiscal document, as the authorized document states it
 * (fiscal document contract v1).
 *
 * - tax: upper-case code, for example CBS, IBS_UF, IBS_MUN, IS, ISS, PIS,
 *   COFINS, CSLL, IRRF, INSS.
 * - baseMinor / amountMinor: exact integers in minor units of the document
 *   currency; never floats.
 * - rate: decimal percent as a string (for example "0.9000"), or null.
 * - withheld: true when the taker withholds and pays the tax.
 * - situation / classification: the document's tax situation code (CST) and
 *   classification code (for example cClassTrib), or null.
 */
final class FiscalDocumentTax {
    private const TAX_PATTERN = '/^[A-Z][A-Z0-9_]{0,31}$/D';
    private const RATE_PATTERN = '/^\d{1,3}(\.\d{1,6})?$/D';
    private const CODE_PATTERN = '/^[A-Za-z0-9._-]{1,32}$/D';

    public function __construct(
        public readonly string $tax,
        public readonly int $baseMinor,
        public readonly int $amountMinor,
        public readonly ?string $rate = null,
        public readonly bool $withheld = false,
        public readonly ?string $situation = null,
        public readonly ?string $classification = null,
    ) {
        if (preg_match(self::TAX_PATTERN, $tax) !== 1) {
            throw new InvalidArgumentException('invalid_fiscal_tax');
        }
        if ($baseMinor < 0 || $amountMinor < 0) {
            throw new InvalidArgumentException('invalid_fiscal_tax_amount');
        }
        if ($rate !== null && preg_match(self::RATE_PATTERN, $rate) !== 1) {
            throw new InvalidArgumentException('invalid_fiscal_tax_rate');
        }
        foreach ([$situation, $classification] as $code) {
            if ($code !== null && preg_match(self::CODE_PATTERN, $code) !== 1) {
                throw new InvalidArgumentException('invalid_fiscal_tax_code');
            }
        }
    }

    /** @return array{tax:string,baseMinor:int,amountMinor:int,rate:?string,withheld:bool,situation:?string,classification:?string} */
    public function toArray(): array {
        return [
            'tax' => $this->tax,
            'baseMinor' => $this->baseMinor,
            'amountMinor' => $this->amountMinor,
            'rate' => $this->rate,
            'withheld' => $this->withheld,
            'situation' => $this->situation,
            'classification' => $this->classification,
        ];
    }
}
