<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use InvalidArgumentException;

/**
 * A field that a module app adds to core records (contract v1), registered
 * through RegisterModuleFieldsEvent. Core stores it as a custom field owned by
 * the app: users fill it in like any custom field, but cannot rename, change
 * or deactivate it, and it is listed only while the app is enabled for the
 * user (its values are kept when the app is disabled).
 *
 * - appId: the module app, `librefinance_[a-z][a-z0-9_]{2,40}`.
 * - key: `[a-z][a-z0-9_]{1,39}`, unique per app; stable across releases. A
 *   type never changes for a key: use a new key for another type.
 * - entityKinds: records that carry the field: company, contact, item,
 *   journal, invoice, bill, and the items of a document: invoice_line,
 *   bill_line.
 * - type: text, textarea, email, url, integer, number, date, boolean, select
 *   (with 1..15 options) or contact (the id of a contact of the workspace).
 * - label (1..100 characters), help (0..255, shown behind a "(?)") and
 *   sectionLabel (1..100, the heading of the module's fields, usually the
 *   module name): plain text, never HTML.
 * - appliesTo: per entity kind, where the field is offered. Only `journal`
 *   takes one: `any` (default), `outflow` (money leaves the bank accounts:
 *   not a transfer between own accounts, bank-side sum negative) or `inflow`.
 * - defaultFrom: `['entity' => 'contact', 'key' => <key>]` on an invoice or
 *   bill field: a new document takes the value of that field of the same app
 *   on the document's contact, unless the request gives the field.
 * - sortOrder: 0..9999, order inside the module's section.
 * - moduleId: the LibreFinance module whose identity reads and writes the
 *   values through FinanceApi (moduleFieldValues, setModuleFieldValues), with
 *   that module's capabilities; same pattern as appId, defaults to appId. An
 *   app that serves another module (a provider plugin) declares the fields
 *   but lets that module handle their values. The field still belongs to the
 *   declaring app: it is listed and locked only while that app is enabled.
 */
final readonly class ModuleFieldDescriptor {
    public const ENTITY_KINDS = ['company', 'contact', 'item', 'journal', 'invoice', 'bill',
        'invoice_line', 'bill_line'];
    public const TYPES = ['text', 'textarea', 'email', 'url', 'integer', 'number', 'date',
        'boolean', 'select', 'contact'];
    /** Entity kinds that take an appliesTo scope, with the accepted scopes. */
    public const APPLIES_TO = ['journal' => ['any', 'outflow', 'inflow']];
    /** Document kinds that may take their default from their contact. */
    public const DEFAULT_FROM_KINDS = ['invoice', 'bill'];
    public const APP_PATTERN = '/^librefinance_[a-z][a-z0-9_]{2,40}$/D';
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{1,39}$/D';

    /** @var list<string> */
    public array $entityKinds;
    /** The module that reads and writes the values through FinanceApi. */
    public string $moduleId;
    /** @var array<string,string> scope per entity kind */
    public array $appliesTo;

    /**
     * @param list<string> $entityKinds
     * @param list<string> $options
     * @param array<string,string> $appliesTo
     * @param array{entity:string,key:string}|null $defaultFrom
     */
    public function __construct(
        public string $appId,
        public string $key,
        array $entityKinds,
        public string $type,
        public string $label,
        public string $help = '',
        public string $sectionLabel = '',
        public array $options = [],
        array $appliesTo = [],
        public ?array $defaultFrom = null,
        public int $sortOrder = 0,
        ?string $moduleId = null,
    ) {
        if (!preg_match(self::APP_PATTERN, $appId)) {
            throw new InvalidArgumentException('Invalid module field app');
        }
        if ($moduleId !== null && !preg_match(self::APP_PATTERN, $moduleId)) {
            throw new InvalidArgumentException('Invalid module field module');
        }
        $this->moduleId = $moduleId ?? $appId;
        if (!preg_match(self::KEY_PATTERN, $key)) {
            throw new InvalidArgumentException('Invalid module field key');
        }
        $kinds = array_values(array_unique($entityKinds));
        if ($kinds === [] || array_diff($kinds, self::ENTITY_KINDS) !== []) {
            throw new InvalidArgumentException('Invalid module field entity kinds');
        }
        sort($kinds);
        $this->entityKinds = $kinds;
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Invalid module field type');
        }
        foreach ([$label, $sectionLabel] as $text) {
            if (trim($text) === '' || mb_strlen($text) > 100) {
                throw new InvalidArgumentException('Invalid module field label');
            }
        }
        if (mb_strlen($help) > 255) {
            throw new InvalidArgumentException('Invalid module field help');
        }
        if ($type === 'select') {
            if ($options === [] || count($options) > 15 || count(array_unique($options)) !== count($options)) {
                throw new InvalidArgumentException('Invalid module field options');
            }
            foreach ($options as $option) {
                if (!is_string($option) || trim($option) === '' || $option !== trim($option) || mb_strlen($option) > 80) {
                    throw new InvalidArgumentException('Invalid module field options');
                }
            }
        } elseif ($options !== []) {
            throw new InvalidArgumentException('Invalid module field options');
        }
        foreach ($appliesTo as $kind => $scope) {
            if (!in_array($kind, $kinds, true) || !in_array($scope, self::APPLIES_TO[$kind] ?? [], true)) {
                throw new InvalidArgumentException('Invalid module field scope');
            }
        }
        ksort($appliesTo);
        $this->appliesTo = $appliesTo;
        if ($defaultFrom !== null && (array_keys($defaultFrom) !== ['entity', 'key']
            || $defaultFrom['entity'] !== 'contact' || !is_string($defaultFrom['key'])
            || !preg_match(self::KEY_PATTERN, $defaultFrom['key'])
            || array_intersect($kinds, self::DEFAULT_FROM_KINDS) === [])) {
            throw new InvalidArgumentException('Invalid module field default');
        }
        if ($sortOrder < 0 || $sortOrder > 9999) {
            throw new InvalidArgumentException('Invalid module field order');
        }
    }

    /** The scope of the field on one entity kind ('any' where none applies). */
    public function scopeFor(string $entityKind): string {
        return $this->appliesTo[$entityKind] ?? 'any';
    }

    /** The contact field this field takes its default from on that kind, or null. */
    public function defaultFor(string $entityKind): ?array {
        return in_array($entityKind, self::DEFAULT_FROM_KINDS, true) ? $this->defaultFrom : null;
    }
}
