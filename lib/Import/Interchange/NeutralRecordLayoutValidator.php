<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Import\Interchange;

use DateTimeImmutable;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;

/**
 * Pure qualification of structurally verified neutral records against the
 * versioned NeutralRecordLayout definitions. A valid envelope never implies a
 * valid destination layout: a record that lacks a layout-required fact, names
 * the wrong currency, scale or reference, or sits in a resource without a layout
 * is reported as unqualified and is never converted. Nothing is inferred: not a
 * tax rule, quantity, discount, payment amount or status. No I/O, no mapping,
 * no apply authority. Output depends only on record content and identity, never
 * on how records are divided into chunks.
 */
final class NeutralRecordLayoutValidator {
    private const KNOWN = ['complete', 'empty'];

    /**
     * @param array<string,array<string,mixed>> $entries Verified records by
     *        "workspace/resource/id": workspaceId, resource, id, version, sha256,
     *        state and record (decoded assoc array of the verified record).
     * @param array<string,string> $resources Declared status by "workspace/resource".
     * @param array<string,bool> $incompleteScopes "workspace/resource" with undelivered chunks.
     * @return array{items:list<array<string,mixed>>,diagnostics:array<string,mixed>,qualified:int,unqualified:int}
     */
    public function qualify(array $entries, array $resources, array $incompleteScopes): array {
        ksort($entries, SORT_STRING);
        $local = [];
        $unresolved = [];
        $unsupported = [];
        foreach ($entries as $key => $e) {
            $layout = NeutralRecordLayout::forResource($e['resource']);
            if ($layout === null) {
                $scope = $e['workspaceId'] . '/' . $e['resource'];
                $unsupported[$scope] = ($unsupported[$scope] ?? 0) + 1;
                $local[$key] = ['layout' => null, 'reasons' => ['layout_unsupported_resource'], 'values' => []];
                continue;
            }
            $local[$key] = $this->local($key, $e, $layout, $entries, $resources, $incompleteScopes, $unresolved)
                + ['layout' => $layout['id']];
        }
        // Cross-record facts: line currency against the parent document, documents against their lines.
        // Purchase bills and sales invoices share one contract: [lines resource, parent resource, parent role].
        foreach ([['bill_lines', 'bills', 'bill'], ['invoice_lines', 'invoices', 'invoice']] as [$lineRes, $docRes, $docRole]) {
            $lines = [];
            foreach ($entries as $key => $e) {
                if ($e['resource'] !== $lineRes || $local[$key]['layout'] === null) continue;
                foreach ($e['record']['references'] as $r) {
                    if ($r['role'] === $docRole && $r['resource'] === $docRes && isset($entries[$this->id($r)])) {
                        $bill = $this->id($r);
                        $lines[$bill][] = $key;
                        if (isset($entries[$bill]['record']['money'][0])
                            && isset($e['record']['money'][0])
                            && ($entries[$bill]['record']['money'][0]['currency'] !== $e['record']['money'][0]['currency']
                                || $entries[$bill]['record']['money'][0]['scale'] !== $e['record']['money'][0]['scale'])) {
                            $local[$key]['reasons'][] = 'currency_mismatch_parent';
                            $local[$key]['values'] = [];
                        }
                    }
                }
            }
            foreach ($entries as $key => $e) {
                if ($e['resource'] !== $docRes || $local[$key]['layout'] === null) continue;
                $scope = $e['workspaceId'] . '/' . $lineRes;
                $mine = $lines[$key] ?? [];
                if (!in_array($resources[$scope] ?? null, self::KNOWN, true) || isset($incompleteScopes[$scope])) {
                    $local[$key]['reasons'][] = 'lines_unavailable';
                } elseif ($mine === []) {
                    $local[$key]['reasons'][] = 'lines_missing';
                } elseif (count($mine) > NeutralRecordLayout::MAX_BILL_LINES) {
                    $local[$key]['reasons'][] = 'lines_exceed_limit';
                } else {
                    foreach ($mine as $lineKey) {
                        if ($local[$lineKey]['reasons'] !== []) {
                            $local[$key]['reasons'][] = 'line_unqualified';
                            break;
                        }
                    }
                }
                if ($local[$key]['reasons'] === []) $local[$key]['values']['lineCount'] = count($mine);
            }
        }
        $items = [];
        $qualified = 0;
        foreach ($entries as $key => $e) {
            $reasons = array_values(array_unique($local[$key]['reasons']));
            sort($reasons, SORT_STRING);
            $ok = $reasons === [];
            $qualified += $ok ? 1 : 0;
            $items[] = ['key' => $key, 'workspaceId' => $e['workspaceId'], 'resource' => $e['resource'],
                'id' => $e['id'], 'version' => $e['version'], 'sha256' => $e['sha256'],
                'layout' => $local[$key]['layout'], 'qualified' => $ok, 'reasons' => $reasons,
                'values' => $ok ? $local[$key]['values'] : null];
        }
        $unavailable = [];
        foreach ($resources as $scope => $status) {
            [$w, $r] = explode('/', $scope, 2);
            if (!in_array($status, self::KNOWN, true)) {
                $unavailable[$scope] = ['workspaceId' => $w, 'resource' => $r, 'status' => $status];
            } elseif (isset($incompleteScopes[$scope])) {
                $unavailable[$scope] = ['workspaceId' => $w, 'resource' => $r, 'status' => 'chunks_missing'];
            }
        }
        ksort($unavailable, SORT_STRING);
        ksort($unsupported, SORT_STRING);
        usort($unresolved, static fn(array $a, array $b): int => strcmp(
            $a['key'] . "\0" . $a['role'] . "\0" . $a['target'], $b['key'] . "\0" . $b['role'] . "\0" . $b['target']));
        $unsupportedList = [];
        foreach ($unsupported as $scope => $count) {
            [$w, $r] = explode('/', $scope, 2);
            $unsupportedList[] = ['workspaceId' => $w, 'resource' => $r, 'records' => $count];
        }
        return [
            'items' => $items,
            'diagnostics' => [
                'unavailableCollections' => array_values($unavailable),
                'unresolvedRelations' => $unresolved,
                'unsupportedLayouts' => $unsupportedList,
            ],
            'qualified' => $qualified, 'unqualified' => count($items) - $qualified,
        ];
    }

