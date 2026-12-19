<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

use DateTimeImmutable;

/**
 * Optional capability of a bank provider that also speaks the standard Pix API
 * (BACEN "API Pix" v2): list the Pix received by the connection's account and
 * refund (devolução) part or all of one of them.
 *
 * refundPix() MOVES MONEY. Core only calls it from an explicit, authenticated
 * user request with bank.manage, after checking the remaining refundable
 * amount, and records every request before it reaches the provider.
 *
 * Failure contract: throw \DomainException whose message is EXACTLY one of:
 *  - pix_rate_limited (429), pix_access_rejected (422), pix_provider_unavailable (503),
 *  - pix_binding_mismatch (422), pix_not_found (404),
 *  - pix_refund_rejected (422): the bank refused the refund (nothing moved),
 *  - pix_refund_not_sent (503): the request never left for the bank (credentials,
 *    token or binding checks failed first); nothing moved,
 *  - pix_refund_unconfirmed (503): the outcome is unknown (timeout or transport
 *    failure after the request may have reached the bank); core keeps the refund
 *    as processing and the operator re-checks it with pixRefund().
 * Any other throwable becomes pix_provider_unavailable for reads and
 * pix_refund_unconfirmed for refunds. Provider texts and payloads are never returned.
 */
interface PixProviderInterface {
    /**
     * Pix received in [$from, $through), newest first is not required.
     * @return list<ReceivedPix>
     */
    public function receivedPix(BankConnectionContext $context, DateTimeImmutable $from, DateTimeImmutable $through): array;

    /** One received Pix by its end-to-end id, with its refunds; null when the bank does not know it. */
    public function receivedPixById(BankConnectionContext $context, string $endToEndId): ?ReceivedPix;

    /**
     * Ask the bank to refund $amountCents of the received Pix. $refundId is the
     * caller-chosen idempotency id (1-35 alphanumerics): asking again with the
     * same id never refunds twice.
     */
    public function refundPix(BankConnectionContext $context, string $endToEndId, string $refundId,
        int $amountCents, string $description): PixRefund;

    /** Current state of a refund previously requested with $refundId. */
    public function pixRefund(BankConnectionContext $context, string $endToEndId, string $refundId): PixRefund;
}
