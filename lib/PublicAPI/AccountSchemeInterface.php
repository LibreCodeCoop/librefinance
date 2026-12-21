<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

/**
 * An external code scheme that ledger accounts can be mapped to, such as a
 * national referential chart of accounts used by electronic bookkeeping.
 *
 * Contract v1. Implementations are pure descriptors: they validate and label
 * codes and never read or write ledger data. The core stores the mappings and
 * enforces workspace authorization; a scheme grants no access by itself.
 */
interface AccountSchemeInterface {
    /** Stable identifier, /^[a-z0-9][a-z0-9._-]{0,63}$/, unique across installed apps. */
    public function id(): string;

    /** Nextcloud app id that owns the scheme; the scheme is ignored while that app is disabled. */
    public function appId(): string;

    /** Human-readable, translated name. */
    public function label(): string;

    /** Whether the code exists in the scheme (format and, when known, membership). */
    public function isValidCode(string $code): bool;

    /** Translated description of a valid code, or null when the scheme has none. */
    public function describeCode(string $code): ?string;
}
