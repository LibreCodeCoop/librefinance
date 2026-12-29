<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

/**
 * The module fields registered through RegisterModuleFieldsEvent: one per app
 * and key, at most MAX_FIELDS. A key is also unique per module that handles the
 * values (moduleId), so FinanceApi finds one field for a module and key. A
 * repeated app and key keeps the first one, another app declaring a key of the
 * same module is refused and anything over the limit is ignored: each is kept
 * as an error of the app (errors()), so a broken module never blocks core.
 */
final class ModuleFieldDescriptors {
    public const MAX_FIELDS = 100;

    /** @var array<string, ModuleFieldDescriptor> keyed "appId:key" */
    private array $fields = [];
    /** @var array<string, string> declaring app keyed "moduleId:key" */
    private array $modules = [];
    /** @var array<string, list<string>> refused descriptors, by app */
    private array $errors = [];

    public function add(ModuleFieldDescriptor $field): void {
        $id = $field->appId . ':' . $field->key;
        $moduleKey = $field->moduleId . ':' . $field->key;
        $declaredBy = $this->modules[$moduleKey] ?? $field->appId;
        $error = match (true) {
            $declaredBy !== $field->appId => sprintf('Module field "%s" of module %s is already declared by %s',
                $field->key, $field->moduleId, $declaredBy),
            isset($this->fields[$id]) => sprintf('Module field "%s" is declared twice', $field->key),
            count($this->fields) >= self::MAX_FIELDS => sprintf('Module field "%s" is over the limit of %d fields',
                $field->key, self::MAX_FIELDS),
            default => null,
        };
        if ($error !== null) {
            $this->errors[$field->appId][] = $error;
            return;
        }
        $this->fields[$id] = $field;
        $this->modules[$moduleKey] = $field->appId;
    }

    /** @return array<string, list<string>> the refused descriptors, by app */
    public function errors(): array {
        return $this->errors;
    }

    /** @return list<ModuleFieldDescriptor> sorted by app and key */
    public function all(): array {
        $fields = $this->fields;
        ksort($fields, SORT_STRING);
        return array_values($fields);
    }
}
