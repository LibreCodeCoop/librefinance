<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Accounting;

use DomainException;

/**
 * Pure chart-of-accounts hierarchy and template validation.
 *
 * No persistence, authorization or posting happens here. Account entries are
 * arrays with: code, name, class, and optionally kind ('group'|'leaf', default
 * 'leaf'), parent (code|null), is_bank (bool) and space_id (int). Legacy flat
 * accounts without kind/parent are valid postable leaves with no parent.
 */
final class AccountHierarchy {
    public const CLASSES = ['asset', 'liability', 'equity', 'revenue', 'expense'];
    public const KIND_GROUP = 'group';
    public const KIND_LEAF = 'leaf';
    public const MAX_ACCOUNTS = 500;
    public const MAX_DEPTH = 8;

    /**
     * Validate a set of accounts and return normalized entries ordered so a
     * parent always precedes its children (stable relative to input order).
     *
     * @param list<array<string, mixed>> $accounts
     * @return list<array{code: string, name: string, class: string, kind: string, parent: ?string, is_bank: bool, space_id: ?int}>
     */
    public static function validate(array $accounts): array {
        if (!array_is_list($accounts) || count($accounts) > self::MAX_ACCOUNTS) {
            throw new DomainException('invalid_hierarchy');
        }
        $byCode = [];
        foreach ($accounts as $raw) {
            if (!is_array($raw)) {
                throw new DomainException('invalid_account');
            }
            $account = self::normalizeAccount($raw);
            if (isset($byCode[$account['code']])) {
                throw new DomainException('duplicate_account_code');
            }
            $byCode[$account['code']] = $account;
        }

        $childCount = [];
        foreach ($byCode as $account) {
            $parentCode = $account['parent'];
            if ($parentCode === null) {
                continue;
            }
            if (!isset($byCode[$parentCode])) {
                throw new DomainException('unknown_parent');
            }
            $parent = $byCode[$parentCode];
            if ($parent['kind'] !== self::KIND_GROUP) {
                throw new DomainException('parent_not_group');
            }
            if ($parent['class'] !== $account['class']) {
                throw new DomainException('parent_class_mismatch');
            }
            if ($parent['space_id'] !== $account['space_id']) {
                throw new DomainException('parent_space_mismatch');
            }
            $childCount[$parentCode] = ($childCount[$parentCode] ?? 0) + 1;
        }

        // Cycle and depth detection by walking each parent chain.
        $depths = [];
        foreach ($byCode as $code => $_) {
            $seen = [];
            $cursor = $code;
            $depth = 1;
            while ($byCode[$cursor]['parent'] !== null) {
                $seen[$cursor] = true;
                $cursor = $byCode[$cursor]['parent'];
                if (isset($seen[$cursor])) {
                    throw new DomainException('hierarchy_cycle');
                }
                $depth++;
                if ($depth > self::MAX_DEPTH) {
                    throw new DomainException('hierarchy_too_deep');
                }
            }
            $depths[$code] = $depth;
        }

        // Stable parent-first order: by depth, preserving input order within a depth.
        $position = array_flip(array_keys($byCode));
        $codes = array_keys($byCode);
        usort($codes, static fn (string $a, string $b): int => [$depths[$a], $position[$a]] <=> [$depths[$b], $position[$b]]);
        return array_map(static fn (string $code): array => $byCode[$code], $codes);
    }

