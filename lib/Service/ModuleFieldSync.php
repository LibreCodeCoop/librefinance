<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use OCA\LibreFinance\PublicAPI\ModuleFieldDescriptor;

/**
 * Pure plan of how the custom field definitions of one workspace follow the module fields that
 * enabled apps register (RegisterModuleFieldsEvent). Writes nothing.
 *
 * - A registered field missing from the workspace is created (active, visible, never required),
 *   unless its entity kind already has MAX_PER_KIND definitions or its key is taken there by a
 *   workspace field or another app: then it is skipped (listed in `skipped`, for a warning) and
 *   the existing field is never touched.
 * - A field of the app that changed its label, help, section, scope, default, options or order is
 *   updated. Its type never changes: a different type is skipped (a module uses a new key).
 * - A field of an app that registers fields but no longer this one is deactivated (values kept);
 *   registered again, it is active again. Fields of an app that registers nothing (disabled or
 *   removed) are left as they are: core hides them while the app is not enabled. Nor are fields
 *   deactivated when the registration was partial ($deactivate false: a listener threw), nor
 *   those of an app with refused descriptors ($failedApps).
 */
final class ModuleFieldSync {
    public const MAX_PER_KIND = 30;
    private const MUTABLE = ['label', 'help_text', 'section_label', 'applies_to', 'default_from',
        'options_json', 'sort_order', 'active', 'module_id'];

    /**
     * The definition rows the descriptors ask for, keyed "entityKind:key".
     *
     * @param list<ModuleFieldDescriptor> $descriptors
     * @return array<string,array<string,mixed>>
     */
    public static function wanted(array $descriptors): array {
        $rows = [];
        foreach ($descriptors as $field) {
            foreach ($field->entityKinds as $kind) {
                $id = $kind . ':' . $field->key;
                // Two apps claiming one key on one kind: the first (by app id) keeps it.
                if (isset($rows[$id])) {
                    continue;
                }
                $default = $field->defaultFor($kind);
                $rows[$id] = [
                    'entity_kind' => $kind, 'field_key' => $field->key, 'owner_app' => $field->appId,
                    'field_type' => $field->type, 'label' => trim($field->label),
                    'help_text' => trim($field->help) !== '' ? trim($field->help) : null,
                    'section_label' => trim($field->sectionLabel),
                    'applies_to' => isset(ModuleFieldDescriptor::APPLIES_TO[$kind]) ? $field->scopeFor($kind) : null,
                    'default_from' => $default !== null ? json_encode($default, JSON_THROW_ON_ERROR) : null,
                    'options_json' => json_encode($field->options, JSON_THROW_ON_ERROR),
                    'sort_order' => $field->sortOrder, 'active' => true,
                    'module_id' => $field->moduleId,
                ];
            }
        }
        return $rows;
    }

    /**
     * @param list<ModuleFieldDescriptor> $descriptors
     * @param list<array<string,mixed>> $existing every definition row of the workspace (all kinds)
     * @param list<string> $failedApps apps whose registration was partial
     * @return array{insert:list<array<string,mixed>>,update:list<array{id:int,values:array<string,mixed>}>,
     *     skipped:list<array{kind:string,key:string,app:string,reason:string}>}
     */
    public static function plan(array $descriptors, array $existing, bool $deactivate = true,
        array $failedApps = []): array {
        $wanted = self::wanted($descriptors);
        $registering = [];
        $skipped = [];
        foreach ($descriptors as $field) {
            $registering[$field->appId] = !in_array($field->appId, $failedApps, true);
            foreach ($field->entityKinds as $kind) {
                if ($wanted[$kind . ':' . $field->key]['owner_app'] !== $field->appId) {
                    $skipped[] = ['kind' => $kind, 'key' => $field->key, 'app' => $field->appId, 'reason' => 'key_taken'];
                }
            }
        }
        $byKey = [];
        $perKind = [];
        foreach ($existing as $row) {
            $byKey[$row['entity_kind'] . ':' . $row['field_key']] = $row;
            $perKind[$row['entity_kind']] = ($perKind[$row['entity_kind']] ?? 0) + 1;
        }
        $insert = [];
        $update = [];
        foreach ($wanted as $id => $row) {
            $current = $byKey[$id] ?? null;
            if ($current === null) {
                if (($perKind[$row['entity_kind']] ?? 0) >= self::MAX_PER_KIND) {
                    $skipped[] = ['kind' => $row['entity_kind'], 'key' => $row['field_key'],
                        'app' => $row['owner_app'], 'reason' => 'kind_limit'];
                    continue;
                }
                $perKind[$row['entity_kind']] = ($perKind[$row['entity_kind']] ?? 0) + 1;
                $insert[] = $row;
                continue;
            }
            if (($current['owner_app'] ?? null) !== $row['owner_app']) {
                $skipped[] = ['kind' => $row['entity_kind'], 'key' => $row['field_key'],
                    'app' => $row['owner_app'], 'reason' => 'key_taken'];
                continue;
            }
            if ($current['field_type'] !== $row['field_type']) {
                $skipped[] = ['kind' => $row['entity_kind'], 'key' => $row['field_key'],
                    'app' => $row['owner_app'], 'reason' => 'type_changed'];
                continue;
            }
            $changes = self::changes($current, $row);
            if ($changes !== []) {
                $update[] = ['id' => (int)$current['id'], 'values' => $changes];
            }
        }
        foreach ($deactivate ? $existing : [] as $row) {
            $owner = $row['owner_app'] ?? null;
            if ($owner !== null && ($registering[$owner] ?? false) && (bool)$row['active']
                && !isset($wanted[$row['entity_kind'] . ':' . $row['field_key']])) {
                $update[] = ['id' => (int)$row['id'], 'values' => ['active' => false]];
            }
        }
        return ['insert' => $insert, 'update' => $update, 'skipped' => $skipped];
    }

    /** @return array<string,mixed> the columns of $wanted that differ from the stored row */
    private static function changes(array $current, array $wanted): array {
        $changes = [];
        foreach (self::MUTABLE as $column) {
            $stored = $current[$column] ?? null;
            $same = match ($column) {
                'active' => (bool)$stored === $wanted[$column],
                'sort_order' => (int)$stored === $wanted[$column],
                'options_json' => (json_decode((string)($stored ?? '[]'), true) ?: []) === json_decode($wanted[$column], true),
                default => ($stored === null ? null : (string)$stored) === $wanted[$column],
            };
            if (!$same) {
                $changes[$column] = $wanted[$column];
            }
        }
        return $changes;
    }
}
