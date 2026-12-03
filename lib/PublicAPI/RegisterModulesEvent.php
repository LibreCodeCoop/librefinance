<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use LogicException;
use OCP\EventDispatcher\Event;

/**
 * Dispatched by core when looking for installed extension modules.
 *
 * A listener registers one ModuleDescriptor (contract v1, see its docblock) per
 * module. Registration is only a declaration: it grants no access. Core later
 * discovers a descriptor only when it is version-compatible, its app is enabled
 * for the current user and it does not reuse a built-in module ID; the
 * workspace flag, administrative policy and the descriptor role floor are then
 * enforced by ModuleService on every request. A duplicate appId raises
 * LogicException. A future-version descriptor is accepted here but never
 * discovered or authorized.
 *
 * Handoff for optional bank, payment, fiscal and specialized apps: register
 * from your app's event listener, authorize only through FinanceApi and
 * ModuleService, and never write the core lf_*, lfb_*, lfob_*, lfi_* or lfm_*
 * tables. Navigation URLs come only from IURLGenerator::linkToRoute().
 */
final class RegisterModulesEvent extends Event {
    /** @var array<string, ModuleDescriptor> */
    private array $modules = [];

    public function register(ModuleDescriptor $descriptor): void {
        if (isset($this->modules[$descriptor->appId])) {
            throw new LogicException('Module already registered: ' . $descriptor->appId);
        }
        $this->modules[$descriptor->appId] = $descriptor;
    }

    /** @return array<string, ModuleDescriptor> */
    public function modules(): array {
        ksort($this->modules);
        return $this->modules;
    }
}
