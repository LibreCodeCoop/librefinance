<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

/**
 * The module fields registered through RegisterModuleFieldsEvent: one per app
 * and key, at most MAX_FIELDS. A repeated app and key keeps the first one and
 * anything over the limit is ignored, so a broken module never blocks core.
 */
final class ModuleFieldDescriptors {
    public const MAX_FIELDS = 100;

    /** @var array<string, ModuleFieldDescriptor> keyed "appId:key" */
    private array $fields = [];

    public function add(ModuleFieldDescriptor $field): void {
        $id = $field->appId . ':' . $field->key;
        if (isset($this->fields[$id]) || count($this->fields) >= self::MAX_FIELDS) {
            return;
        }
        $this->fields[$id] = $field;
    }

    /** @return list<ModuleFieldDescriptor> sorted by app and key */
    public function all(): array {
        $fields = $this->fields;
        ksort($fields, SORT_STRING);
        return array_values($fields);
    }
}
