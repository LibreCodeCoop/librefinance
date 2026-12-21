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
        $this->crossEffects($entries, $local, $incompleteScopes, $resources);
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
        // The origin identity of a financial-effect record is its own record ID, exactly.
        if (isset($values['origin_id']) && $values['origin_id'] !== (string)$record['id']) {
            $reasons[] = 'field_invalid:origin_id';
        }
        if (isset($values['valid_from'], $values['valid_through'])
            && $values['valid_through'] < $values['valid_from']) {
            $reasons[] = 'field_invalid:valid_through';
        }
        // A withholding is deducted from the base; it can never be tax-inclusive (TaxCalculator).
        if (($values['tax_kind'] ?? null) === 'withholding' && ($values['inclusive'] ?? null) === true) {
            $reasons[] = 'field_invalid:inclusive';
        }
        // A positive verification mark without the order reference it vouches for is
        // contradictory; an explicit false vouches for nothing and stays qualified.
        if (($values['order_reference_verified'] ?? null) === true && !isset($values['order_reference'])) {
            $reasons[] = 'field_invalid:order_reference_verified';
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
            } elseif (!$this->amountOk($rows[$role]['minor'], $spec['signed'])
                || (($spec['positive'] ?? false) && $rows[$role]['minor'] === '0')) {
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
                if (!in_array($r['resource'], (array)$spec['resource'], true) || $r['type'] !== $spec['type'] || $target === $key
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
        // An attachment's subject type must name the resource of its subject reference.
        if (isset($values['subject_type'])) {
            $subject = $byRole['subject'][0]['resource'] ?? null;
            if (($values['subject_type'] === 'bill' ? 'bills' : 'invoices') !== $subject) {
                $reasons[] = 'field_invalid:subject_type';
            }
        }
        // Explicit group check: a source payment history row belongs to exactly one document.
        if ($layout['id'] === NeutralRecordLayout::HISTORICAL_PAYMENT_LAYOUT
            && count($byRole['bill'] ?? []) + count($byRole['invoice'] ?? []) !== 1) {
            $reasons[] = 'reference_group_invalid:document';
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

    /**
     * Cross-record facts of the financial-effect layouts. Nothing is inferred or
     * repaired: a record that cannot be paired, bounded or evidenced is
     * unqualified with an explicit reason and is never applied.
     *
     * @param array<string,array<string,mixed>> $entries
     * @param array<string,array<string,mixed>> $local
     */
    private function crossEffects(array $entries, array &$local, array $incompleteScopes = [],
        array $resources = []): void {
        $ok = static fn(string $k): bool => isset($local[$k]) && $local[$k]['layout'] !== null
            && $local[$k]['reasons'] === [];
        $target = function (string $k, string $role) use ($entries): ?string {
            foreach ($entries[$k]['record']['references'] as $r) {
                if ($r['role'] === $role) return $this->id($r);
            }
            return null;
        };
        $money = static function (string $k, string $role) use ($entries): ?array {
            foreach ($entries[$k]['record']['money'] as $m) {
                if ($m['role'] === $role) return $m;
            }
            return null;
        };
        $same = static fn(?array $a, ?array $b): bool => $a !== null && $b !== null
            && $a['minor'] === $b['minor'] && $a['currency'] === $b['currency'] && $a['scale'] === $b['scale'];
        $reject = [];
        $by = static function (string $resource) use ($entries, $ok): array {
            $keys = [];
            foreach ($entries as $k => $e) {
                if ($e['resource'] === $resource && $ok($k)) $keys[] = $k;
            }
            return $keys;
        };
        // Transfer legs: reciprocal, opposite, same date and amount, different accounts.
        foreach ($by('transfer_legs') as $k) {
            $b = $target($k, 'counterpart');
            if ($b === null || !isset($entries[$b]) || !$ok($b)) {
                $reject[$k][] = 'transfer_pair_unqualified';
                continue;
            }
            $va = $local[$k]['values'];
            $vb = $local[$b]['values'];
            if ($target($b, 'counterpart') !== $k || $va['direction'] === $vb['direction']
                || $va['date'] !== $vb['date'] || !$same($money($k, 'amount'), $money($b, 'amount'))
                || $target($k, 'account') === $target($b, 'account')) {
                $reject[$k][] = 'transfer_pair_conflict';
            }
        }
        // A posted journal backs one payment and one reconciliation only.
        $journals = [];
        // A source-only payment carries no destination journal: it is resolved or posted only
        // after confirmed apply, so only explicit destination journals can collide here.
        foreach ($by('payments') as $k) {
            if (($local[$k]['values']['posted_journal_id'] ?? null) !== null) {
                $journals[$entries[$k]['workspaceId'] . '/' . $local[$k]['values']['posted_journal_id']][] = $k;
            }
        }
        foreach ($journals as $keys) {
            if (count($keys) > 1) foreach ($keys as $k) $reject[$k][] = 'duplicate_posted_journal';
        }
        $payments = array_diff($by('payments'), array_keys($reject));
        // Payments that survive the duplicate-journal check, indexed once.
        $paymentSet = array_flip($payments);
        $perPayment = [];
        $settlements = $by('settlements');
        // Pass 1: only settlements whose payment, document and currency all qualify count
        // against a document balance; each document subtotal is computed once.
        $eligible = [];
        $docSum = [];
        foreach ($settlements as $k) {
            $p = $target($k, 'payment');
            $d = $target($k, 'document');
            $perPayment[(string)$p][] = $k;
            if ($p === null || !isset($paymentSet[$p])) {
                $reject[$k][] = 'payment_unqualified';
                continue;
            }
            if ($d === null || !isset($entries[$d]) || !$ok($d)) {
                $reject[$k][] = 'document_unqualified';
                continue;
            }
            $amount = $money($k, 'amount');
            $total = $money($d, 'total');
            if ($amount['currency'] !== $total['currency'] || $amount['scale'] !== $total['scale']
                || $amount['currency'] !== $money($p, 'amount')['currency']
                || $amount['scale'] !== $money($p, 'amount')['scale']) {
                $reject[$k][] = 'currency_mismatch_document';
                continue;
            }
            // The posted journal moves the payment amount; a settlement is that whole amount.
            // A conflicting row is excluded here so it never counts against its peers.
            if (!$same($amount, $money($p, 'amount'))) {
                $reject[$k][] = 'settlement_payment_amount_conflict';
                continue;
            }
            $eligible[$k] = [$p, $d];
        }
        // A payment backs one settlement: every settlement sharing a payment is rejected and
        // never counts against its document, so it cannot withhold a valid peer.
        foreach ($eligible as $k => [$p, $d]) {
            if (count($perPayment[$p]) > 1) continue;
            $docSum[$d] = ($docSum[$d] ?? 0) + (int)$money($k, 'amount')['minor'];
        }
        foreach ($eligible as $k => [$p, $d]) {
            $total = $money($d, 'total');
            if (count($perPayment[$p]) > 1) {
                $reject[$k][] = 'payment_multiple_settlements';
                continue;
            }
            $paid = $money($d, 'paid');
            if ($docSum[$d] > (int)$total['minor'] - (int)($paid['minor'] ?? '0')) $reject[$k][] = 'document_overapplied';
        }
        // Reconciliations: one per movement and per posted journal, evidenced by an equal amount.
        $perMovement = [];
        $perJournal = [];
        $perPaymentRec = [];
        $recs = $by('reconciliations');
        foreach ($recs as $k) {
            $perMovement[(string)$target($k, 'movement')][] = $k;
            if (($local[$k]['values']['posted_journal_id'] ?? null) !== null) {
                $perJournal[$entries[$k]['workspaceId'] . '/' . $local[$k]['values']['posted_journal_id']][] = $k;
            } elseif (($pp = $target($k, 'payment')) !== null) {
                // Source-only: the journal is created from the payment, so the payment is the key.
                $perPaymentRec[$entries[$k]['workspaceId'] . '/' . $pp][] = $k;
            }
        }
        foreach ($recs as $k) {
            $mv = $target($k, 'movement');
            if ($mv === null || !isset($entries[$mv]) || !$ok($mv)) {
                $reject[$k][] = 'movement_unqualified';
                continue;
            }
            if (!$same($money($k, 'amount'), $money($mv, 'amount'))) $reject[$k][] = 'reconciliation_amount_conflict';
            if (count($perMovement[$mv]) > 1) $reject[$k][] = 'duplicate_reconciliation';
            if (($local[$k]['values']['posted_journal_id'] ?? null) !== null
                && count($perJournal[$entries[$k]['workspaceId'] . '/' . $local[$k]['values']['posted_journal_id']]) > 1) {
                $reject[$k][] = 'duplicate_posted_journal';
            }
            $p = $target($k, 'payment');
            if ($p === null && ($local[$k]['values']['posted_journal_id'] ?? null) === null) {
                // Neither journal nor payment evidence: apply could never resolve the journal.
                $reject[$k][] = 'reconciliation_evidence_missing';
            }
            if ($p !== null && ($local[$k]['values']['posted_journal_id'] ?? null) === null
                && count($perPaymentRec[$entries[$k]['workspaceId'] . '/' . $p] ?? []) > 1) {
                $reject[$k][] = 'duplicate_payment_reconciliation';
            }
            if ($p !== null) {
                if (!isset($entries[$p]) || !isset($paymentSet[$p])
                    || ($local[$p]['values']['posted_journal_id'] ?? null) !== ($local[$k]['values']['posted_journal_id'] ?? null)
                    || $target($p, 'account') !== $target($mv, 'account')) {
                    $reject[$k][] = 'payment_journal_conflict';
                } elseif (($local[$k]['values']['posted_journal_id'] ?? null) === null
                    && (!$same($money($p, 'amount'), $money($mv, 'amount'))
                        || ($local[$mv]['values']['direction'] ?? null) !== 'out')) {
                    // The journal posted from the payment moves the payment amount outward;
                    // the movement must be exactly that outflow (amount, currency and scale).
                    $reject[$k][] = 'reconciliation_payment_amount_conflict';
                }
            }
        }
        // Aggregate and uniqueness facts need the whole collection: while a relevant
        // collection of the workspace is incomplete, qualification is deferred explicitly.
        // Incompleteness is tracked per resource: a settlement depends on settlements and
        // payments, a reconciliation on reconciliations and payments, a payment on both
        // payments and settlements. An unrelated incomplete collection never withholds it.
        $partial = [];
        $watched = ['settlements', 'payments', 'reconciliations', 'transfer_legs', 'movements', 'attachments'];
        foreach ($entries as $e) {
            foreach ($watched as $resource) {
                if (isset($incompleteScopes[$e['workspaceId'] . '/' . $resource])) {
                    $partial[$e['workspaceId']][$resource] = true;
                }
            }
        }
        foreach ($incompleteScopes as $scope => $_) {
            [$w, $r] = explode('/', (string)$scope, 2);
            if (in_array($r, $watched, true)) $partial[$w][$r] = true;
        }
        // A collection the source declares truncated (or otherwise not complete/empty) is
        // incomplete even when every declared chunk was delivered.
        foreach ($resources as $scope => $status) {
            [$w, $r] = explode('/', (string)$scope, 2);
            if (in_array($r, $watched, true) && !in_array($status, self::KNOWN, true)) {
                $partial[$w][$r] = true;
            }
        }
        if ($partial !== []) {
            $depends = [
                'settlements' => ['settlements', 'payments'],
                'payments' => ['payments', 'settlements'],
                'reconciliations' => ['reconciliations', 'payments', 'movements'],
                'transfer_legs' => ['transfer_legs'],
                'movements' => [],
                'attachments' => ['attachments'],
            ];
            foreach ($watched as $resource) {
                foreach ($by($resource) as $k) {
                    foreach ($depends[$resource] as $dep) {
                        if (isset($partial[$entries[$k]['workspaceId']][$dep])) {
                            $reject[$k][] = 'collection_incomplete';
                            break;
                        }
                    }
                }
            }
        }
        // Attachments: the same subject, role and content hash is one relationship; every
        // record that repeats it is rejected, so a duplicate is never silently collapsed.
        $relations = [];
        foreach ($by('attachments') as $k) {
            $v = $local[$k]['values'];
            $relations[implode("\0", [$target($k, 'subject'), $v['role'], $v['sha256']])][] = $k;
        }
        foreach ($relations as $keys) {
            if (count($keys) > 1) foreach ($keys as $k) $reject[$k][] = 'duplicate_attachment';
        }
        // A reconciliation is evaluated against the FINAL qualification of its payment: a
        // payment withheld above (for any reason) never leaves its reconciliation planned.
        foreach ($recs as $k) {
            $p = $target($k, 'payment');
            if ($p === null || !isset($reject[$p]) || in_array('payment_unqualified', $reject[$k] ?? [], true)
                || in_array('collection_incomplete', $reject[$k] ?? [], true)) {
                continue;
            }
            $reject[$k][] = in_array('collection_incomplete', $reject[$p], true)
                ? 'collection_incomplete' : 'payment_unqualified';
        }
        foreach ($reject as $k => $reasons) {
            foreach ($reasons as $reason) $local[$k]['reasons'][] = $reason;
            $local[$k]['values'] = [];
        }
    }

    /** @param array<string,mixed> $spec */
    private function fieldOk(mixed $v, array $spec): bool {
        switch ($spec['type']) {
            case 'text':
                $pattern = $spec['pattern'] ?? null;
                if ($pattern === 'exact_no_control') {
                    // Historical source number is evidence, not the native identifier.
                    // Preserve outer spaces, but reject empty/invisible/control-bearing text.
                    return is_string($v) && $v !== '' && preg_match('//u', $v) === 1
                        && mb_strlen($v) <= $spec['max']
                        && preg_match('/[\p{Cc}]/u', $v) === 0
                        && preg_match('/[^\p{Z}\p{C}]/u', $v) === 1;
                }
                if ($pattern === 'multiline_no_control') {
                    // Free-text document notes: exact source text over several lines. Tab and line feed are
                    // kept; any other control character (carriage return included) is rejected.
                    return is_string($v) && $v !== '' && preg_match('//u', $v) === 1
                        && mb_strlen($v) <= $spec['max']
                        && preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $v) === 0
                        && preg_match('/[^\p{Z}\p{C}]/u', $v) === 1;
                }
                if (!is_string($v) || $v === '' || $v !== trim($v) || mb_strlen($v) > $spec['max']) return false;
                if ($pattern === null) return true;
                if ($pattern === 'email') return filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
                if ($pattern === 'no_control') return preg_match('/[\x00-\x1F\x7F]/', $v) === 0;
                return preg_match($pattern, $v) === 1;
            case 'enum':
                return in_array($v, $spec['values'], true);
            case 'bool':
                return is_bool($v);
            case 'list':
                // Exact option strings: no trimming, no empty or duplicate entry.
                // An empty list equals an omitted one; native definition rules still reject
                // a select without options.
                if (!is_array($v) || !array_is_list($v) || count($v) > $spec['max']
                    || count(array_unique($v)) !== count($v)) return false;
                foreach ($v as $item) {
                    if (!is_string($item) || $item === '' || $item !== trim($item)
                        || mb_strlen($item) > $spec['item_max']) return false;
                }
                return true;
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
