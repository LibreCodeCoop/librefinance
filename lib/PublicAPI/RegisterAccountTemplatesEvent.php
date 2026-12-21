<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use OCP\EventDispatcher\Event;

/**
 * Dispatched by core when it needs the installed chart of accounts templates.
 *
 * A listener registers AccountTemplateInterface descriptors. Registration never
 * throws: AccountTemplateRegistry refuses every claimant of a duplicated id, a
 * built-in id, an invalid template, a template of a disabled app and, when more
 * than MAX_TEMPLATES are offered, every registered template (fail closed).
 */
final class RegisterAccountTemplatesEvent extends Event {
    public const MAX_TEMPLATES = 20;

    /** @var list<AccountTemplateInterface> */
    private array $templates = [];
    private bool $overflowed = false;

    public function register(AccountTemplateInterface $template): void {
        if (count($this->templates) < self::MAX_TEMPLATES) {
            $this->templates[] = $template;
            return;
        }
        $this->overflowed = true;
    }

    public function overflowed(): bool {
        return $this->overflowed;
    }

    /** @return list<AccountTemplateInterface> */
    public function templates(): array {
        return $this->templates;
    }
}
