<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use OCP\EventDispatcher\Event;

/**
 * Dispatched when the LibreFinance page loads, so that a module app adds the
 * script of its own screens. The script registers each screen in the browser
 * (see docs/MODULE_SCREENS.md); core shows it only where the server lists the
 * module as enabled for the workspace. The rules are ModuleScreenScripts'.
 */
final class LoadModuleScreensEvent extends Event {
    private ModuleScreenScripts $scripts;

    public function __construct() {
        parent::__construct();
        $this->scripts = new ModuleScreenScripts();
    }

    /** Adds js/{$file}.js of the app $appId (librefinance_*), once per app. */
    public function addScript(string $appId, string $file): void {
        $this->scripts->add($appId, $file);
    }

    /** @return array<string, string> script file per app id, in the order added */
    public function scripts(): array {
        return $this->scripts->all();
    }
}
