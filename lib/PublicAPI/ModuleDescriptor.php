<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use InvalidArgumentException;

/**
 * Versioned descriptor of an optional LibreFinance module (contract v1).
 *
 * Field contract (v1):
 * - appId: the installed Nextcloud app ID, `librefinance_[a-z][a-z0-9_]{2,40}`.
 *   It is also the module ID used by ModuleService gates and workspace flags.
 * - name (1..120 characters) and description (0..255 characters): plain text
 *   labels. They are rendered as text and never as HTML.
 * - routeName: a Nextcloud route name owned by the app. It must start with
 *   `<appId>.` and match `[a-z0-9_.]+`. The only exception is the built-in
 *   `librefinance.page.index`, accepted solely for the core domains
 *   librefinance_reports, librefinance_obligations, librefinance_banking,
 *   librefinance_invoicing, librefinance_import and librefinance_stock. An
 *   extension can never claim another app's route nor the core page.
 * - requiredRole: viewer, auditor, operator or manager. It is a server-side
 *   floor enforced by ModuleService, not only a menu filter.
 * - contractVersion: integer in 1..65535.
 *
 * Version negotiation: only SUPPORTED_CONTRACT_VERSION (1) is supported. A
 * descriptor for a newer version is valid and registrable, so a newer app does
 * not break discovery, but isCompatible() is false and core never discovers,
 * lists, toggles or authorizes it (gates answer `module_not_found`). Core never
 * downgrades or reinterprets a future descriptor.
 *
 * Ownership and safe native navigation: the app owns its routeName. Core
 * derives the URL only with IURLGenerator::linkToRoute(), never from
 * descriptor-provided URLs, scripts or HTML. A module has one link and no
 * injected script, inline handler or arbitrary UI. Navigation never replaces
 * server authorization: the target route must call the documented gates.
 * Discovery additionally requires the app to be enabled for the current user.
 *
 * Compatibility and upgrade handoff for optional bank, payment, fiscal and
 * specialized apps: declare contract version 1, keep the appId and routeName
 * stable across releases, and publish a new contractVersion only together with
 * a core release that supports it. Authorize every request exclusively through
 * the documented FinanceApi and ModuleService gates (requireEnabled,
 * requireEnabledForCapability). Never write the core lf_*, lfb_*, lfob_*,
 * lfi_* or lfm_* tables directly. Revoking a capability or disabling the module
 * denies later requests and preserves the existing ledger and audit history.
 */
final readonly class ModuleDescriptor {
    public const SUPPORTED_CONTRACT_VERSION = 1;

    public function __construct(
        public string $appId,
        public string $name,
        public string $description,
        public string $routeName,
        public string $requiredRole = 'viewer',
        public int $contractVersion = self::SUPPORTED_CONTRACT_VERSION,
    ) {
        if ($contractVersion < 1 || $contractVersion > 65535) {
            throw new InvalidArgumentException('Invalid module contract version');
        }
        if (!preg_match('/^librefinance_[a-z][a-z0-9_]{2,40}$/D', $appId)) {
            throw new InvalidArgumentException('Invalid module ID');
        }
        if (trim($name) === '' || mb_strlen($name) > 120 || mb_strlen($description) > 255) {
            throw new InvalidArgumentException('Invalid module label');
        }
        if (!(str_starts_with($routeName, $appId . '.') ||
            ($routeName === 'librefinance.page.index' && in_array($appId, [
                'librefinance_reports', 'librefinance_obligations',
                'librefinance_banking', 'librefinance_invoicing',
                'librefinance_import', 'librefinance_stock',
            ], true))) || !preg_match('/^[a-z0-9_.]+$/D', $routeName)) {
            throw new InvalidArgumentException('Module route must belong to its app');
        }
        if (!in_array($requiredRole, ['viewer', 'auditor', 'operator', 'manager'], true)) {
            throw new InvalidArgumentException('Invalid module permission');
        }
    }

    /** A valid descriptor may target a future incompatible contract. */
    public function isCompatible(): bool {
        return $this->contractVersion === self::SUPPORTED_CONTRACT_VERSION;
    }
}
