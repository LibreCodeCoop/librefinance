<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Providers;

/**
 * Optional for a bank provider: the IANA time zone of the bank's own calendar
 * (statement booking dates, scheduling dates, "today" for a due date), such as
 * America/Sao_Paulo for a Brazilian bank. A provider without it uses the
 * space's time zone (docs/DATES.md).
 */
interface BankTimeZoneInterface {
    public function bankTimeZone(): string;
}
