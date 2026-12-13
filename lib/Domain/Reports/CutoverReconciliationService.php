<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Import\Interchange\ControlTotalComparator;
use OCA\LibreFinance\PublicAPI\FinanceApi;

/**
 * Read-only cutover reconciliation of independently supplied source control
 * totals against the LibreFinance destination totals of one workspace.
 *
 * It composes the existing MigrationControlTotalsService (receivable and
 * payable outstanding at the UTC-midnight cutoff), LedgerControlService (posted
 * ledger debit and credit totals of the same inclusive calendar day, relabelled
 * to the request cutoff) and one ControlTotalComparator call with all four
 * controls required. The workspace pairing, currency, scale and cutoff are
 * explicit. A missing or unavailable total on either side is unverified, never
 * zero. Matching proves only the four declared controls: not source coverage,
 * attestation or accounting equivalence. Nothing is written.
 */
final class CutoverReconciliationService {
    public const CONTROLS = ['receivable_outstanding', 'payable_outstanding', 'ledger_debit_total', 'ledger_credit_total'];
    private const MAX_DIAGNOSTICS = 64;
    private const LIMITATIONS = [
        'matching_proves_only_declared_controls',
        'no_source_attestation',
        'no_accounting_equivalence',
        'missing_evidence_is_unverified_not_zero',
    ];

    public function __construct(private FinanceApi $finance, private MigrationControlTotalsService $migration,
        private LedgerControlService $ledger) {}

    /**
     * @param list<array{name:string,minor:string}> $sourceControls
     * @return array<string,mixed>
     */
    public function reconcile(int $spaceId, string $sourceWorkspaceId, string $currency, int|string $scale,
        string $cutoff, array $sourceControls): array {
        $this->finance->requireMigrationControlRead($spaceId);
        $this->finance->requireModuleCapability($spaceId, 'librefinance_reports', 'reports.read');
        $scale = self::parseScale($scale);
        $day = self::validate($sourceWorkspaceId, $currency, $scale, $cutoff, $sourceControls);
        $ledger = $this->ledger->controls($spaceId, $day);
        self::requireCompatible($currency, $scale, $ledger);
        $ageing = $this->migration->controls($spaceId, $cutoff);
        // Re-read the ledger after the obligation totals: a journal posted
        // between the reads must not yield a vector that never existed.
        // Obligation totals can change without any journal, so they are
        // read twice as well: both providers must be stable across the span.
        if ($this->ledger->controls($spaceId, $day) !== $ledger
            || $this->migration->controls($spaceId, $cutoff) !== $ageing) {
            throw new DomainException('ledger_report_changed');
        }
        return self::compose((string)$spaceId, $sourceWorkspaceId, $currency, $scale, $cutoff,
            $sourceControls, $ageing, $ledger);
    }

    /** A scale is explicit only as a canonical integer; never coerced from text or fractions. */
    public static function parseScale(int|string $scale): int {
        if (is_int($scale)) {
            return $scale;
        }
        if (preg_match('/^(?:0|[1-9][0-9]{0,2})$/D', $scale) !== 1) {
            throw new DomainException('invalid_scale');
        }
        return (int)$scale;
    }