    /**
     * Validate a template and preview what applying it would do against the
     * given existing accounts. Never modifies anything; applying requires a
     * separate explicit confirmation of the returned digest.
     *
     * @param array<string, mixed> $template id, version, accounts
     * @param list<array<string, mixed>> $existing accounts already in the book
     * @return array{template_id: string, version: int, create: list<array<string, mixed>>, unchanged: list<string>, requires_confirmation: bool, digest: string}
     */
    public static function previewTemplate(array $template, array $existing = []): array {
        $id = $template['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $id)) {
            throw new DomainException('invalid_template_identity');
        }
        $version = $template['version'] ?? null;
        if (!is_int($version) || $version < 1 || $version > 1000000) {
            throw new DomainException('invalid_template_identity');
        }
        $accounts = $template['accounts'] ?? null;
        if (!is_array($accounts) || $accounts === []) {
            throw new DomainException('invalid_template');
        }
        $ordered = self::validate($accounts);

        $existingByCode = [];
        foreach ($existing as $raw) {
            if (!is_array($raw)) {
                throw new DomainException('invalid_account');
            }
            $account = self::normalizeAccount($raw);
            if (isset($existingByCode[$account['code']])) {
                throw new DomainException('duplicate_account_code');
            }
            $existingByCode[$account['code']] = $account;
        }

        $create = [];
        $unchanged = [];
        foreach ($ordered as $account) {
            $current = $existingByCode[$account['code']] ?? null;
            if ($current === null) {
                $create[] = $account;
                continue;
            }
            // Replay is a no-op only for an identical definition; never rewrite
            // class, kind or posting semantics of an existing account.
            if ($current['class'] !== $account['class']
                || $current['kind'] !== $account['kind']
                || $current['is_bank'] !== $account['is_bank']) {
                throw new DomainException('template_code_conflict');
            }
            $unchanged[] = $account['code'];
        }

        // New accounts may only hang under a parent that exists in the template.
        // Parents already in the book must not have been turned into leaves.
        foreach ($create as $account) {
            if ($account['parent'] !== null && isset($existingByCode[$account['parent']])
                && $existingByCode[$account['parent']]['kind'] !== self::KIND_GROUP) {
                throw new DomainException('parent_not_group');
            }
        }

        // Validate the merged result so retained ancestry (depth, space, class,
        // cycles) is checked, not just the template in isolation.
        if ($create !== []) {
            self::validate(array_values(array_merge(array_values($existingByCode), $create)));
        }

        return [
            'template_id' => $id,
            'version' => $version,
            'create' => $create,
            'unchanged' => $unchanged,
            'requires_confirmation' => true,
            'digest' => hash('sha256', json_encode([$id, $version, $create, $unchanged], JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Reject ambiguous template identities in a catalog (same id twice).
     *
     * @param list<array<string, mixed>> $templates
     */
    public static function validateCatalog(array $templates): void {
        $ids = [];
        foreach ($templates as $template) {
            $id = is_array($template) ? ($template['id'] ?? null) : null;
            if (!is_string($id) || !preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $id)) {
                throw new DomainException('invalid_template_identity');
            }
            if (isset($ids[$id])) {
                throw new DomainException('ambiguous_template_identity');
            }
            $ids[$id] = true;
            self::previewTemplate($template);
        }
    }

    /**
     * Roll exact integer minor-unit balances up the hierarchy. Only leaves
     * carry balances, so a parent and its children are never counted twice.
     *
     * @param list<array<string, mixed>> $accounts
     * @param array<string, int> $leafBalances balance per account code
     * @return array<string, int> rollup per code (leaf: own balance)
     */
    public static function rollup(array $accounts, array $leafBalances): array {
        $ordered = self::validate($accounts);
        $kinds = [];
        foreach ($ordered as $account) {
            $kinds[$account['code']] = $account['kind'];
        }
        $totals = [];
        foreach ($ordered as $account) {
            $totals[$account['code']] = 0;
        }
        foreach ($leafBalances as $code => $balance) {
            $code = (string)$code;
            if (!isset($kinds[$code]) || !is_int($balance)) {
                throw new DomainException('invalid_balance');
            }
            if ($kinds[$code] === self::KIND_GROUP) {
                if ($balance !== 0) {
                    throw new DomainException('group_not_postable');
                }
                continue;
            }
            $totals[$code] = $balance;
        }
        foreach (array_reverse($ordered) as $account) {
            $parent = $account['parent'];
            if ($parent === null) {
                continue;
            }
            $sum = $totals[$parent] + $totals[$account['code']];
            if (!is_int($sum)) {
                throw new DomainException('balance_overflow');
            }
            $totals[$parent] = $sum;
        }
        return $totals;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{code: string, name: string, class: string, kind: string, parent: ?string, is_bank: bool, space_id: ?int}
     */
    private static function normalizeAccount(array $raw): array {
        $code = self::normalizeCode($raw['code'] ?? null);
        $name = $raw['name'] ?? null;
        if (!is_string($name)) {
            throw new DomainException('invalid_account');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 150) {
            throw new DomainException('invalid_account');
        }
        $class = $raw['class'] ?? null;
        if (!is_string($class) || !in_array($class, self::CLASSES, true)) {
            throw new DomainException('invalid_account_class');
        }
        $kind = $raw['kind'] ?? self::KIND_LEAF;
        if ($kind !== self::KIND_GROUP && $kind !== self::KIND_LEAF) {
            throw new DomainException('invalid_account_kind');
        }
        $isBank = $raw['is_bank'] ?? false;
        if (!is_bool($isBank)) {
            throw new DomainException('invalid_account');
        }
        if ($isBank && ($class !== 'asset' || $kind !== self::KIND_LEAF)) {
            throw new DomainException('invalid_bank_class');
        }
        $parent = $raw['parent'] ?? null;
        if ($parent === '') {
            $parent = null;
        }
        if ($parent !== null) {
            $parent = self::normalizeCode($parent);
            if ($parent === $code) {
                throw new DomainException('hierarchy_cycle');
            }
        }
        $spaceId = $raw['space_id'] ?? null;
        if ($spaceId !== null && (!is_int($spaceId) || $spaceId < 1)) {
            throw new DomainException('invalid_account');
        }
        return ['code' => $code, 'name' => $name, 'class' => $class, 'kind' => $kind,
            'parent' => $parent, 'is_bank' => $isBank, 'space_id' => $spaceId];
    }

    private static function normalizeCode(mixed $code): string {
        if (!is_string($code)) {
            throw new DomainException('invalid_account_code');
        }
        $code = strtoupper(trim($code));
        if (!preg_match('/^[A-Z0-9_-]{1,32}$/D', $code)) {
            throw new DomainException('invalid_account_code');
        }
        return $code;
    }
}
