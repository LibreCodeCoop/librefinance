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

/**
 * Read-only destination controls for a financial migration at an explicit
 * cutoff, in the shape the ControlTotalComparator consumes.
 *
 * receivable_outstanding and payable_outstanding are separate, never netted
 * and never summed across currencies. Each is the original amount of every
 * obligation issued on or before the cutoff minus only the settlements paid on
 * or before it, using the AgeingReportService classification. Both are
 * non-negative minor-unit strings (a payable is NOT negated). The cutoff is the
 * comparator's UTC timestamp restricted to midnight (YYYY-MM-DDT00:00:00Z); its
 * calendar day is inclusive. A control whose
 * underlying evidence is unverified (imported balances without dated
 * settlements, incomplete or contradictory settlement history, cancellations
 * without verified native evidence) is omitted and described by a bounded,
 * deterministically ordered diagnostic; it is never reported as zero. A native
 * cancellation (exactly one recorded audit event, no payments) on or before the
 * cutoff day (UTC) is a verified_cancelled zero, counted separately from
 * verified_zero and unverified; a later one is still open at the cutoff. No
 * evidence date is inferred and nothing is written.
 */
class MigrationControlTotalsService {
    private const DIRECTIONS = ['receivable' => 'receivable_outstanding', 'payable' => 'payable_outstanding'];
    private const MAX_SCOPES = 256;
    private const MAX_DIAGNOSTICS = 100;
    private const MAX_IDS = 20;

    public function __construct(private FinanceApi $finance, private AgeingReportService $ageing,
        private LedgerQueryBudget $budget) {}

    /**
     * @return array{cutoff:string,scopes:list<array{workspaceId:string,currency:string,scale:int,
     *     controls:list<array{name:string,minor:string}>}>,
     *     diagnostics:list<array{code:string,control:string,currency:string,scale:?int,
     *     reason:string,count:int,obligationIds:list<int>}>,
     *     diagnosticsTruncated:bool}
     */
    public function controls(int $spaceId, string $cutoff, bool $includeBankClosing = false): array {
        $this->finance->requireMigrationControlRead($spaceId);
        // The comparator cutoff is a UTC timestamp, but obligation and
        // settlement evidence is day-granular: only an exact UTC midnight is
        // accepted and its calendar day is the inclusive cutoff day.
        if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})T00:00:00Z$/D', $cutoff, $m) !== 1) {
            throw new DomainException('invalid_date');
        }
        $scans = [];
        foreach (self::DIRECTIONS as $direction => $control) {
            // Also enforces obligations.read, space isolation, budget and scan limit
            // and rejects impossible calendar days (invalid_date).
            $scans[$control] = $this->ageing->controlScan($spaceId, $m[1], $direction, self::MAX_IDS);
        }
        // Independent ledger-backed expected bank closing balance (posted bank-account
        // postings up to the inclusive cutoff day); never read from statements. Opt-in
        // (default off, so internal cutover reconciliation keeps its four controls), additive to the receivable/payable controls, and absent when the ledger
        // holds no posted bank postings; mixed or unknown evidence is a diagnostic.
        // The full-ledger aggregate takes its own report-budget slot after the ageing scans
        // released theirs; the slot is released on success and on failure.
        $bank = $includeBankClosing
            ? $this->budget->run($spaceId, fn(): array => $this->finance->bankClosingBalance($spaceId, $m[1]))
            : null;
        if ($bank !== null && ($bank['postings'] ?? 1) === 0) {
            // No posted bank postings up to the cutoff: nothing independent to verify, so the
            // control is absent (existing receivable/payable-only results stay unchanged).
            $bank = null;
        }
        return self::shape((string)$spaceId, $cutoff, $scans, $bank);
    }

    /**
     * Pure shaping of per-direction scans into comparator input and bounded,
     * deterministic diagnostics. No I/O and no arithmetic besides what the
     * scan already produced.
     *
     * @param array<string,array<string,array{outstanding:string,verified:int,verifiedCancelled?:int,
     *     unverified:array<string,int>,unverifiedIds:list<int>}>> $scans Keyed by control name.
     * @param array{currency:string,precision?:?int,minor:?string,reason:?string}|null $bank Ledger-backed
     *     expected bank closing balance in the functional currency; a null minor is unverified, never zero.
     * @return array<string,mixed>
     */
    public static function shape(string $workspaceId, string $cutoff, array $scans, ?array $bank = null): array {
        $currencies = [];
        if ($bank !== null) {
            $currencies[$bank['currency']] = true;
        }
        foreach ($scans as $scan) {
            foreach (array_keys($scan) as $currency) {
                $currencies[(string)$currency] = true;
            }
        }
        ksort($currencies, SORT_STRING);
        if (count($currencies) > self::MAX_SCOPES) {
            throw new DomainException('ageing_scope_too_large');
        }

        $scopes = [];
        $diagnostics = [];
        foreach (array_keys($currencies) as $currency) {
            $currency = (string)$currency;
            $scale = CurrencyMetadata::readMetadata($currency)['currencyPrecision'];
            $controls = [];
            foreach (self::DIRECTIONS as $control) {
                // A complete scan with no title is a verified zero.
                $entry = $scans[$control][$currency] ?? null;
                $unverified = $entry['unverified'] ?? [];
                if ($scale === null) {
                    $diagnostics[] = ['code' => 'unverified_control', 'control' => $control,
                        'currency' => $currency, 'scale' => null, 'reason' => 'unsupported_currency_scale',
                        'count' => ($entry['verified'] ?? 0) + array_sum($unverified), 'obligationIds' => []];
                    continue;
                }
                foreach ($unverified as $reason => $count) {
                    $diagnostics[] = ['code' => 'unverified_control', 'control' => $control,
                        'currency' => $currency, 'scale' => $scale, 'reason' => (string)$reason,
                        'count' => $count, 'obligationIds' => $entry['unverifiedIds']];
                }
                if ($unverified === []) {
                    $controls[] = ['name' => $control, 'minor' => $entry['outstanding'] ?? '0'];
                }
            }
            if ($bank !== null && $bank['currency'] === $currency) {
                if ($scale === null) {
                    $diagnostics[] = ['code' => 'unverified_control', 'control' => 'bank_closing_balance',
                        'currency' => $currency, 'scale' => null, 'reason' => 'unsupported_currency_scale',
                        'count' => 0, 'obligationIds' => []];
                } elseif ($bank['minor'] === null) {
                    $diagnostics[] = ['code' => 'unverified_control', 'control' => 'bank_closing_balance',
                        'currency' => $currency, 'scale' => $scale, 'reason' => (string)($bank['reason'] ?? 'unavailable'),
                        'count' => 0, 'obligationIds' => []];
                } else {
                    $controls[] = ['name' => 'bank_closing_balance', 'minor' => $bank['minor']];
                }
            }
            if ($scale !== null) {
                $scopes[] = ['workspaceId' => $workspaceId, 'currency' => $currency,
                    'scale' => $scale, 'controls' => $controls];
            }
        }
        return ['cutoff' => $cutoff, 'scopes' => $scopes,
            'diagnostics' => array_slice($diagnostics, 0, self::MAX_DIAGNOSTICS),
            'diagnosticsTruncated' => count($diagnostics) > self::MAX_DIAGNOSTICS];
    }
}
