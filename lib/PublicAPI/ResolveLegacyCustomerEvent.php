<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use OCP\EventDispatcher\Event;

/**
 * Dispatched by core while it moves the legacy "customer tax id" and "sector" custom fields of a
 * document or movement to its native attributed customer (occ librefinance:attributed-customer:migrate-legacy).
 *
 * The legacy values named a customer by its tax id and, optionally, by one of its sectors. Core cannot
 * read a module's sectors: a module that keeps contacts for the sectors of a customer answers with the
 * contact of that sector through answer(). Without an answer the record stays unresolved
 * (sector_unresolved): core does not fall back to the tax id, which names the customer and not its
 * sector. Legacy values without a sector are matched by normalized tax id and dispatch nothing. An answer naming a contact outside the workspace is
 * ignored; answers naming different contacts leave the record unresolved. Listeners only read.
 */
final class ResolveLegacyCustomerEvent extends Event {
    /** @var list<int> */
    private array $answers = [];

    public function __construct(
        public readonly int $spaceId,
        /** The legacy value as stored. */
        public readonly string $taxId,
        /** The legacy sector text, trimmed; never empty here. */
        public readonly string $sector,
    ) {
        parent::__construct();
    }

    /**
     * The tax id as the rest of the system compares it (as FinanceApi::contactsByTaxIds expects it):
     * without whitespace and punctuation, upper-cased, letters and digits only. Prefer this one.
     */
    public function normalizedTaxId(): string {
        return (string)preg_replace('/[^0-9A-Z]+/', '', strtoupper($this->taxId));
    }

    /** Digits of the tax id, without punctuation; drops the letters of alphanumeric ids. */
    public function taxIdDigits(): string {
        return (string)preg_replace('/\D+/', '', $this->taxId);
    }

    /** The contact of this workspace that stands for this customer's sector. */
    public function answer(int $contactId): void {
        if ($contactId > 0 && !in_array($contactId, $this->answers, true)) {
            $this->answers[] = $contactId;
        }
    }

    /** @return list<int> distinct contacts the listeners answered with */
    public function answers(): array {
        return $this->answers;
    }
}
