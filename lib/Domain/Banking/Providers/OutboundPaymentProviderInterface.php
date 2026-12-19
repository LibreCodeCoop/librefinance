<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

/**
 * Optional capability of a bank provider that can send money from the
 * connection's account: Pix by key, Pix by bank data, TED and transfers inside
 * the same bank.
 *
 * sendPayment() MOVES MONEY. Core only calls it for a payment an authorized
 * user approved, after recording the request (with its request key) before
 * the call, so that every outcome can be recovered.
 *
 * Idempotency: the bank call must carry $payment->requestKey as the bank's
 * idempotency id (or a value derived only from it). Sending the same request
 * key again must return the existing payment and never pay twice. The request
 * key is the only identity: a bank that wants its own ids (e.g. client-made
 * UUIDs) gets ids derived deterministically from the request key
 * (OutboundPayment::deterministicUuid()), never random ones, so a retry
 * carries the same bank id. A provider whose bank has no idempotency support
 * must refuse to send a key it cannot prove unused, by first asking the bank
 * (paymentStatus()) for it.
 *
 * Core sends payments one at a time, batches (lotes) included; there is no
 * batch call here. A provider whose bank API takes several items per request
 * may group them internally, keeping each item idempotent by its request key.
 *
 * Failure contract: throw OutboundPaymentException with one of its codes.
 * Any other throwable from sendPayment() is treated as payment_unknown, and
 * from the other methods as payment_provider_unavailable. Provider texts and
 * payloads are never returned to users; only OutboundPaymentResult::$bankMessage
 * (cut to 255 characters) may carry a short bank text.
 */
interface OutboundPaymentProviderInterface {
    /**
     * What this connection can do: any of OutboundPayment::METHODS ('pix_key',
     * 'pix_account', 'ted', 'internal') plus
     *  - OutboundPayment::CAPABILITY_BANK_SCHEDULING ('bank_scheduling'): the
     *    bank accepts a future payment DATE (no time of day);
     *  - OutboundPayment::CAPABILITY_PIX_KEY_LOOKUP ('pix_key_lookup'):
     *    lookupPixKey() works;
     *  - OutboundPayment::CAPABILITY_BANK_RECEIPT ('bank_receipt'): receipt()
     *    can return the bank's receipts.
     * @return list<string>
     */
    public function outboundCapabilities(BankConnectionContext $context): array;

    /**
     * DICT lookup of a Pix key; throws pix_key_not_found when it does not exist.
     * Without the pix_key_lookup capability it throws
     * payment_capability_unsupported without calling the bank.
     */
    public function lookupPixKey(BankConnectionContext $context, string $keyType, string $key): PixKeyOwner;

    /**
     * Send (or, with $scheduledFor, schedule at the bank) one payment.
     * Idempotent per $payment->requestKey. A method or scheduling the
     * connection does not offer throws payment_capability_unsupported
     * without calling the bank.
     *
     * Scheduling is by date only: the provider sends the calendar date of
     * $scheduledFor in the bank's timezone (America/Sao_Paulo for Brazilian
     * banks) and ignores its time; core only passes $scheduledFor when that
     * time does not matter, and otherwise sends the payment itself at the time.
     * A date that is today (or past) in the bank's timezone is sent as an
     * immediate payment, since banks refuse a schedule that is not in the future.
     *
     * A bank that needs data the payment lacks (e.g. the payee's tax id for a
     * Pix by key) throws payment_rejected without calling the bank.
     *
     * HTTP 429 or any other "slow down" answer throws payment_rate_limited;
     * core backs off and retries later with the same request key.
     */
    public function sendPayment(BankConnectionContext $context, OutboundPayment $payment): OutboundPaymentResult;

    /**
     * Current state of the payment sent with $requestKey ($bankReference when
     * known). Throws payment_not_sent ONLY when the bank answers that it has no
     * payment with that key, so a new attempt with the same key is safe.
     */
    public function paymentStatus(BankConnectionContext $context, string $requestKey, ?string $bankReference): OutboundPaymentResult;

    /**
     * The bank's receipt of a paid payment; null when the bank offers none
     * (yet), and always null without the bank_receipt capability.
     */
    public function receipt(BankConnectionContext $context, string $bankReference): ?PaymentReceipt;
}
