<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\IConfig;
use OCP\IUserSession;

/**
 * Each user's own theme for the LibreFinance screens. It selects one of the
 * themes that Nextcloud already serves; it never changes the Nextcloud theme.
 */
final class AppearanceService {
    private const APP = 'librefinance';
    private const KEY = 'theme';
    /** `nextcloud` follows the theme chosen in Nextcloud. */
    public const THEMES = ['nextcloud', 'light', 'dark'];

    public function __construct(private IConfig $config, private IUserSession $session) {}

    /**
     * The caller's choice, and whether the administrator enforces one theme for everybody.
     *
     * @return array{theme:string,enforced:bool}
     */
    public function read(): array {
        $theme = $this->config->getUserValue($this->uid(), self::APP, self::KEY, self::THEMES[0]);
        return [
            'theme' => in_array($theme, self::THEMES, true) ? $theme : self::THEMES[0],
            'enforced' => $this->config->getSystemValueString('enforce_theme', '') !== '',
        ];
    }

    /** @return array{theme:string,enforced:bool} */
    public function save(string $theme): array {
        if (!in_array($theme, self::THEMES, true)) {
            throw new DomainException('invalid_theme');
        }
        if ($theme === self::THEMES[0]) {
            $this->config->deleteUserValue($this->uid(), self::APP, self::KEY);
        } else {
            $this->config->setUserValue($this->uid(), self::APP, self::KEY, $theme);
        }
        return $this->read();
    }

    private function uid(): string {
        return $this->session->getUser()?->getUID() ?? throw new DomainException('authentication_required');
    }
}
