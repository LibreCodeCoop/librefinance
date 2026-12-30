<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Read-only audit of inconsistencies between authoritative records.
 *
 * Never writes, repairs or hides anything. Each check is `checked` (it ran over
 * complete evidence), `unverified` (evidence was truncated, overflowed, has an
 * unknown currency scale or the caller may not read every entity type the check
 * reports on) or `unsupported` (the repository defines no authoritative source
 * or accounting policy). Only `checked` with no finding means no finding.
 *
 * Findings carry a stable code, severity, evidence (record ids and exact decimal
 * strings) and a drill-down reference. Findings whose primary entity the caller
 * cannot read are omitted and the whole check becomes `unverified` with reason
 * `permission_restricted`, so neither a count nor an id leaks existence.
 * The fingerprint is computed from the caller-visible result, so a hidden
 * record never changes it, and a changed visible result yields 409.
 */
final class AuditInconsistenciesService {
    private const MODULE = 'librefinance_reports';
    private const INVOICING = 'librefinance_invoicing';
    private const OBLIGATIONS = 'librefinance_obligations';
    private const BANKING = 'librefinance_banking';
    private const CAP = 5000;
    public const MAX_FINDINGS = 500;

    public const CHECKS = ['categories', 'documents', 'settlements', 'fiscal_periods',
        'fiscal_tax_postings', 'bank_lines', 'bank_statement_balance', 'member_capital', 'annual_reserve'];

    /** Reasons for checks without an authoritative source or accounting policy. */
    public const UNSUPPORTED = [
        'fiscal_tax_postings' => 'no_tax_posting_policy',
        'bank_statement_balance' => 'no_persisted_statement_balance',
        'member_capital' => 'no_member_capital_source',
        'annual_reserve' => 'no_annual_reserve_source',
    ];

    private const CHECK_SECTIONS = [
        'categories' => ['categories', 'accounts', 'journalCategories'],
        'documents' => ['invoices', 'invoiceLines', 'allocations', 'allocationJournals', 'claims',
            'orphanClaims', 'obligations', 'bankLines', 'unbalanced', 'foreignPostings', 'orphanPostings', 'emptyJournals'],
        'settlements' => ['invoices', 'allocations', 'obligations', 'settlements', 'settlementJournals', 'claims',
            'invoiceLinks', 'billOrigins'],
        'fiscal_periods' => ['periods', 'lateJournals'],
        'bank_lines' => ['bankLines', 'bankMatches', 'claims'],
    ];

    /** Entity types whose findings a check can report. */
    private const CHECK_TYPES = [
        'categories' => ['category', 'journal'],
        'documents' => ['invoice', 'journal', 'obligation', 'bank_transaction'],
        'settlements' => ['invoice', 'obligation'],
        'fiscal_periods' => ['fiscal_period', 'journal'],
        'bank_lines' => ['bank_transaction'],
    ];

    /** Entity type => [module, capability] required for a drill-down. */
    private const READ = [
        'category' => [self::MODULE, 'categories.read'],
        'journal' => [self::MODULE, 'ledger.read'],
        'fiscal_period' => [self::MODULE, 'ledger.read'],
        'invoice' => [self::INVOICING, 'invoice.read'],
        'obligation' => [self::OBLIGATIONS, 'obligations.read'],
        'bank_transaction' => [self::BANKING, 'bank.read'],
    ];

    /** Findings whose journal id is evidence of a missing row, so no journal can be opened. */
    private const ORPHAN_JOURNAL_CODES = ['claim_journal_missing', 'posting_journal_missing'];

    /** Journals the general ledger detail rejects (ledger_currency_mismatch), so no detail can be opened. */

