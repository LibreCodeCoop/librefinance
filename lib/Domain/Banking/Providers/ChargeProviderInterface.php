<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Providers;

/**
 * Optional capability of a bank provider that can collect money for a sales
 * invoice: a Pix charge (QR code / copy-and-paste, with or without due date) or
 * a registered boleto. Nothing here moves money out of the account; the payer
 * pays on their own. Core records each request before it reaches the provider,
 * and only trusts what the provider reads back from the bank (a webhook body is
 * never trusted).
 *
 * Failure contract: throw \DomainException whose message is EXACTLY one of:
 *  - charge_rate_limited (429), charge_access_rejected (422), charge_provider_unavailable (503),
 *  - charge_binding_mismatch (422), charge_not_found (404),
 *  - charge_method_unavailable (422): the method is not configured for this connection,
 *  - charge_payer_invalid (422): the payer data the bank needs is missing or invalid,
 *  - charge_rejected (422): the bank refused the request (nothing was created),
 *  - charge_not_sent (503): the request never left for the bank; nothing was created,
 *  - charge_unconfirmed (503): the outcome is unknown (timeout or transport failure
 *    after the request may have reached the bank); core keeps the charge as
 *    requested and later asks charge() before sending it again with the same id.
 * Any other throwable becomes charge_provider_unavailable for reads and
 * charge_unconfirmed for creation and cancellation. Provider texts and payloads
 * are never returned.
 */
interface ChargeProviderInterface {
    /** @return list<string> methods this provider offers for the connection (subset of ChargeRequest::METHODS) */
    public function chargeMethods(BankConnectionContext $context): array;

    /**
     * Create the charge at the bank. Creating again with the same chargeId/reference
     * must never create a second charge (the provider checks first or the bank refuses).
     */
    public function createCharge(BankConnectionContext $context, ChargeRequest $request): ProviderCharge;

    /** Current state of a charge previously created with this request; null when the bank does not know it. */
    public function charge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ?ProviderCharge;

    /** Cancel an open charge so it can no longer be paid; returns its state after cancelling. */
    public function cancelCharge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ProviderCharge;
}
