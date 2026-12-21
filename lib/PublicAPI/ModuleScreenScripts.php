<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

/**
 * The screen scripts that module apps asked for (LoadModuleScreensEvent):
 * one per LibreFinance module app (app id librefinance_*), a plain file name
 * of the app's js/ folder, at most MAX_SCRIPTS. Anything else is ignored, so
 * a broken module never blocks the page.
 */
final class ModuleScreenScripts {
    public const MAX_SCRIPTS = 20;
    private const APP = '/^librefinance_[a-z0-9_]{1,48}$/D';
    private const FILE = '/^[a-z0-9][a-z0-9_-]{0,63}$/D';

    /** @var array<string, string> script file per app id */
    private array $scripts = [];

    public function add(string $appId, string $file): void {
        if (preg_match(self::APP, $appId) !== 1 || preg_match(self::FILE, $file) !== 1
            || isset($this->scripts[$appId]) || count($this->scripts) >= self::MAX_SCRIPTS) {
            return;
        }
        $this->scripts[$appId] = $file;
    }

    /** @return array<string, string> script file per app id, in the order added */
    public function all(): array {
        return $this->scripts;
    }
}