    private const SEVERITY = ['error' => 0, 'warning' => 1, 'info' => 2];

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private LedgerQueryBudget $budget) {}

    /**
     * @param string $snapshot Fingerprint of a previous result, empty for none.
     * @return array<string,mixed>
     */
    public function report(int $spaceId, string $snapshot = ''): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.read');
        if ($snapshot !== '' && preg_match('/^[0-9a-f]{64}$/D', $snapshot) !== 1) {
            throw new DomainException('invalid_cursor');
        }
        return self::wire($this->budget->run($spaceId, fn(): array => $this->read($spaceId, $snapshot)));
    }

    /**
     * Output boundary: an empty amounts map must encode as a JSON object, not a list.
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    public static function wire(array $result): array {
        foreach ($result['findings'] as $k => $finding) {
            if ($finding['evidence']['amounts'] === []) {
                $result['findings'][$k]['evidence']['amounts'] = new \stdClass();
            }
        }
        return $result;
    }

    /** @return array<string,mixed> */
    private function read(int $spaceId, string $snapshot): array {
        $scope = $this->finance->ledgerControlScope($spaceId, self::MODULE);
        $readable = [];
        foreach (array_keys(self::READ) as $type) {
            $readable[$type] = $this->canRead($spaceId, $type);
        }
        $first = self::build($scope['currency'], $scope['currencyPrecision'],
            $this->facts($spaceId, $scope['currency'], $readable), $readable, $spaceId);
        if ($snapshot !== '' && !hash_equals($first['fingerprint'], $snapshot)) {
            throw new DomainException('ledger_report_changed');
        }
        // Authoritative records changing between the two reads mean a mixed version.
        $second = self::build($scope['currency'], $scope['currencyPrecision'],
            $this->facts($spaceId, $scope['currency'], $readable), $readable, $spaceId);
        if ($second['fingerprint'] !== $first['fingerprint']) {
            throw new DomainException('ledger_report_changed');
        }
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.read');
        // A domain disabled or revoked during the read would leave findings a fresh request omits.
        $after = [];
        foreach (array_keys(self::READ) as $type) {
            $after[$type] = $this->canRead($spaceId, $type);
        }
        if ($after !== $readable) {
            throw new DomainException('ledger_report_changed');
        }
        return $first;
    }

    private function canRead(int $spaceId, string $type): bool {
        [$module, $capability] = self::READ[$type];
        try {
            $this->finance->requireModuleCapability($spaceId, $module, $capability);
            return true;
        } catch (DomainException $e) {
            if (in_array($e->getMessage(), ['permission_denied', 'module_disabled', 'module_not_found'], true)) {
                return false;
            }
            throw $e;
        }
    }

    // ---- pure evaluation (database free, unit tested) ------------------------------------

    /**
     * @param array<string,mixed> $facts Section name => list of rows; '_unavailable' => section => reason.
     * @param array<string,bool> $readable Entity type => the caller may read it.
     * @return array<string,mixed>
     */
    public static function build(string $currency, ?int $scale, array $facts, array $readable, int $spaceId = 0): array {
        $unavailable = $facts['_unavailable'] ?? [];
        $overflow = [];
        $all = [
            'categories' => self::categories($facts, $scale),
            'documents' => self::documents($facts, $scale, $readable),
            'settlements' => self::settlements($facts, $scale, $overflow, $readable),
            'fiscal_periods' => self::fiscal($facts, $scale),
            'bank_lines' => self::bank($facts, $scale, $overflow),
        ];
        $journalGone = [];
        // Mixed-currency journals are an authoritative fact: every finding about them loses the
        // drill-down, even when it comes from an independently capped scan (e.g. journalCategories).
        // Journals beyond a truncated foreignPostings scan cannot be ruled out; the check is then
        // unverified (scope_too_large) and their drill-down is kept, the detail endpoint refusing safely.
        // The detail endpoint only reads postings whose account exists in the space: a foreign
        // posting on a missing account does not make the detail unreadable (readable defaults to true).
        foreach (array_merge($facts['foreignPostings'] ?? [], $facts['foreignAmong'] ?? []) as $j) {
            if (($j['readable'] ?? 1) === 0 || ($j['readable'] ?? 1) === '0') {
                continue;
            }
            $journalGone[(int)$j['journal_id']] = 'ledger_currency_mismatch';
        }
        foreach ($all as $list) {
            foreach ($list as $f) {
                if ($f['entity']['type'] !== 'journal') {
                    continue;
                }
                if (in_array($f['code'], self::ORPHAN_JOURNAL_CODES, true)) {
                    $journalGone[$f['entity']['id']] = 'journal_not_found';
                }
            }
        }
        $checks = [];
        $findings = [];
        foreach (self::CHECKS as $check) {
            if (isset(self::UNSUPPORTED[$check])) {
                $checks[] = ['check' => $check, 'status' => 'unsupported', 'reason' => self::UNSUPPORTED[$check]];
                continue;
            }
            $reason = null;
            foreach (self::CHECK_TYPES[$check] as $type) {
                if (!($readable[$type] ?? false)) {
                    $reason = 'permission_restricted';
                }
            }
            if ($reason === null && $scale === null) {
                $reason = 'unknown_currency_precision';
            }
            if ($reason === null && isset($overflow[$check])) {
                $reason = 'money_overflow';
            }
            if ($reason === null) {
                foreach (self::CHECK_SECTIONS[$check] as $section) {
                    // Hidden domains must not influence a visible check or the fingerprint.
                    if ($check === 'documents' && (
                        ($section === 'obligations' && !($readable['obligation'] ?? false))
                        || ($section === 'bankLines' && !($readable['bank_transaction'] ?? false)))) {
                        continue;
                    }
                    if (isset($unavailable[$section])) {
                        $reason = (string)$unavailable[$section];
                        break;
                    }
                }
            }
            if ($reason === null && isset($overflow['dangling:' . $check])) {
                $reason = 'dangling_invoice_link';
            }
            if ($reason === null && $check === 'documents') {
                // A claim of an owner module without a known target mapping cannot be evaluated.
                $mapped = [self::INVOICING, self::OBLIGATIONS, self::BANKING];
                foreach ($facts['claims'] ?? [] as $claim) {
                    if (!in_array($claim['module_id'] ?? '', $mapped, true)) {
                        $reason = 'claim_owner_unsupported';
                        break;
                    }
                }
            }
            $checks[] = ['check' => $check, 'status' => $reason === null ? 'checked' : 'unverified', 'reason' => $reason];
            foreach ($all[$check] as $finding) {
                if (!($readable[$finding['entity']['type']] ?? false)) {
                    continue;
                }
                $finding['evidence']['records'] = array_values(array_filter($finding['evidence']['records'],
                    static fn(array $r): bool => $readable[$r['type']] ?? false));
                $finding['drilldown'] = ['type' => $finding['entity']['type'], 'id' => $finding['entity']['id'],
                    'capability' => self::READ[$finding['entity']['type']][1]];
                if ($finding['entity']['type'] === 'journal' && isset($journalGone[$finding['entity']['id']])) {
                    // The journal row is missing, or the ledger refuses to read it (mixed currencies):
                    // decided per journal, whatever the finding code. Keep the id as evidence, offer no drill-down.
                    $finding['drilldown']['available'] = false;
                    $finding['drilldown']['reason'] = $journalGone[$finding['entity']['id']];
                }
                $findings[] = $finding;
            }
        }
        usort($findings, static function (array $a, array $b): int {
            return [array_search($a['check'], self::CHECKS, true), self::SEVERITY[$a['severity']], $a['code'],
                $a['entity']['type'], $a['entity']['id']]
                <=> [array_search($b['check'], self::CHECKS, true), self::SEVERITY[$b['severity']], $b['code'],
                $b['entity']['type'], $b['entity']['id']];
        });
        $truncated = count($findings) > self::MAX_FINDINGS;
        // The summary covers every finding before the response cap, so dropped errors stay visible.
        $summary = ['error' => 0, 'warning' => 0, 'info' => 0];
        foreach ($findings as $finding) {
            ++$summary[$finding['severity']];
        }
        $kept = array_slice($findings, 0, self::MAX_FINDINGS);
        $omitted = [];
        foreach (array_slice($findings, self::MAX_FINDINGS) as $finding) {
            $omitted[$finding['check']] = ($omitted[$finding['check']] ?? 0) + 1;
        }
        $findings = $kept;
        foreach ($checks as $i => $entry) {
            $checks[$i]['omitted'] = $omitted[$entry['check']] ?? 0;
        }
        $core = ['basis' => 'authoritative_records', 'currency' => $currency, 'currencyPrecision' => $scale,
            'checks' => $checks, 'summary' => $summary, 'findingsTruncated' => $truncated, 'findings' => $findings,
            'ledger' => self::ledgerState($facts)];
        // The workspace id is hashed only, never returned: a snapshot binds to one workspace.
        $core['fingerprint'] = hash('sha256', json_encode(['version' => 1, 'space' => $spaceId] + $core, JSON_THROW_ON_ERROR));
        return $core;
    }

    /** Visible-safe summary of the ledger identity: a changed posted ledger changes the fingerprint. */
    private static function ledgerState(array $facts): array {
        return ['postedPostings' => (string)($facts['ledgerState'][0]['n'] ?? '0'),
            'maxPostingId' => (string)($facts['ledgerState'][0]['max_id'] ?? '0')];
    }

    /** Exact decimal string of a minor-unit amount; null without a known scale. */
    public static function decimal(int|string|null $minor, ?int $scale): ?string {
        if ($minor === null || $scale === null) {
            return null;
        }
        $text = (string)$minor;
        if (preg_match('/^(-?)(0|[1-9][0-9]*)$/D', $text, $m) !== 1) {
            return null;
        }
        $digits = str_pad($m[2], $scale + 1, '0', STR_PAD_LEFT);
        $whole = $scale === 0 ? $digits : substr($digits, 0, -$scale);
        $out = $scale === 0 ? $whole : $whole . '.' . substr($digits, -$scale);
        return ($m[1] === '-' && trim($out, '0.') !== '' ? '-' : '') . $out;
    }

    /** @return array<string,mixed> */
    private static function finding(string $check, string $code, string $severity, string $type, int $id,
        array $amounts = [], array $records = [], ?int $scale = null): array {
        $evidence = [];
        foreach ($amounts as $name => $minor) {
            $evidence[$name] = self::decimal($minor, $scale);
        }
        ksort($evidence);
        $related = [];
        foreach ($records as $record) {
            $related[] = ['type' => $record[0], 'id' => (int)$record[1]];
        }
        return ['code' => $code, 'check' => $check, 'severity' => $severity,
            'entity' => ['type' => $type, 'id' => $id], 'evidence' => ['amounts' => $evidence, 'records' => $related]];
    }

    private static function add(int $a, int $b): ?int {
        $sum = $a + $b;
        return is_int($sum) ? $sum : null;
    }

    private static function same(mixed $a, mixed $b): bool {
        return (string)$a === (string)$b;
    }

    /** @return list<array<string,mixed>> */
    private static function categories(array $facts, ?int $scale): array {
        $out = [];
        $byId = [];
        foreach ($facts['categories'] ?? [] as $c) {
            $byId[(int)$c['id']] = $c;
        }
        $accounts = [];
        foreach ($facts['accounts'] ?? [] as $a) {
            $accounts[(int)$a['id']] = true;
        }
        foreach ($byId as $id => $c) {
            $parent = $c['parent_id'] === null ? null : (int)$c['parent_id'];
            if ($parent !== null && !isset($byId[$parent])) {
                // A truncated category set cannot prove the parent is absent.
                if (!isset(($facts['_unavailable'] ?? [])['categories'])) {
                    $out[] = self::finding('categories', 'category_parent_missing', 'error', 'category', $id, [], [], $scale);
                }
            } elseif ($parent !== null) {
                $seen = [$id => true];
                for ($cursor = $parent; $cursor !== null && isset($byId[$cursor]); ) {
                    if (isset($seen[$cursor])) {
                        $out[] = self::finding('categories', 'category_parent_cycle', 'error', 'category', $id, [], [], $scale);
                        break;
                    }
                    $seen[$cursor] = true;
                    $cursor = $byId[$cursor]['parent_id'] === null ? null : (int)$byId[$cursor]['parent_id'];
                }
            }
            $account = $c['account_id'] === null ? null : (int)$c['account_id'];
            if ($account !== null && !isset($accounts[$account])
                && !isset(($facts['_unavailable'] ?? [])['accounts'])) {
                $out[] = self::finding('categories', 'category_account_missing', 'error', 'category', $id, [], [], $scale);
            }
        }
        foreach ($facts['journalCategories'] ?? [] as $row) {
            $missing = $row['category_row'] === null;
            $out[] = self::finding('categories', $missing ? 'journal_category_missing' : 'journal_category_inactive',
                $missing ? 'error' : 'warning', 'journal', (int)$row['id'], [],
                $missing ? [] : [['category', (int)$row['category_id']]], $scale);
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private static function documents(array $facts, ?int $scale, array $readable = []): array {
        $out = [];
        $lines = [];
        foreach ($facts['invoiceLines'] ?? [] as $l) {
            $lines[(int)$l['invoice_id']] = $l;
        }
        $invoices = [];
        foreach ($facts['invoices'] ?? [] as $i) {
            $id = (int)$i['id'];
            $invoices[$id] = $i;
            $l = $lines[$id] ?? null;
            if ($l === null) {
                if ($i['status'] !== 'draft' && !isset(($facts['_unavailable'] ?? [])['invoiceLines'])) {
                    $out[] = self::finding('documents', 'document_lines_missing', 'warning', 'invoice', $id,
                        ['total' => $i['total_minor']], [], $scale);
                }
                continue;
            }
            $pairs = ['subtotal' => ['subtotal_minor', 'base'], 'tax' => ['tax_minor', 'tax'],
                'withheld' => ['withheld_minor', 'withheld'], 'total' => ['total_minor', 'total']];
            $amounts = [];
            $bad = false;
            foreach ($pairs as $name => [$header, $sum]) {
                $amounts[$name . 'Header'] = $i[$header];
                $amounts[$name . 'Lines'] = $l[$sum];
                $bad = $bad || !self::same($i[$header], $l[$sum]);
            }
            if ($bad) {
                $out[] = self::finding('documents', 'document_total_mismatch', 'error', 'invoice', $id, $amounts, [], $scale);
            }
        }
        $claims = [];
        $claimed = [];
        foreach ($facts['claims'] ?? [] as $c) {
            $claims[(int)$c['journal_id'] . '|' . $c['module_id'] . '|' . $c['reference']] = true;
            $claimed[(int)$c['journal_id']] = true;
        }
        foreach ($facts['allocationJournals'] ?? [] as $a) {
            $id = (int)$a['id'];
            $invoiceId = (int)$a['invoice_id'];
            $journal = [['journal', (int)$a['journal_id']]];
            if ($a['journal_row'] === null) {
                $out[] = self::finding('documents', 'allocation_journal_missing', 'error', 'invoice', $invoiceId,
                    ['allocation' => $a['amount_minor']], [], $scale);
                continue;
            }
            if ((string)$a['journal_status'] !== 'posted') {
                $out[] = self::finding('documents', 'allocation_journal_not_posted', 'warning', 'invoice', $invoiceId,
                    ['allocation' => $a['amount_minor']], $journal, $scale);
            }
            if (!isset($claims[(int)$a['journal_id'] . '|' . self::INVOICING . '|invoice:' . $invoiceId])
                && !isset(($facts['_unavailable'] ?? [])['claims'])) {
                $out[] = self::finding('documents', 'allocation_claim_missing', 'error', 'invoice', $invoiceId,
                    ['allocation' => $a['amount_minor']], $journal, $scale);
            }
            $kind = (string)($invoices[$invoiceId]['kind'] ?? '');
            if ($kind !== '') {
                $matching = (int)($kind === 'invoice' ? $a['bank_pos_match'] : $a['bank_neg_match']);
                if ((int)$a['bank_postings'] < 1 || $matching < 1) {
                    $out[] = self::finding('documents', 'allocation_amount_mismatch', 'error', 'invoice', $invoiceId,
                        ['allocation' => $a['amount_minor']], $journal, $scale);
                }
            }
        }
        $ids = ['invoice' => $invoices, 'obligation' => [], 'bank' => []];
        foreach ($facts['obligations'] ?? [] as $o) {
            $ids['obligation'][(int)$o['id']] = true;
        }
        foreach ($facts['bankLines'] ?? [] as $b) {
            $ids['bank'][(int)$b['id']] = true;
        }
        $targets = [self::INVOICING => ['(?:invoice|accrual|credit)', 'invoice', 'invoices', 'invoice'],
            self::OBLIGATIONS => ['obligation', 'obligation', 'obligations', 'obligation'],
            self::BANKING => ['bank', 'bank', 'bankLines', 'bank_transaction']];
        foreach ($facts['claims'] ?? [] as $c) {
            $target = $targets[$c['module_id']] ?? null;
            if ($target === null || isset(($facts['_unavailable'] ?? [])[$target[2]])
                || !($readable[$target[3]] ?? false)) {
                continue;
            }
            if ($c['module_id'] === self::INVOICING && preg_match('/^advance:([1-9][0-9]*)$/D', (string)$c['reference']) === 1) {
                // Money before its document: it names its own credit, not a document.
                continue;
            }
            if (preg_match('/^' . $target[0] . ':([1-9][0-9]*)$/D', (string)$c['reference'], $m) !== 1
                || !isset($ids[$target[1]][(int)$m[1]])) {
                $out[] = self::finding('documents', 'claim_target_missing', 'error', 'journal',
                    (int)$c['journal_id'], [], [], $scale);
            }
        }
        foreach ($facts['orphanClaims'] ?? [] as $c) {
            // A claim of a module the caller cannot read must not disclose its journal id.
            // A journal that does not exist is owner independent: other module owners are still reported
            // (the journal drill-down capability gates visibility in build()).
            $owner = $targets[$c['module_id'] ?? ''] ?? null;
            if ($owner !== null && !($readable[$owner[3]] ?? false)) {
                continue;
            }
            $out[] = self::finding('documents', 'claim_journal_missing', 'error', 'journal', (int)$c['journal_id'],
                [], [], $scale);
        }
        foreach ($facts['foreignPostings'] ?? [] as $j) {
            $out[] = self::finding('documents', 'journal_currency_mismatch', 'error', 'journal',
                (int)$j['journal_id'], [], [], $scale);
        }
        foreach ($facts['unbalanced'] ?? [] as $j) {
            if ((string)$j['total'] !== '0') {
                $out[] = self::finding('documents', 'journal_unbalanced', 'error', 'journal', (int)$j['journal_id'],
                    ['postingSum' => $j['total']], [], $scale);
            }
        }
        foreach ($facts['orphanPostings'] ?? [] as $j) {
            $out[] = self::finding('documents', 'posting_journal_missing', 'error', 'journal', (int)$j['journal_id'],
                [], [], $scale);
        }
        foreach ($facts['emptyJournals'] ?? [] as $j) {
            $out[] = self::finding('documents', 'journal_without_postings', 'warning', 'journal', (int)$j['id'],
                [], [], $scale);
        }
        unset($claimed);
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private static function settlements(array $facts, ?int $scale, array &$overflow, array $readable = []): array {
        $invoiceReadable = ($readable['invoice'] ?? false) === true;
        $out = [];
        $allocated = [];
        $allocOverflow = [];
        // A credit settles a document like a payment does, without a journal of the bank.
        foreach ([...($facts['allocations'] ?? []), ...($facts['creditUses'] ?? [])] as $a) {
            $iid = (int)$a['invoice_id'];
            if (isset($allocOverflow[$iid])) {
                continue;
            }
            $sum = self::add($allocated[$iid] ?? 0, (int)$a['amount_minor']);
            if ($sum === null) {
                $overflow['settlements'] = true;
                $allocOverflow[$iid] = true;
                unset($allocated[$iid]);
                continue;
            }
            $allocated[$iid] = $sum;
        }
        $invoiceGap = [];
        // Historical paid per invoice only from complete, readable origin evidence; never assume zero otherwise.
        $invoiceHist = [];
        if ($invoiceReadable && !isset(($facts['_unavailable'] ?? [])['billOrigins'])) {
            $histBadInv = [];
            foreach ($facts['billOrigins'] ?? [] as $origin) {
                $iid = (int)($origin['invoice_id'] ?? 0);
                if ($iid <= 0 || isset($histBadInv[$iid])) {
                    continue;
                }
                $sum = self::add($invoiceHist[$iid] ?? 0, (int)$origin['source_paid_minor']);
                if ($sum === null) {
                    $histBadInv[$iid] = true;
                    unset($invoiceHist[$iid]);
                    continue;
                }
                $invoiceHist[$iid] = $sum;
            }
        }
        foreach ($facts['invoices'] ?? [] as $i) {
            $id = (int)$i['id'];
            $paid = (int)$i['paid_minor'];
            if (!isset($allocOverflow[$id]) && !isset(($facts['_unavailable'] ?? [])['allocations'])) {
                $invoiceGap[$id] = $paid - ($allocated[$id] ?? 0);
            }
            // Native allocations can only cover what is left after the imported historical paid amount.
            $hist = $invoiceHist[$id] ?? 0;
            if ($paid > (int)$i['total_minor']) {
                $out[] = self::finding('settlements', 'invoice_over_settled', 'error', 'invoice', $id,
                    ['paid' => $paid, 'total' => $i['total_minor']], [], $scale);
            } elseif ($hist > 0 && !isset($allocOverflow[$id]) && !isset(($facts['_unavailable'] ?? [])['allocations'])
                && ($allocated[$id] ?? 0) > (int)$i['total_minor'] - $hist) {
                // Only native allocations are bounded by the remaining payable amount; paid_minor already includes history.
                $out[] = self::finding('settlements', 'invoice_over_settled', 'error', 'invoice', $id,
                    ['paid' => $paid, 'total' => $i['total_minor'], 'historical' => $hist,
                        'allocated' => $allocated[$id] ?? 0], [], $scale);
            }
            if (!isset(($facts['_unavailable'] ?? [])['allocations']) && !isset($allocOverflow[$id])
                && ($allocated[$id] ?? 0) !== $paid) {
                $out[] = self::finding('settlements', 'invoice_paid_allocation_mismatch', 'error', 'invoice', $id,
                    ['paid' => $paid, 'allocated' => $allocated[$id] ?? 0], [], $scale);
            }
        }
        $settled = [];
        $withJournal = [];
        $settleOverflow = [];
        $invoiceBacked = [];
        $linkedInvoices = [];
        foreach ($facts['invoiceLinks'] ?? [] as $l) {
            $linkedInvoices[(int)$l['obligation_id']][(int)$l['invoice_id']] = true;
        }
        foreach ($facts['settlements'] ?? [] as $s) {
            $oid = (int)$s['obligation_id'];
            if ($s['journal_id'] !== null) {
                $withJournal[] = $s;
                if (preg_match('/^invoice:([1-9][0-9]*):journal:([1-9][0-9]*)$/D', (string)($s['operation_key'] ?? ''), $m) === 1
                    && (int)$m[2] === (int)$s['journal_id']) {
                    $invoiceBacked[(int)$s['id']] = (int)$m[1];
                    $linkedInvoices[$oid][(int)$m[1]] = true;
                }
            }
            if (isset($settleOverflow[$oid])) {
                continue;
            }
            $sum = self::add($settled[$oid] ?? 0, (int)$s['amount_minor']);
            if ($sum === null) {
                $overflow['settlements'] = true;
                $settleOverflow[$oid] = true;
                unset($settled[$oid]);
                continue;
            }
            $settled[$oid] = $sum;
        }
        // Recorded historical paid evidence per obligation (import origins); absent means no history.
        // Origins are Invoicing evidence: without invoice read access they are ignored entirely.
        $historical = [];
        $histOverflow = [];
        foreach ($invoiceReadable ? ($facts['billOrigins'] ?? []) : [] as $origin) {
            if ($origin['obligation_id'] === null) {
                continue;
            }
            $oid = (int)$origin['obligation_id'];
            if (isset($histOverflow[$oid])) {
                continue;
            }
            $sum = self::add($historical[$oid] ?? 0, (int)$origin['source_paid_minor']);
            if ($sum === null) {
                $overflow['settlements'] = true;
                $histOverflow[$oid] = true;
                unset($historical[$oid]);
                continue;
            }
            $historical[$oid] = $sum;
        }
        foreach ($facts['obligations'] ?? [] as $o) {
            $id = (int)$o['id'];
            // Overflowing history only disables the history based comparisons; header and native checks stay.
            $histBad = isset($histOverflow[$id]);
            $paid = (int)$o['paid_minor'];
            $amount = (int)$o['amount_minor'];
            $total = $settled[$id] ?? 0;
            $over = isset($settleOverflow[$id]);
            // A truncated settlements section makes the retained sum a lower bound, never an exact total.
            $settledExact = !$over && !isset(($facts['_unavailable'] ?? [])['settlements']);
            if ($paid > $amount || ($settledExact && $total > $amount)) {
                $amounts = ['amount' => $amount, 'paid' => $paid];
                if ($settledExact) {
                    $amounts['settled'] = $total;
                }
                $out[] = self::finding('settlements', 'obligation_over_settled', 'error', 'obligation', $id,
                    $amounts, [], $scale);
            } elseif (!$over && !$histBad && !isset(($facts['_unavailable'] ?? [])['settlements'])
                && (!$invoiceReadable || !isset(($facts['_unavailable'] ?? [])['invoiceLinks']))
                && (!$invoiceReadable || !isset(($facts['_unavailable'] ?? [])['billOrigins']))) {
                $gap = $paid - $total;
                if ($invoiceReadable && isset($historical[$id])) {
                    // Recorded historical paid evidence (import origin) is authoritative: paid must be
                    // exactly that evidence plus the native settlements. Without invoice read access
                    // the origin is hidden state, so the obligation is neither reported nor suppressed.
                    if ($invoiceReadable && $paid !== $historical[$id] + $total) {
                        $out[] = self::finding('settlements', 'obligation_paid_settlement_mismatch', 'error',
                            'obligation', $id, ['paid' => $paid, 'settled' => $total,
                                'historicalPaid' => $historical[$id]], [], $scale);
                    }
                    continue;
                }
                // No historical origin: the invoice-derived baseline is the only allowance, and
                // hidden invoice amounts must neither create nor suppress an obligation finding.
                $baseline = 0;
                // Invoice links are hidden state when invoices are unreadable: ignore them for every obligation.
                $hiddenLink = !$invoiceReadable;
                $baselineUnknown = false;
                if ($invoiceReadable) {
                    // Truncated invoices only matter when this obligation has linked invoices to look up.
                    $baselineUnknown = isset(($facts['_unavailable'] ?? [])['invoices'])
                        && ($linkedInvoices[$id] ?? []) !== [];
                    foreach (array_keys($linkedInvoices[$id] ?? []) as $linked) {
                        if (!array_key_exists($linked, $invoiceGap)) {
                            $baselineUnknown = true;
                            // With complete invoice evidence the link is dangling: never report clean.
                            $overflow['dangling:settlements'] = true;
                        }
                        $baseline += max(0, $invoiceGap[$linked] ?? 0);
                    }
                }
                // Without any authoritative record of an imported amount, a positive gap is an error
                // only when it exceeds the exactly known baseline; otherwise a warning, never clean.
                if ($hiddenLink && $total <= $paid) {
                    // Positive-gap comparisons need invoice evidence: neither reported nor suppressed.
                    // Paid below native settlements needs none, so it falls through to the error branch.
                } elseif ($total > $paid) {
                    $out[] = self::finding('settlements', 'obligation_paid_settlement_mismatch', 'error', 'obligation',
                        $id, ['paid' => $paid, 'settled' => $total], [], $scale);
                } elseif ($baselineUnknown) {
                    // Baseline incomplete (invoices unavailable/truncated or a linked invoice gap is
                    // unknown): a positive-gap comparison is neither reported nor suppressed.
                } elseif ($total > 0 && $gap > 0 && $gap !== $baseline) {
                    if ($baseline > 0 && $gap > $baseline) {
                        $out[] = self::finding('settlements', 'obligation_paid_settlement_mismatch', 'error',
                            'obligation', $id, ['paid' => $paid, 'settled' => $total], [], $scale);
                    } else {
                        $out[] = self::finding('settlements', 'obligation_paid_without_settlements', 'warning',
                            'obligation', $id, ['paid' => $paid, 'settled' => $total], [], $scale);
                    }
                } elseif ($total === 0 && $paid > 0) {
                    $out[] = self::finding('settlements', 'obligation_paid_without_settlements', 'warning',
                        'obligation', $id, ['paid' => $paid], [], $scale);
                }
            } elseif ($settledExact && $total > $paid) {
                // Recorded paid below the exact native settlements needs no invoice or import evidence.
                $out[] = self::finding('settlements', 'obligation_paid_settlement_mismatch', 'error', 'obligation',
                    $id, ['paid' => $paid, 'settled' => $total], [], $scale);
            }
        }
        $claims = [];
        foreach ($facts['claims'] ?? [] as $c) {
            $claims[(int)$c['journal_id'] . '|' . $c['module_id'] . '|' . $c['reference']] = true;
        }
        foreach ($facts['settlementJournals'] ?? [] as $s) {
            $out[] = self::finding('settlements', 'settlement_journal_missing', 'error', 'obligation',
                (int)$s['obligation_id'], ['settlement' => $s['amount_minor']], [], $scale);
        }
        $missingJournal = [];
        foreach ($facts['settlementJournals'] ?? [] as $s) {
            $missingJournal[(int)$s['id']] = true;
        }
        foreach ($withJournal as $s) {
            if (!$invoiceReadable && isset($invoiceBacked[(int)$s['id']])) {
                continue; // hidden invoicing evidence is neither reported nor suppressed
            }
            if (!isset($missingJournal[(int)$s['id']]) && !isset(($facts['_unavailable'] ?? [])['claims'])
                && !isset($claims[(int)$s['journal_id'] . '|' . self::OBLIGATIONS . '|obligation:' . (int)$s['obligation_id']])
                && !(isset($invoiceBacked[(int)$s['id']])
                    && isset($claims[(int)$s['journal_id'] . '|' . self::INVOICING . '|invoice:' . $invoiceBacked[(int)$s['id']]]))) {
                $out[] = self::finding('settlements', 'settlement_claim_missing', 'error', 'obligation',
                    (int)$s['obligation_id'], ['settlement' => $s['amount_minor']],
                    [['journal', (int)$s['journal_id']]], $scale);
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private static function fiscal(array $facts, ?int $scale): array {
        $out = [];
        $periods = $facts['periods'] ?? [];
        foreach ($periods as $p) {
            $id = (int)$p['id'];
            if ((string)$p['starts_on'] > (string)$p['ends_on']) {
                $out[] = self::finding('fiscal_periods', 'period_range_invalid', 'error', 'fiscal_period', $id, [], [], $scale);
            }
            if ((string)$p['status'] === 'closed' && ($p['closed_at'] === null || $p['cutoff'] === null)) {
                $out[] = self::finding('fiscal_periods', 'period_lock_incomplete', 'error', 'fiscal_period', $id, [], [], $scale);
            }
        }
        usort($periods, static fn(array $a, array $b): int => [(string)$a['starts_on'], (int)$a['id']]
            <=> [(string)$b['starts_on'], (int)$b['id']]);
        $maxEnd = null;
        foreach ($periods as $p) {
            if ((string)$p['starts_on'] > (string)$p['ends_on']) {
                continue; // invalid range is reported separately and cannot anchor an overlap
            }
            if ($maxEnd !== null && $maxEnd >= (string)$p['starts_on']) {
                $out[] = self::finding('fiscal_periods', 'period_overlap', 'error', 'fiscal_period',
                    (int)$p['id'], [], [], $scale);
            }
            $maxEnd = $maxEnd === null || (string)$p['ends_on'] > $maxEnd ? (string)$p['ends_on'] : $maxEnd;
        }
        $lateSeen = [];
        foreach ($facts['lateJournals'] ?? [] as $j) {
            if (isset($lateSeen[(int)$j['id']])) {
                continue; // a journal inside overlapping closed periods is reported once
            }
            $lateSeen[(int)$j['id']] = true;
            $out[] = self::finding('fiscal_periods', 'journal_posted_into_closed_period', 'error', 'journal',
                (int)$j['id'], [], [], $scale);
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private static function bank(array $facts, ?int $scale, array &$overflow): array {
        $out = [];
        $claims = [];
        foreach ($facts['claims'] ?? [] as $c) {
            $claims[(int)$c['journal_id'] . '|' . $c['module_id'] . '|' . $c['reference']] = true;
        }
        $matches = [];
        foreach ($facts['bankMatches'] ?? [] as $m) {
            $matches[(int)$m['id']] = $m;
        }
        $groups = [];
        $journalOf = [];
        $unmatched = [];
        foreach ($facts['bankLines'] ?? [] as $t) {
            $id = (int)$t['id'];
            $matched = $t['matched_journal_id'] !== null;
            // Byte-safe key: the raw description may hold invalid UTF-8.
            $key = (int)$t['bank_account_id'] . '|' . (string)$t['booking_date'] . '|'
                . (string)$t['amount_minor'] . '|' . hash('sha256', (string)$t['description']);
            $groups[$key][] = $id;
            $journalOf[$id] = (int)$t['matched_journal_id'];
            $status = (string)$t['status'];
            if (!(($status === 'matched' && $matched) || ($status === 'pending' && !$matched))) {
                $out[] = self::finding('bank_lines', 'bank_line_match_state_mismatch', 'error', 'bank_transaction',
                    $id, ['statement' => $t['amount_minor']], [], $scale);
            } elseif (!$matched) {
                $acc = (int)$t['bank_account_id'];
                $unmatched[$acc]['count'] = ($unmatched[$acc]['count'] ?? 0) + 1;
                $unmatched[$acc]['first'] = min($unmatched[$acc]['first'] ?? $id, $id);
                if (!array_key_exists('sum', $unmatched[$acc])) {
                    $unmatched[$acc]['sum'] = 0;
                }
                if ($unmatched[$acc]['sum'] !== null) {
                    $unmatched[$acc]['sum'] = self::add($unmatched[$acc]['sum'], (int)$t['amount_minor']);
                    if ($unmatched[$acc]['sum'] === null) {
                        $overflow['bank_lines'] = true;
                    }
                }
            }
            if (!$matched) {
                continue;
            }
            $journal = [['journal', (int)$t['matched_journal_id']]];
            $m = $matches[$id] ?? null;
            if ($m !== null && $m['journal_row'] === null) {
                $out[] = self::finding('bank_lines', 'bank_line_journal_missing', 'error', 'bank_transaction', $id,
                    ['statement' => $t['amount_minor']], [], $scale);
                continue;
            }
            if (!isset($claims[(int)$t['matched_journal_id'] . '|' . self::BANKING . '|bank:' . $id])
                && !isset(($facts['_unavailable'] ?? [])['claims'])) {
                $out[] = self::finding('bank_lines', 'bank_line_claim_missing', 'error', 'bank_transaction', $id,
                    ['statement' => $t['amount_minor']], $journal, $scale);
            }
            if ($m !== null && ((int)$m['bank_postings'] < 1 || (int)$m['bank_match'] < 1)) {
                $out[] = self::finding('bank_lines', 'bank_line_amount_mismatch', 'error', 'bank_transaction', $id,
                    ['statement' => $t['amount_minor']],
                    $journal, $scale);
            }
        }
        foreach ($groups as $ids) {
            if (count($ids) > 1) {
                sort($ids);
                $first = array_shift($ids);
                // Equal lines each reconciled with its own journal were already told apart by a person or
                // by the source: worth knowing, not a problem to solve.
                $journals = array_map(static fn(int $id): int => $journalOf[$id] ?? 0, [$first, ...$ids]);
                $severity = in_array(0, $journals, true) || count(array_unique($journals)) < count($journals)
                    ? 'warning' : 'info';
                $out[] = self::finding('bank_lines', 'bank_line_duplicate', $severity, 'bank_transaction', $first,
                    [], array_map(static fn(int $id): array => ['bank_transaction', $id], $ids), $scale);
            }
        }
        // A truncated scan only saw a prefix of the lines: partial totals must never look exact.
        $partial = isset(($facts['_unavailable'] ?? [])['bankLines']);
        foreach ($unmatched as $account => $u) {
            $out[] = self::finding('bank_lines', 'bank_lines_unmatched', 'info', 'bank_transaction', (int)$u['first'],
                $partial || $u['sum'] === null ? [] : ['unmatchedSum' => $u['sum']], [], $scale);
            $last = array_key_last($out);
            if (!$partial) {
                $out[$last]['evidence']['amounts']['unmatchedCount'] = (string)$u['count'];
            }
            $out[$last]['evidence']['amounts']['bankAccountId'] = (string)$account;
            ksort($out[$last]['evidence']['amounts']);
        }
        return $out;
    }

    // ---- database facts -------------------------------------------------------------------

    private function sp(IQueryBuilder $q, string $column, int $spaceId): string {
        return (string)$q->expr()->eq($column, $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT));
    }

    /**
     * @param array<string,mixed> $facts
     * @param array<string,string> $unavailable
     */
    private function load(string $name, IQueryBuilder $q, array &$facts, array &$unavailable): void {
        $q->setMaxResults(self::CAP + 1);
        try {
            $rows = $q->executeQuery()->fetchAllAssociative();
        } catch (\OCP\DB\Exception $e) {
            $message = strtolower($e->getMessage());
            if (!str_contains($message, 'integer overflow') && !str_contains($message, 'out of range')) {
                throw $e;
            }
            $facts[$name] = [];
            $unavailable[$name] = 'money_overflow';
            return;
        }
        if (count($rows) > self::CAP) {
            $rows = array_slice($rows, 0, self::CAP);
            $unavailable[$name] = 'scope_too_large';
        }
        $facts[$name] = $rows;
    }

    /** @return array<string,mixed> */
    private function facts(int $spaceId, string $currency, array $readable): array {
        // A read transaction is only best effort (READ COMMITTED gives each statement its own
        // snapshot): pairs that must agree, such as an invoice header and its line sums, are read
        // by a single statement, and the double scan plus fingerprint detects other changes.
        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            return $this->loadFacts($spaceId, $currency, $readable);
        } finally {
            if ($own) {
                $this->db->rollBack();
            }
        }
    }

    /** Claims of owners the caller cannot read are never loaded: they must not count towards the cap. */
    private function hideClaimOwners(IQueryBuilder $q, string $column, array $hidden): void {
        if ($hidden !== []) {
            $q->andWhere($q->expr()->notIn($column, $q->createNamedParameter($hidden, IQueryBuilder::PARAM_STR_ARRAY)));
        }
    }

    /** @return array<string,mixed> */
    private function loadFacts(int $spaceId, string $currency, array $readable): array {
        $hidden = [];
        foreach ([self::INVOICING => 'invoice', self::OBLIGATIONS => 'obligation', self::BANKING => 'bank_transaction']
            as $module => $type) {
            if (!($readable[$type] ?? false)) {
                $hidden[] = $module;
            }
        }
        $facts = [];
        $un = [];
        $b = fn() => $this->db->getQueryBuilder();

        $q = $b();
        $q->select('id', 'parent_id', 'account_id', 'active')->from('lf_categories')
            ->where($this->sp($q, 'space_id', $spaceId))->orderBy('id');
        $this->load('categories', $q, $facts, $un);

        $q = $b();
        $q->select('id')->from('lf_accounts')->where($this->sp($q, 'space_id', $spaceId))->orderBy('id');
        $this->load('accounts', $q, $facts, $un);

        $q = $b();
        $q->select('j.id', 'j.category_id')->selectAlias('c.id', 'category_row')
            ->from('lf_journals', 'j')
            ->leftJoin('j', 'lf_categories', 'c', 'c.id = j.category_id AND c.space_id = j.space_id')
            ->where($this->sp($q, 'j.space_id', $spaceId))
            // Only posted journals have a readable detail; the ledger refuses any other status.
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->andWhere($q->expr()->isNotNull('j.category_id'))
            ->andWhere($q->expr()->orX($q->expr()->isNull('c.id'),
                $q->expr()->eq('c.active', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))))
            ->orderBy('j.id');
        $this->load('journalCategories', $q, $facts, $un);

        // Bounded drill-down lookup for the retained journal-category findings: whether a journal
        // is mixed-currency must not depend on the capped foreignPostings scan.
        $facts['foreignAmong'] = [];
        $categoryJournalIds = array_map(static fn(array $r): int => (int)$r['id'], $facts['journalCategories']);
        foreach (array_chunk($categoryJournalIds, 500) as $chunk) {
            $q = $b();
            $q->select('p.journal_id')->from('lf_postings', 'p')
                ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
                ->where($this->sp($q, 'p.space_id', $spaceId))
                ->andWhere($q->expr()->in('p.journal_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($q->expr()->neq('p.currency', $q->createNamedParameter($currency)))
                ->groupBy('p.journal_id');
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $facts['foreignAmong'][] = ['journal_id' => (int)$row['journal_id']];
            }
        }

        // Header and line sums come from ONE statement, so a committed draft edit can never be
        // observed half-applied (a header from one version and lines from another).
        $q = $b();
        $q->select('i.id', 'i.kind', 'i.status', 'i.subtotal_minor', 'i.tax_minor', 'i.withheld_minor', 'i.total_minor', 'i.paid_minor')
            ->selectAlias($q->createFunction('COUNT(l.invoice_id)'), 'line_count')
            ->selectAlias($q->createFunction('SUM(l.base_minor)'), 'line_base')
            ->selectAlias($q->createFunction('SUM(l.tax_minor)'), 'line_tax')
            ->selectAlias($q->createFunction('SUM(l.withheld_minor)'), 'line_withheld')
            ->selectAlias($q->createFunction('SUM(l.total_minor)'), 'line_total')
            ->from('lfi_invoices', 'i')
            ->leftJoin('i', 'lfi_invoice_lines', 'l', 'l.invoice_id = i.id AND l.space_id = i.space_id')
            ->where($this->sp($q, 'i.space_id', $spaceId))
            ->groupBy('i.id', 'i.kind', 'i.status', 'i.subtotal_minor', 'i.tax_minor', 'i.withheld_minor', 'i.total_minor', 'i.paid_minor')
            ->orderBy('i.id');
        $this->load('invoices', $q, $facts, $un);
        if (($un['invoices'] ?? null) === 'money_overflow') {
            // One corrupt line aggregate must not hide independent header findings: read the headers alone
            // and mark only the line evidence unavailable (never combined with stale line totals).
            unset($un['invoices']);
            $q = $b();
            $q->select('i.id', 'i.kind', 'i.status', 'i.subtotal_minor', 'i.tax_minor', 'i.withheld_minor', 'i.total_minor', 'i.paid_minor')
                ->from('lfi_invoices', 'i')->where($this->sp($q, 'i.space_id', $spaceId))->orderBy('i.id');
            $this->load('invoices', $q, $facts, $un);
            foreach ($facts['invoices'] as $k => $row) {
                $facts['invoices'][$k] = $row + ['line_count' => 0, 'line_base' => null, 'line_tax' => null,
                    'line_withheld' => null, 'line_total' => null];
            }
            $lineUnavailable = 'money_overflow';
        }
        $invoiceRows = [];
        $lineRows = [];
        foreach ($facts['invoices'] as $row) {
            if ((int)$row['line_count'] > 0) {
                $lineRows[] = ['invoice_id' => $row['id'], 'base' => $row['line_base'], 'tax' => $row['line_tax'],
                    'withheld' => $row['line_withheld'], 'total' => $row['line_total']];
            }
            unset($row['line_count'], $row['line_base'], $row['line_tax'], $row['line_withheld'], $row['line_total']);
            $invoiceRows[] = $row;
        }
        $facts['invoices'] = $invoiceRows;
        $facts['invoiceLines'] = $lineRows;
        if (isset($lineUnavailable)) {
            $un['invoiceLines'] = $lineUnavailable;
        } elseif (isset($un['invoices'])) {
            $un['invoiceLines'] = $un['invoices'];
        }

        $q = $b();
        $q->select('id', 'invoice_id', 'amount_minor')->from('lfi_allocations')
            ->where($this->sp($q, 'space_id', $spaceId))->orderBy('id');
        $this->load('allocations', $q, $facts, $un);

        $q = $b();
        $q->select('id', 'invoice_id', 'amount_minor')->from('lfi_credit_uses')
            ->where($this->sp($q, 'space_id', $spaceId))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter('application')))
            ->andWhere($q->expr()->isNull('reversed_at'))->orderBy('id');
        $this->load('creditUses', $q, $facts, $un);
        if (isset($un['creditUses'])) {
            // Without them the sum of a document's settlements is unknown, exactly as without its payments.
            $un['allocations'] ??= $un['creditUses'];
        }

        $q = $b();
        $q->select('a.id', 'a.invoice_id', 'a.journal_id', 'a.amount_minor')
            ->selectAlias('j.id', 'journal_row')->selectAlias('j.status', 'journal_status')
            ->selectAlias($q->createFunction('COUNT(p.id)'), 'bank_postings')
            ->selectAlias($q->createFunction('SUM(CASE WHEN p.amount_minor = a.amount_minor THEN 1 ELSE 0 END)'), 'bank_pos_match')
            ->selectAlias($q->createFunction('SUM(CASE WHEN CAST(p.amount_minor AS DECIMAL(20,0)) + CAST(a.amount_minor AS DECIMAL(20,0)) = 0 THEN 1 ELSE 0 END)'), 'bank_neg_match')
            ->from('lfi_allocations', 'a')
            ->leftJoin('a', 'lf_journals', 'j', 'j.id = a.journal_id AND j.space_id = a.space_id')
            ->leftJoin('a', 'lf_postings', 'p',
                'p.journal_id = a.journal_id AND p.account_id = a.bank_account_id AND p.space_id = a.space_id')
            ->where($this->sp($q, 'a.space_id', $spaceId))
            ->groupBy('a.id', 'a.invoice_id', 'a.journal_id', 'a.amount_minor', 'j.id', 'j.status')->orderBy('a.id');
        $this->load('allocationJournals', $q, $facts, $un);

        $q = $b();
        $q->select('journal_id', 'module_id', 'reference')->from('lf_journal_claims')
            ->where($this->sp($q, 'space_id', $spaceId))->orderBy('id');
        $this->hideClaimOwners($q, 'module_id', $hidden);
        $this->load('claims', $q, $facts, $un);

        $q = $b();
        $q->select('c.journal_id', 'c.module_id')->from('lf_journal_claims', 'c')
            ->leftJoin('c', 'lf_journals', 'j', 'j.id = c.journal_id AND j.space_id = c.space_id')
            ->where($this->sp($q, 'c.space_id', $spaceId))->andWhere($q->expr()->isNull('j.id'))->orderBy('c.id');
        $this->hideClaimOwners($q, 'c.module_id', $hidden);
        $this->load('orphanClaims', $q, $facts, $un);

        $q = $b();
        $q->select('id', 'amount_minor', 'paid_minor')->from('lfob_obligations')
            ->where($this->sp($q, 'space_id', $spaceId))->orderBy('id');
        $this->load('obligations', $q, $facts, $un);

        $q = $b();
        $q->select('invoice_id', 'obligation_id')->from('lf_invoice_obligation_links')
            ->where($this->sp($q, 'space_id', $spaceId))->orderBy('id');
        $this->load('invoiceLinks', $q, $facts, $un);

        $q = $b();
        $q->select('invoice_id', 'obligation_id', 'source_paid_minor')->from('lfi_bill_origins')
            ->where($this->sp($q, 'space_id', $spaceId))->orderBy('id');
        $this->load('billOrigins', $q, $facts, $un);

        $q = $b();
        $q->select('id', 'obligation_id', 'amount_minor', 'journal_id', 'operation_key')->from('lfob_settlements')
            ->where($this->sp($q, 'space_id', $spaceId))->orderBy('id');
        $this->load('settlements', $q, $facts, $un);

        $q = $b();
        $q->select('s.id', 's.obligation_id', 's.amount_minor')->from('lfob_settlements', 's')
            ->leftJoin('s', 'lf_journals', 'j', 'j.id = s.journal_id AND j.space_id = s.space_id')
            ->where($this->sp($q, 's.space_id', $spaceId))->andWhere($q->expr()->isNotNull('s.journal_id'))
            ->andWhere($q->expr()->isNull('j.id'))->orderBy('s.id');
        $this->load('settlementJournals', $q, $facts, $un);

        $q = $b();
        $q->select('id', 'bank_account_id', 'booking_date', 'amount_minor', 'description', 'status', 'matched_journal_id')
            ->from('lfb_transactions')->where($this->sp($q, 'space_id', $spaceId))->orderBy('id');
        $this->load('bankLines', $q, $facts, $un);

        $q = $b();
        $q->select('t.id')->selectAlias('j.id', 'journal_row')
            ->selectAlias($q->createFunction('COUNT(p.id)'), 'bank_postings')
            ->selectAlias($q->createFunction('SUM(CASE WHEN p.amount_minor = t.amount_minor THEN 1 ELSE 0 END)'), 'bank_match')
            ->from('lfb_transactions', 't')
            ->leftJoin('t', 'lf_journals', 'j', 'j.id = t.matched_journal_id AND j.space_id = t.space_id')
            ->leftJoin('t', 'lf_postings', 'p',
                'p.journal_id = t.matched_journal_id AND p.account_id = t.bank_account_id AND p.space_id = t.space_id')
            ->where($this->sp($q, 't.space_id', $spaceId))->andWhere($q->expr()->isNotNull('t.matched_journal_id'))
            ->groupBy('t.id', 'j.id')->orderBy('t.id');
        $this->load('bankMatches', $q, $facts, $un);

        $q = $b();
        $q->select('id', 'starts_on', 'ends_on', 'status', 'closed_at', 'cutoff')->from('lf_fiscal_periods')
            ->where($this->sp($q, 'space_id', $spaceId))->orderBy('id');
        $this->load('periods', $q, $facts, $un);

        $q = $b();
        $q->select('j.id')->from('lf_journals', 'j')
            ->innerJoin('j', 'lf_fiscal_periods', 'fp', 'fp.space_id = j.space_id AND j.effective_on >= fp.starts_on AND j.effective_on <= fp.ends_on')
            ->where($this->sp($q, 'j.space_id', $spaceId))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->andWhere($q->expr()->eq('fp.status', $q->createNamedParameter('closed')))
            ->andWhere($q->expr()->isNotNull('fp.closed_at'))
            ->andWhere($q->expr()->gt('j.created_at', 'fp.closed_at'))->groupBy('j.id')->orderBy('j.id');
        $this->load('lateJournals', $q, $facts, $un);

        // Late-posted journals also offer a drill-down, so their mixed-currency status must not
        // depend on the capped foreignPostings scan either.
        $lateJournalIds = array_map(static fn(array $r): int => (int)$r['id'], $facts['lateJournals'] ?? []);
        foreach (array_chunk($lateJournalIds, 500) as $chunk) {
            $q = $b();
            $q->select('p.journal_id')->from('lf_postings', 'p')
                ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
                ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
                ->where($this->sp($q, 'p.space_id', $spaceId))
                ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
                ->andWhere($q->expr()->in('p.journal_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($q->expr()->neq('p.currency', $q->createNamedParameter($currency)))
                ->groupBy('p.journal_id');
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $facts['foreignAmong'][] = ['journal_id' => (int)$row['journal_id']];
            }
        }

        // Amount sums only: a money overflow here must never hide the currency evidence below.
        $q = $b();
        $q->select('p.journal_id')->selectAlias($q->createFunction('SUM(p.amount_minor)'), 'total')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->where($this->sp($q, 'p.space_id', $spaceId))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->groupBy('p.journal_id')
            ->having($q->expr()->neq($q->createFunction('SUM(p.amount_minor)'),
                $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->orderBy('p.journal_id');
        $this->load('unbalanced', $q, $facts, $un);

        // Mixed-currency journal identity: no amount aggregation, so it is independent of overflow.
        $q = $b();
        $q->select('p.journal_id')
            ->selectAlias($q->createFunction('MAX(CASE WHEN a.id IS NULL THEN 0 ELSE 1 END)'), 'readable')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->leftJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->where($this->sp($q, 'p.space_id', $spaceId))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->andWhere($q->expr()->neq('p.currency', $q->createNamedParameter($currency)))
            ->groupBy('p.journal_id')
            ->orderBy('p.journal_id');
        $this->load('foreignPostings', $q, $facts, $un);

        $q = $b();
        $q->select('p.journal_id')->from('lf_postings', 'p')
            ->leftJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->where($this->sp($q, 'p.space_id', $spaceId))->andWhere($q->expr()->isNull('j.id'))
            ->groupBy('p.journal_id')->orderBy('p.journal_id');
        $this->load('orphanPostings', $q, $facts, $un);

        $q = $b();
        $q->select('j.id')->from('lf_journals', 'j')
            ->leftJoin('j', 'lf_postings', 'p', 'p.journal_id = j.id AND p.space_id = j.space_id')
            ->where($this->sp($q, 'j.space_id', $spaceId))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->andWhere($q->expr()->isNull('p.id'))->orderBy('j.id');
        $this->load('emptyJournals', $q, $facts, $un);

        $q = $b();
        $q->selectAlias($q->createFunction('COUNT(p.id)'), 'n')->selectAlias($q->createFunction('MAX(p.id)'), 'max_id')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->where($this->sp($q, 'p.space_id', $spaceId))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')));
        $facts['ledgerState'] = [$q->executeQuery()->fetchAssociative() ?: []];

        $facts['_unavailable'] = $un;
        return $facts;
    }
}
