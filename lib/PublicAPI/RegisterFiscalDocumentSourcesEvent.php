<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use OCP\EventDispatcher\Event;

/**
 * Dispatched by core when it needs the installed fiscal document sources.
 *
 * A listener registers FiscalDocumentSourceInterface providers. Registration
 * never throws: FiscalDocumentSourceRegistry refuses every claimant of a
 * duplicated id, an invalid id, a source of a disabled app and, when more
 * than MAX_SOURCES are offered, all of them (fail closed).
 */
final class RegisterFiscalDocumentSourcesEvent extends Event {
    public const MAX_SOURCES = 20;

    /** @var list<FiscalDocumentSourceInterface> */
    private array $sources = [];
    private bool $overflowed = false;

    public function register(FiscalDocumentSourceInterface $source): void {
        if (count($this->sources) < self::MAX_SOURCES) {
            $this->sources[] = $source;
            return;
        }
        $this->overflowed = true;
    }

    public function overflowed(): bool {
        return $this->overflowed;
    }

    /** @return list<FiscalDocumentSourceInterface> */
    public function sources(): array {
        return $this->sources;
    }
}