    /**
     * @param array<string,mixed> $e
     * @param array<string,mixed> $layout
     * @param array<string,array<string,mixed>> $entries
     * @param array<string,string> $resources
     * @param array<string,bool> $incomplete
     * @param list<array<string,string>> $unresolved
     * @return array{reasons:list<string>,values:array<string,mixed>}
     */
    private function local(string $key, array $e, array $layout, array $entries, array $resources,
        array $incomplete, array &$unresolved): array {
        $record = $e['record'];
        $fields = is_array($record['fields']) ? $record['fields'] : [];
        if (!array_key_exists(NeutralRecordLayout::FIELD_LAYOUT, $fields)) {
            return ['reasons' => ['layout_missing'], 'values' => []];
        }
        if ($fields[NeutralRecordLayout::FIELD_LAYOUT] !== $layout['id']) {
            return ['reasons' => ['layout_version_unsupported'], 'values' => []];
        }
        if (($record['kind'] ?? null) !== $layout['kind']) {
            return ['reasons' => ['kind_mismatch'], 'values' => []];
        }
        $reasons = [];
        $values = ['state' => $record['state']];
        if (!in_array($record['state'], $layout['states'], true)) $reasons[] = 'state_unsupported';
        // The normalized importer accepts source identifiers of at most 80 characters.
        if (strlen((string)$record['id']) > NeutralRecordLayout::MAX_SOURCE_ID) $reasons[] = 'field_invalid:id';
        foreach ($layout['fields'] as $name => $spec) {
            if (!array_key_exists($name, $fields) || $fields[$name] === null) {
                if ($spec['required']) $reasons[] = 'field_missing:' . $name;
                continue;
            }
            if (!$this->fieldOk($fields[$name], $spec)) {
                $reasons[] = 'field_invalid:' . $name;
                continue;
            }
            $values[$name] = $fields[$name];
        }
        if (isset($values['valid_from'], $values['valid_through'])
            && $values['valid_through'] < $values['valid_from']) {
            $reasons[] = 'field_invalid:valid_through';
        }
        // A withholding is deducted from the base; it can never be tax-inclusive (TaxCalculator).
        if (($values['tax_kind'] ?? null) === 'withholding' && ($values['inclusive'] ?? null) === true) {
            $reasons[] = 'field_invalid:inclusive';
        }
        // Money: exact minor units, one currency and scale per record.
        $rows = [];
        foreach ($record['money'] as $m) $rows[$m['role']] = $m;
        foreach ($rows as $role => $m) {
            if (!isset($layout['money'][$role])) $reasons[] = 'money_role_unsupported';
        }
        foreach ($layout['money'] as $role => $spec) {
            if (!isset($rows[$role])) {
                if ($spec['required']) $reasons[] = 'money_missing:' . $role;
            } elseif (!$this->amountOk($rows[$role]['minor'], $spec['signed'])) {
                $reasons[] = 'money_invalid:' . $role;
            }
        }
        if ($rows !== []) {
            $currencies = array_unique(array_column($rows, 'currency'));
            $scales = array_unique(array_column($rows, 'scale'));
            if (count($currencies) !== 1 || count($scales) !== 1) {
                $reasons[] = 'currency_inconsistent';
            } else {
                $scale = (int)reset($scales);
                $precision = CurrencyMetadata::readMetadata((string)reset($currencies))['currencyPrecision'];
                if ($scale > NeutralRecordLayout::MAX_SCALE || $precision === null) {
                    $reasons[] = 'currency_scale_unverified';
                } elseif ($precision !== $scale) {
                    $reasons[] = 'currency_scale_mismatch';
                }
            }
            ksort($rows, SORT_STRING);
            $values['money'] = array_values(array_map(static fn(array $m): array => [
                'role' => $m['role'], 'minor' => $m['minor'], 'currency' => $m['currency'], 'scale' => $m['scale'],
            ], $rows));
        }
        // References: exact role, target resource, type and cardinality.
        $byRole = [];
        foreach ($record['references'] as $r) $byRole[$r['role']][] = $r;
        foreach (array_keys($byRole) as $role) {
            if (!isset($layout['references'][$role])) $reasons[] = 'reference_role_unsupported';
        }
        $refs = [];
        foreach ($layout['references'] as $role => $spec) {
            $list = $byRole[$role] ?? [];
            if (count($list) < $spec['min']) $reasons[] = 'reference_missing:' . $role;
            if (count($list) > $spec['max']) $reasons[] = 'reference_excess:' . $role;
            foreach ($list as $r) {
                $target = $this->id($r);
                if ($r['resource'] !== $spec['resource'] || $r['type'] !== $spec['type'] || $target === $key
                    || strlen((string)$r['id']) > NeutralRecordLayout::MAX_SOURCE_ID) {
                    $reasons[] = 'reference_invalid:' . $role;
                    continue;
                }
                $refs[] = ['role' => $role, 'resource' => $r['resource'], 'id' => $r['id']];
                if (isset($entries[$target])) continue;
                $scope = $r['workspaceId'] . '/' . $r['resource'];
                $present = in_array($resources[$scope] ?? null, self::KNOWN, true) && !isset($incomplete[$scope]);
                $reasons[] = ($present ? 'reference_unresolved:' : 'relation_unavailable:') . $role;
                $unresolved[] = ['key' => $key, 'role' => $role, 'target' => $target,
                    'reason' => $present ? 'target_absent' : 'target_unavailable'];
            }
        }
        if ($refs !== []) {
            usort($refs, static fn(array $a, array $b): int => strcmp($a['role'] . "\0" . $a['id'], $b['role'] . "\0" . $b['id']));
            $values['references'] = $refs;
        }
        if (isset($values['tax_evidence'])) {
            $taxRules = count($byRole['tax_rule'] ?? []);
            $recorded = isset($values['recorded_withholdings']);
            if (($values['tax_evidence'] === 'none' && $taxRules > 0)
                || ($values['tax_evidence'] === 'rules' && $taxRules === 0)
                || ($values['tax_evidence'] === 'recorded_withholding' && ($taxRules > 0 || !$recorded))
                || ($values['tax_evidence'] !== 'recorded_withholding' && $recorded)) {
                $reasons[] = 'tax_evidence_conflict';
            }
        }
        return ['reasons' => $reasons, 'values' => $values];
    }

