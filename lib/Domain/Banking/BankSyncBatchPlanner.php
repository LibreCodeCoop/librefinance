<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;

/**
 * Pure, deterministic planner that splits the entries of ONE bounded
 * synchronization window into ingestion batches of at most BATCH_SIZE.
 *
 * Entries are ordered by (date, provider entry identity). The identity of an
 * entry is only the provider's own externalId (ProviderStatementIngestionService
 * derives the stored identifier from it), never a batch index or position, so a
 * retry that returns the same entries, or a late entry that shifts the batch
 * boundaries, keeps every identity. A duplicate identity or a window above
 * WINDOW_LIMIT is rejected before anything is staged.
 */
final class BankSyncBatchPlanner {
    public const BATCH_SIZE = ProviderStatementIngestionService::MAX_ENTRIES;
    public const WINDOW_LIMIT = 1000;

    /**
     * @param list<BankStatementEntry> $entries
     * @return list<list<BankStatementEntry>>
     */
    public static function plan(array $entries, int $batchSize = self::BATCH_SIZE,
        int $windowLimit = self::WINDOW_LIMIT): array {
        if ($batchSize < 1 || $batchSize > self::BATCH_SIZE || $windowLimit < 1) {
            throw new DomainException('invalid_import_batch');
        }
        if (count($entries) > $windowLimit) {
            throw new DomainException('sync_result_too_large');
        }
        $seen = [];
        foreach ($entries as $entry) {
            if (!($entry instanceof BankStatementEntry)) {
                throw new DomainException('sync_result_invalid');
            }
            if (isset($seen[$entry->externalId])) {
                throw new DomainException('invalid_import_transaction');
            }
            $seen[$entry->externalId] = true;
        }
        $sorted = array_values($entries);
        usort($sorted, static function (BankStatementEntry $a, BankStatementEntry $b): int {
            $byDate = strcmp($a->date, $b->date);
            return $byDate !== 0 ? $byDate : strcmp($a->externalId, $b->externalId);
        });
        return array_chunk($sorted, $batchSize);
    }

    /**
     * Stable fingerprint of one chunk's content (identity, date, amount and
     * description): an identical chunk replays under the same batch key, a
     * different composition gets another key and is deduplicated per entry.
     *
     * @param list<BankStatementEntry> $chunk
     */
    public static function fingerprint(array $chunk): string {
        $rows = [];
        foreach ($chunk as $entry) {
            $rows[] = [$entry->externalId, $entry->date, $entry->amountMinor, $entry->description];
        }
        return substr(hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)), 0, 16);
    }
}
