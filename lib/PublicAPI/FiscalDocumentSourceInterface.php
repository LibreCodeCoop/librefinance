<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

/**
 * A provider of authorized fiscal documents (fiscal document contract v1),
 * for example an NFS-e app. Registered through
 * RegisterFiscalDocumentSourcesEvent.
 *
 * Core checks the caller's workspace access (reports.read) before it calls
 * documents(); the source only returns the documents of that workspace. It
 * must not call a government service, write anything or expose credentials:
 * it reads what the app already stored.
 *
 * documents() returns, ordered by key ascending, at most $limit documents of
 * the workspace whose competence is in [$from, $to] (Y-m-d, inclusive) and
 * whose key is greater than $afterKey ('' = from the start).
 */
interface FiscalDocumentSourceInterface {
    public function id(): string;

    public function appId(): string;

    public function label(): string;

    /** @return list<FiscalDocument> */
    public function documents(int $spaceId, string $from, string $to, string $afterKey, int $limit): array;
}
