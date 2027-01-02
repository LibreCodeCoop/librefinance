<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Providers;

/**
 * Optional capability of a charge provider that can return the money of a paid charge and
 * tell what was taken back from it. A provider with charges only does not implement it.
 *
 * refundCharge() MOVES MONEY. Core records the request first and calls it with a refund id
 * that never changes. Repeating the same refund id must never refund twice: send it as the
 * provider's idempotency key, or look the refund up before creating it.
 *
 * Failure contract: throw \DomainException whose message is EXACTLY one of:
 *  - charge_rate_limited, charge_access_rejected, charge_binding_mismatch, charge_not_found,
 *    charge_provider_unavailable: as in ChargeProviderInterface,
 *  - charge_refund_rejected: the provider refused the refund (nothing moved),
 *  - charge_refund_not_sent: the request never left for the provider,
 *  - charge_refund_unconfirmed: the outcome is unknown.
 * For refundCharge(), any other throwable and charge_provider_unavailable count as unconfirmed.
 */
interface ChargeRefundProviderInterface {
    /** @return list<string> charge methods this connection can refund (subset of ChargeRequest::METHODS) */
    public function refundableMethods(BankConnectionContext $context): array;

    /** Return $amountCents of a paid charge to its payer, in full or in part. */
    public function refundCharge(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef,
        string $refundId, int $amountCents): ChargeRefund;

    /**
     * Every refund of a paid charge, including those made outside LibreFinance, and its dispute.
     * A refund created by refundCharge() carries its refund id or the provider reference returned then.
     */
    public function chargeReversals(BankConnectionContext $context, ChargeRequest $request, ?string $providerRef): ChargeReversals;
}
