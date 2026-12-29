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
 * A key is also unique per module that handles the values (moduleId): another
 * app declaring the same key for the same module is refused, so FinanceApi
 * finds one field for a module and key.
 */
final class ModuleFieldDescriptors {
    public const MAX_FIELDS = 100;

    /** @var array<string, ModuleFieldDescriptor> keyed "appId:key" */
    private array $fields = [];
    /** @var array<string, string> declaring app keyed "moduleId:key" */
    private array $modules = [];

    /** @throws \InvalidArgumentException when another app has the key for the same module */
    public function add(ModuleFieldDescriptor $field): void {
        $id = $field->appId . ':' . $field->key;
        $moduleKey = $field->moduleId . ':' . $field->key;
        $declaredBy = $this->modules[$moduleKey] ?? $field->appId;
        if ($declaredBy !== $field->appId) {
            throw new \InvalidArgumentException(sprintf(
                'Module field "%s" of module %s is already declared by %s; %s cannot declare it too',
                $field->key, $field->moduleId, $declaredBy, $field->appId));
        }
        if (isset($this->fields[$id]) || count($this->fields) >= self::MAX_FIELDS) {
            return;
        }
        $this->fields[$id] = $field;
        $this->modules[$moduleKey] = $field->appId;
    }

    /** @return list<ModuleFieldDescriptor> sorted by app and key */
    public function all(): array {
        $fields = $this->fields;
        ksort($fields, SORT_STRING);
        return array_values($fields);
    }
}
