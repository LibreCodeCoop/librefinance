<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

/**
 * A chart of accounts template contributed by an app, for example a national
 * chart. Applying it follows the built-in template rules: preview, explicit
 * confirmation, existing accounts are never changed, repeating creates nothing.
 */
interface AccountTemplateInterface {
    /** Stable identifier, /^[a-z0-9][a-z0-9._-]{0,63}$/, unique across installed apps. */
    public function id(): string;

    /** Nextcloud app id that owns the template; the template is ignored while that app is disabled. */
    public function appId(): string;

    /** Human-readable, translated name. */
    public function label(): string;

    /** Positive version; raise it whenever accounts() changes. */
    public function version(): int;

    /**
     * Accounts in any order, at most 500:
     * code (/^[A-Z0-9_-]{1,32}$/), name, class (asset|liability|equity|revenue|expense),
     * kind (group|leaf, default leaf), parent (code or null), and optionally
     * nature (asset|liability|equity|result|memorandum|other) stored as the
     * account's nature override, and mappings: a map of account scheme id to
     * external code, at most 5, created for the new accounts from mappingsValidFrom().
     *
     * @return list<array{code:string,name:string,class:string,kind?:string,parent?:?string,nature?:?string,mappings?:array<string,string>}>
     */
    public function accounts(): array;

    /** First day (Y-m-d) of the mappings created by this template. */
    public function mappingsValidFrom(): string;
}
