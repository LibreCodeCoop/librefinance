<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

/**
 * Optional capability of a bank provider: the account's current balance as the
 * bank reports it now. Read-only. Core uses it only to compare with the ledger;
 * it is never posted.
 *
 * Failure contract: throw \DomainException whose message is EXACTLY one of
 * balance_rate_limited (429), balance_access_rejected (422),
 * balance_binding_mismatch (422) or balance_provider_unavailable (503). Any
 * other throwable becomes balance_provider_unavailable. Provider texts and
 * payloads are never returned.
 */
interface BalanceProviderInterface {
    public function currentBalance(BankConnectionContext $context): ProviderBalance;
}
