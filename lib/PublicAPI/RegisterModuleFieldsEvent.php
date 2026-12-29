<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use OCP\EventDispatcher\Event;

/**
 * Dispatched by core when it needs the fields that module apps add to core
 * records (contacts, documents and their items, movements...). A listener
 * registers one ModuleFieldDescriptor (see its docblock) per field it owns.
 *
 * Core keeps the definitions as custom fields owned by the app in every
 * workspace, so a module never adds a column or a screen of its own for a
 * value that belongs to a core record. The rules are ModuleFieldDescriptors'.
 * Values are read and written through FinanceApi::moduleFieldValues() and
 * FinanceApi::setModuleFieldValues(). See docs/MODULES.md, "Module fields".
 */
final class RegisterModuleFieldsEvent extends Event {
    private ModuleFieldDescriptors $fields;

    public function __construct() {
        parent::__construct();
        $this->fields = new ModuleFieldDescriptors();
    }

    public function register(ModuleFieldDescriptor $field): void {
        $this->fields->add($field);
    }

    /** @return list<ModuleFieldDescriptor> */
    public function fields(): array {
        return $this->fields->all();
    }

    /** @return array<string, list<string>> descriptors refused (a key taken, the limit), by app */
    public function errors(): array {
        return $this->fields->errors();
    }
}
