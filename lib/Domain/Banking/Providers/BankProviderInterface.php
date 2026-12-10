<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;
interface BankProviderInterface {
    /** Must equal a currently enabled Nextcloud application that owns this implementation. */
    public function appId():string;
    /** Stable bank/product identifier. */
    public function id():string;
    public function name():string;
    /**
     * Read-only, bounded and explicitly authorized by a scheduled worker.
     * Secrets resolved by a vault within provider transport, never in this context.
     * No HTTP route may call this method directly.
     *
     * Failure contract: throw \DomainException whose message is EXACTLY one of
     * the closed provider codes below, or (for compatibility) one of the
     * core codes sync_evidence_conflict, sync_result_invalid, sync_result_too_large,
     * sync_result_out_of_window, sync_staging_unverified, sync_connection_inactive,
     * sync_history_invalid, sync_provider_failed, sync_window_incomplete,
     * sync_lease_held, sync_lease_stale, which pass through unchanged. Any other
     * throwable, unknown, malformed,
     * overlong or free-text message becomes sync_provider_failed; provider
     * messages, URLs, credentials and payloads are never stored, logged or
     * returned and the exception is not chained. A failed window is never an
     * empty window and never advances the checkpoint.
     *  - sync_rate_limited (HTTP 429): provider throttled the read; retry later.
     *  - sync_access_rejected (422): provider rejected the authorization.
     *  - sync_provider_unavailable (503): provider temporarily unavailable.
     *  - sync_binding_mismatch (422): account/scope differs from the connection binding.
     *  - sync_review_required (422): the connection needs human review at the provider.
     *  - sync_reader_unavailable (503): statement reader is unavailable.
     * @return iterable<BankStatementEntry>
     */
    public function fetch(BankConnectionContext $context,
        \DateTimeImmutable $from,\DateTimeImmutable $through):iterable;
}
