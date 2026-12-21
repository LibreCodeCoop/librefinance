<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Accounting;

use OCA\LibreFinance\PublicAPI\AccountSchemeInterface;
use OCP\IL10N;

/**
 * Built-in scheme for the workspace's own reporting codes (for example an
 * accountant's internal grouping). Any non-empty code up to 64 printable
 * characters without surrounding whitespace is accepted; it has no catalog.
 */
final class CustomAccountScheme implements AccountSchemeInterface {
    public const ID = 'custom';

    public function __construct(private IL10N $l10n) {}

    public function id(): string {
        return self::ID;
    }

    public function appId(): string {
        return 'librefinance';
    }

    public function label(): string {
        return $this->l10n->t('Custom reporting codes');
    }

    public function isValidCode(string $code): bool {
        return $code !== '' && strlen($code) <= 64 && trim($code) === $code
            && preg_match('/^[\P{C}]+$/u', $code) === 1;
    }

    public function describeCode(string $code): ?string {
        return null;
    }
}
