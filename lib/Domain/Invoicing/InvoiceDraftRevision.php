<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;

/**
 * Pure precondition contract for correcting or removing a commercial draft.
 *
 * It only evaluates a row snapshot (as read from lfi_invoices) and caller
 * supplied evidence counts. It does NOT prove concurrency safety: the later
 * integration must still authorize the actor, re-read the row inside a
 * transaction, apply the returned next version through a compare-and-swap
 * UPDATE (status + version in the WHERE clause, as issue() does), and persist
 * the audit entry and any tombstone. No status value is introduced here.
 */
final class InvoiceDraftRevision {
    public const DRAFT_STATUS = 'draft';

    public const DISPOSITION_REMOVE = 'remove';
    public const DISPOSITION_TOMBSTONE = 'tombstone';

    /** Evidence keys; any positive count blocks removal. */
    public const BLOCKING_EVIDENCE = [
        'obligations', 'allocations', 'journals', 'fiscal_documents', 'settlements',
    ];

    /**
     * Validates that a draft may be edited at the expected version.
     *
     * @param array<string,mixed> $invoice row with status, version, paid_minor, issued_at
     * @return int the version the guarded write must store
     */
    public static function assertEditable(array $invoice, int $expectedVersion): int {
        $version = self::assertDraftAtVersion($invoice, $expectedVersion);
        return $version + 1;
    }

    /**
     * Validates that a draft may be removed from the active worklist.
     *
     * @param array<string,mixed> $invoice row with status, version, paid_minor, issued_at
     * @param array<string,int> $evidence counts keyed by BLOCKING_EVIDENCE
     * @param bool $referenced true when audit or imported source identity references the row
     * @return array{nextVersion:int,disposition:string}
     */
    public static function assertRemovable(array $invoice, int $expectedVersion,
        array $evidence, bool $referenced): array {
        $version = self::assertDraftAtVersion($invoice, $expectedVersion);
        foreach (self::BLOCKING_EVIDENCE as $key) {
            if (!array_key_exists($key, $evidence)) {
                // Missing evidence is unknown, never treated as absent.
                throw new DomainException('invoice_dependency_unknown');
            }
            $count = $evidence[$key];
            if (!is_int($count) || $count < 0) {
                throw new DomainException('invalid_invoice_dependency');
            }
            if ($count > 0) {
                throw new DomainException('invoice_has_dependents');
            }
        }
        return [
            'nextVersion' => $version + 1,
            // Referenced history is never physically deleted.
            'disposition' => $referenced ? self::DISPOSITION_TOMBSTONE : self::DISPOSITION_REMOVE,
        ];
    }

    /** @param array<string,mixed> $invoice */
    private static function assertDraftAtVersion(array $invoice, int $expectedVersion): int {
        if ($expectedVersion < 0) {
            throw new DomainException('invalid_invoice_version');
        }
        if (($invoice['status'] ?? null) !== self::DRAFT_STATUS) {
            throw new DomainException('invoice_not_draft');
        }
        $paid = $invoice['paid_minor'] ?? 0;
        // Canonical database integer strings only ('0'); '-0', '00', '1.0' are refused.
        if (is_string($paid) && preg_match('/^(0|-?[1-9]\d*)$/', $paid) === 1) {
            $paid = (int)$paid;
        }
        // Any non-null issued_at (including '' or 0) or a non-exact-zero or
        // malformed paid_minor is an inconsistent draft: refuse, never coerce.
        if (($invoice['issued_at'] ?? null) !== null || $paid !== 0) {
            throw new DomainException('invoice_not_draft');
        }
        $version = $invoice['version'] ?? null;
        if (is_string($version) && preg_match('/^(0|[1-9]\d*)$/', $version) === 1) {
            $version = (int)$version;
        }
        // Malformed versions ('3abc', 1.5, true) are refused, never coerced.
        if (!is_int($version) || $version < 0) {
            throw new DomainException('invalid_invoice_version');
        }
        if ($version !== $expectedVersion) {
            throw new DomainException('invoice_concurrent_change');
        }
        return $version;
    }
}