    /** @param array<string,mixed> $spec */
    private function fieldOk(mixed $v, array $spec): bool {
        switch ($spec['type']) {
            case 'text':
                if (!is_string($v) || $v === '' || $v !== trim($v) || mb_strlen($v) > $spec['max']) return false;
                $pattern = $spec['pattern'] ?? null;
                if ($pattern === null) return true;
                if ($pattern === 'email') return filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
                if ($pattern === 'no_control') return preg_match('/[\x00-\x1F\x7F]/', $v) === 0;
                return preg_match($pattern, $v) === 1;
            case 'enum':
                return in_array($v, $spec['values'], true);
            case 'bool':
                return is_bool($v);
            case 'int':
                return is_int($v) && $v >= $spec['min'] && $v <= $spec['max'];
            case 'date':
                $d = is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) === 1
                    ? DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;
                return $d !== false && $d->format('Y-m-d') === $v;
            case 'recorded_withholdings':
                if (!is_array($v)) return false;
                try {
                    \OCA\LibreFinance\Domain\Invoicing\TaxCalculator::validateRecordedWithholdings($v);
                    return true;
                } catch (\DomainException) {
                    return false;
                }
            case 'decimal':
                return is_string($v) && preg_match('/^-?\d{1,12}(?:\.\d{1,8})?$/D', $v) === 1
                    && preg_match('/[1-9]/', $v) === 1;
        }
        return false;
    }

    private function amountOk(mixed $minor, bool $signed): bool {
        if (!is_string($minor) || preg_match('/^(?:0|-?[1-9][0-9]{0,12})$/D', $minor) !== 1) return false;
        if (!$signed && $minor[0] === '-') return false;
        return abs((int)$minor) <= NeutralRecordLayout::MAX_AMOUNT;
    }

    /** @param array<string,mixed> $r */
    private function id(array $r): string {
        return $r['workspaceId'] . '/' . $r['resource'] . '/' . $r['id'];
    }
}
