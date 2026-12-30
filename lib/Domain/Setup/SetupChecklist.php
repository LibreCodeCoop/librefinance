<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Setup;

use DomainException;
use OCA\LibreFinance\Domain\Saas\FinancialCapabilities;

/**
 * The first steps in a workspace: which ones its purpose needs, which ones the
 * person's role can do, and whether the books already show them as done.
 */
final class SetupChecklist {
    /** Steps of each purpose, in the order in which they help each other. */
    public const PURPOSES = [
        'personal' => ['account', 'opening', 'categories', 'entry'],
        'business' => ['company', 'account', 'opening', 'categories', 'contacts', 'entry'],
        'organization' => ['company', 'account', 'opening', 'categories', 'contacts', 'people', 'entry'],
    ];
    private const CAPABILITIES = [
        'company' => 'companies.manage',
        'account' => 'accounts.manage',
        'opening' => 'ledger.post',
        'categories' => 'categories.manage',
        'contacts' => 'contacts.manage',
        'people' => 'roles.manage',
        'entry' => 'ledger.post',
    ];

    /**
     * @param array<string,bool> $done What the workspace already has, by step
     * @param list<string> $skipped
     * @return list<array{id:string,done:bool,skipped:bool}> Only the steps that the role can do
     */
    public static function steps(string $purpose, string $role, array $done, array $skipped): array {
        $steps = array_filter(self::PURPOSES[self::purpose($purpose)],
            static fn(string $id): bool => FinancialCapabilities::allows($role, self::CAPABILITIES[$id]));
        return array_map(static fn(string $id): array => ['id' => $id, 'done' => $done[$id] ?? false,
            'skipped' => in_array($id, $skipped, true)], array_values($steps));
    }

    public static function purpose(string $purpose): string {
        return isset(self::PURPOSES[$purpose]) ? $purpose : throw new DomainException('invalid_setup_purpose');
    }

    /**
     * @param array<mixed> $skipped
     * @return list<string>
     */
    public static function skipped(array $skipped): array {
        foreach ($skipped as $id) {
            if (!is_string($id) || !isset(self::CAPABILITIES[$id])) {
                throw new DomainException('invalid_setup_step');
            }
        }
        return array_values(array_unique($skipped));
    }
}
