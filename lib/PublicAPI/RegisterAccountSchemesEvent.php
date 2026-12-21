<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use OCP\EventDispatcher\Event;

/**
 * Dispatched by core when it needs the installed account code schemes.
 *
 * A listener registers AccountSchemeInterface descriptors. Registration never
 * throws: AccountSchemeRegistry refuses every claimant of a duplicated id, an
 * invalid id, a scheme of a disabled app and, when more than MAX_SCHEMES are
 * offered, all of them (fail closed).
 */
final class RegisterAccountSchemesEvent extends Event {
    public const MAX_SCHEMES = 50;

    /** @var list<AccountSchemeInterface> */
    private array $schemes = [];
    private bool $overflowed = false;

    public function register(AccountSchemeInterface $scheme): void {
        if (count($this->schemes) < self::MAX_SCHEMES) {
            $this->schemes[] = $scheme;
            return;
        }
        $this->overflowed = true;
    }

    public function overflowed(): bool {
        return $this->overflowed;
    }

    /** @return list<AccountSchemeInterface> */
    public function schemes(): array {
        return $this->schemes;
    }
}
