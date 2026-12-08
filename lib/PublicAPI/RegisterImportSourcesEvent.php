<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use OCP\EventDispatcher\Event;

/**
 * Dispatched by core when looking for installed migration source providers.
 *
 * A listener of a separately installed app registers ImportSourceInterface
 * descriptors (contract v1, see its docblock). Registration is only a
 * declaration and grants no access, no destination write authority and no
 * network or credential handling. Unlike RegisterModulesEvent it never throws:
 * every registration is kept so ImportSourceRegistry can mark duplicate IDs
 * (all claimants are refused, none silently wins) and invalid descriptors.
 */
final class RegisterImportSourcesEvent extends Event {
    public const MAX_SOURCES = 50;

    /** @var list<ImportSourceInterface> */
    private array $sources = [];
    private bool $overflowed = false;

    public function register(ImportSourceInterface $source): void {
        if (count($this->sources) < self::MAX_SOURCES) {
            $this->sources[] = $source;
            return;
        }
        // Dropped registrations could hide a duplicate claimant: fail closed.
        $this->overflowed = true;
    }

    /** True when more than MAX_SOURCES registrations were attempted. */
    public function overflowed(): bool {
        return $this->overflowed;
    }

    /** @return list<ImportSourceInterface> */
    public function sources(): array {
        return $this->sources;
    }
}
