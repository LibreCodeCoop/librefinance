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
 * contact of that sector through answer(). Without an answer, core takes the single contact of the
 * workspace whose tax id has the same digits. An answer naming a contact outside the workspace is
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

    /** Digits of the tax id, without punctuation. */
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
