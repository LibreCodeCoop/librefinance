<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;
use InvalidArgumentException;
final readonly class BankStatementEntry {
    /** @param ?string $counterparty who paid or was paid, when the bank tells it; never part of the entry identity */
    public function __construct(public string $externalId,public string $date,
        public int $amountMinor,public string $description,public ?string $counterparty = null) {
        if(!preg_match('/^[A-Za-z0-9_.:-]{1,128}\z/',$externalId) ||
            !preg_match('/^\d{4}-\d{2}-\d{2}$/',$date) ||
            str_starts_with($date, '0000') ||
            ($checked=\DateTimeImmutable::createFromFormat('!Y-m-d',$date))===false ||
            $checked->format('Y-m-d')!==$date ||
            $amountMinor===0 || abs($amountMinor)>9000000000000 ||
            trim($description)==='' || mb_strlen($description)>255 ||
            ($counterparty!==null && (trim($counterparty)==='' || mb_strlen($counterparty)>160))) {
            throw new InvalidArgumentException('invalid_bank_statement_entry');
        }
    }
}