    /**
     * Validates the explicit request and returns the inclusive calendar day.
     *
     * @param array<mixed> $sourceControls
     */
    public static function validate(string $sourceWorkspaceId, string $currency, int $scale, string $cutoff,
        array $sourceControls): string {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $sourceWorkspaceId) !== 1) {
            throw new DomainException('invalid_source_workspace');
        }
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new DomainException('invalid_currency');
        }
        if ($scale < 0 || $scale > 9) {
            throw new DomainException('invalid_scale');
        }
        if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})T00:00:00Z$/D', $cutoff, $m) !== 1) {
            throw new DomainException('invalid_date');
        }
        LedgerControlService::cutoffLabel($m[1]);
        if (!array_is_list($sourceControls) || count($sourceControls) > count(self::CONTROLS)) {
            throw new DomainException('invalid_source_controls');
        }
        foreach ($sourceControls as $row) {
            if (!is_array($row) || count($row) !== 2 || !array_key_exists('name', $row) || !array_key_exists('minor', $row)
                || !is_string($row['name']) || !is_string($row['minor'])
                || preg_match('/^(?:0|[1-9][0-9]{0,37})$/D', $row['minor']) !== 1) {
                throw new DomainException('invalid_source_controls');
            }
            if (!in_array($row['name'], self::CONTROLS, true)) {
                throw new DomainException('unsupported_source_control');
            }
        }
        return $m[1];
    }

    /** @param array<string,mixed> $ledger */
    public static function requireCompatible(string $currency, int $scale, array $ledger): void {
        if (($ledger['currency'] ?? null) !== $currency) {
            throw new DomainException('incompatible_currency');
        }
        if (($ledger['currencyPrecision'] ?? null) !== $scale) {
            throw new DomainException('incompatible_scale');
        }
    }

    /**
     * Pure composition: no I/O. The destination scopes are merged for the
     * requested currency only, and the comparator is called once.
     *
     * @param list<array{name:string,minor:string}> $sourceControls
     * @param array<string,mixed> $ageing MigrationControlTotalsService result
     * @param array<string,mixed> $ledger LedgerControlService result
     * @return array<string,mixed>
     */
    public static function compose(string $destinationWorkspaceId, string $sourceWorkspaceId, string $currency,
        int $scale, string $cutoff, array $sourceControls, array $ageing, array $ledger): array {
        self::requireCompatible($currency, $scale, $ledger);
        $destControls = [];
        foreach ([$ageing['scopes'] ?? [], $ledger['destination']['scopes'] ?? []] as $scopes) {
            foreach ($scopes as $scope) {
                if ($scope['currency'] !== $currency) {
                    continue;
                }
                if ($scope['scale'] !== $scale) {
                    throw new DomainException('incompatible_scale');
                }
                foreach ($scope['controls'] as $control) {
                    $destControls[] = $control;
                }
            }
        }
        $reasons = [];
        foreach ($ageing['diagnostics'] ?? [] as $diagnostic) {
            if ($diagnostic['currency'] === $currency) {
                $reasons[$diagnostic['control']] ??= (string)$diagnostic['reason'];
            }
        }
        foreach ($ledger['unavailable'] ?? [] as $unavailable) {
            $reasons[$unavailable['control']] ??= (string)$unavailable['reason'];
        }

        $comparison = (new ControlTotalComparator())->compare($cutoff, [[
            'sourceWorkspaceId' => $sourceWorkspaceId, 'destinationWorkspaceId' => $destinationWorkspaceId,
            'currency' => $currency, 'scale' => $scale, 'requiredControls' => self::CONTROLS,
        ]], [
            'cutoff' => $cutoff,
            'scopes' => [['workspaceId' => $sourceWorkspaceId, 'currency' => $currency, 'scale' => $scale,
                'controls' => $sourceControls]],
        ], [
            'cutoff' => $cutoff,
            'scopes' => [['workspaceId' => $destinationWorkspaceId, 'currency' => $currency, 'scale' => $scale,
                'controls' => $destControls]],
        ]);

        $changed = [];
        $diagnostics = [];
        foreach ($comparison['diagnostics'] as $diagnostic) {
            if (($diagnostic['code'] ?? '') === 'changed_control') {
                $changed[(string)$diagnostic['control']] = true;
            }
            $diagnostics[] = ['code' => (string)$diagnostic['code'],
                'side' => isset($diagnostic['side']) ? (string)$diagnostic['side'] : null,
                'control' => isset($diagnostic['control']) ? (string)$diagnostic['control'] : null];
        }
        $count = static function (array $rows, string $name): int {
            return count(array_filter($rows, static fn(array $row): bool => $row['name'] === $name));
        };
        $controls = [];
        foreach (self::CONTROLS as $name) {
            $source = $count($sourceControls, $name);
            $destination = $count($destControls, $name);
            if (isset($changed[$name])) {
                $row = ['status' => 'different', 'reason' => 'changed'];
            } elseif ($source === 0) {
                $row = ['status' => 'unverified', 'reason' => 'source_evidence_missing'];
            } elseif ($source > 1) {
                $row = ['status' => 'unverified', 'reason' => 'ambiguous_source_evidence'];
            } elseif ($destination !== 1) {
                $row = ['status' => 'unverified', 'reason' => $reasons[$name] ?? 'destination_evidence_missing'];
            } elseif ($comparison['status'] === 'unverified' && self::flagged($comparison['diagnostics'], $name)) {
                $row = ['status' => 'unverified', 'reason' => 'ambiguous_evidence'];
            } else {
                $row = ['status' => 'matched', 'reason' => 'equal'];
            }
            $controls[] = ['name' => $name] + $row;
        }
        return [
            'cutoff' => $cutoff,
            'sourceWorkspaceId' => $sourceWorkspaceId,
            'destinationWorkspaceId' => $destinationWorkspaceId,
            'currency' => $currency,
            'scale' => $scale,
            'status' => $comparison['status'],
            'controls' => $controls,
            'diagnostics' => array_slice($diagnostics, 0, self::MAX_DIAGNOSTICS),
            'limitations' => self::LIMITATIONS,
        ];
    }

    /** @param list<array<string,mixed>> $diagnostics */
    private static function flagged(array $diagnostics, string $name): bool {
        foreach ($diagnostics as $diagnostic) {
            if (($diagnostic['control'] ?? null) === $name) {
                return true;
            }
        }
        return false;
    }
}
