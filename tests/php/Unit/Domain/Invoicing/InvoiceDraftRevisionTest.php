<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\InvoiceDraftRevision;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InvoiceDraftRevisionTest extends TestCase {
    private static function draft(array $override = []): array {
        return $override + ['status' => 'draft', 'version' => 3, 'paid_minor' => 0, 'issued_at' => null];
    }

    private static function none(array $override = []): array {
        return $override + ['obligations' => 0, 'allocations' => 0, 'journals' => 0,
            'fiscal_documents' => 0, 'settlements' => 0];
    }

    private function assertCode(string $code, callable $fn): void {
        try {
            $fn();
            self::fail('Expected DomainException ' . $code);
        } catch (DomainException $e) {
            self::assertSame($code, $e->getMessage());
        }
    }

    public function testEditableReturnsNextVersion(): void {
        self::assertSame(4, InvoiceDraftRevision::assertEditable(self::draft(), 3));
    }

    public function testEditRejectsStaleVersion(): void {
        $this->assertCode('invoice_concurrent_change',
            fn() => InvoiceDraftRevision::assertEditable(self::draft(), 2));
    }

    #[DataProvider('nonDraftProvider')]
    public function testEditRejectsNonDraft(array $row): void {
        $this->assertCode('invoice_not_draft',
            fn() => InvoiceDraftRevision::assertEditable($row, 3));
    }

    public static function nonDraftProvider(): array {
        return [
            'issued' => [self::draft(['status' => 'issued'])],
            'partially_paid' => [self::draft(['status' => 'partially_paid'])],
            'paid' => [self::draft(['status' => 'paid'])],
            'draft with issued_at' => [self::draft(['issued_at' => 1700000000])],
            'draft with payment' => [self::draft(['paid_minor' => 1])],
            'missing status' => [['version' => 3]],
            'draft with empty issued_at' => [self::draft(['issued_at' => ''])],
            'draft with zero issued_at' => [self::draft(['issued_at' => 0])],
            'draft with malformed payment' => [self::draft(['paid_minor' => 'abc'])],
            'draft with fractional payment' => [self::draft(['paid_minor' => 0.5])],
            'draft with negative zero payment' => [self::draft(['paid_minor' => '-0'])],
            'draft with padded zero payment' => [self::draft(['paid_minor' => '00'])],
        ];
    }

    public function testDatabaseStringZeroPaidAmountIsStillADraft(): void {
        self::assertSame(4, InvoiceDraftRevision::assertEditable(self::draft(['paid_minor' => '0']), 3));
    }

    public function testRejectsInvalidVersions(): void {
        $this->assertCode('invalid_invoice_version',
            fn() => InvoiceDraftRevision::assertEditable(self::draft(), -1));
        $this->assertCode('invalid_invoice_version',
            fn() => InvoiceDraftRevision::assertEditable(self::draft(['version' => -1]), 0));
    }

    #[DataProvider('malformedVersionProvider')]
    public function testMalformedStoredVersionIsRefused(mixed $version): void {
        $this->assertCode('invalid_invoice_version',
            fn() => InvoiceDraftRevision::assertEditable(self::draft(['version' => $version]), 3));
    }

    public static function malformedVersionProvider(): array {
        return [['3abc'], ['abc'], [1.5], [true], [null], ['03'], ['-1']];
    }

    public function testDatabaseStringVersionIsAccepted(): void {
        self::assertSame(4, InvoiceDraftRevision::assertEditable(self::draft(['version' => '3']), 3));
    }

    #[DataProvider('nonIntEvidenceProvider')]
    public function testNonIntegerEvidenceIsRefused(mixed $count): void {
        $this->assertCode('invalid_invoice_dependency',
            fn() => InvoiceDraftRevision::assertRemovable(self::draft(), 3, self::none(['settlements' => $count]), false));
    }

    public static function nonIntEvidenceProvider(): array {
        return [['1'], [true], [1.0], [null]];
    }

    public function testRemovalWithoutReferencesIsPlainRemoval(): void {
        self::assertSame(
            ['nextVersion' => 4, 'disposition' => 'remove'],
            InvoiceDraftRevision::assertRemovable(self::draft(), 3, self::none(), false),
        );
    }

    public function testReferencedDraftBecomesTombstone(): void {
        self::assertSame(
            ['nextVersion' => 4, 'disposition' => 'tombstone'],
            InvoiceDraftRevision::assertRemovable(self::draft(), 3, self::none(), true),
        );
    }

    public function testRemovalRejectsStaleAndIssued(): void {
        $this->assertCode('invoice_concurrent_change',
            fn() => InvoiceDraftRevision::assertRemovable(self::draft(), 1, self::none(), false));
        $this->assertCode('invoice_not_draft',
            fn() => InvoiceDraftRevision::assertRemovable(self::draft(['status' => 'issued']), 3, self::none(), true));
    }

    #[DataProvider('evidenceProvider')]
    public function testRemovalRejectsDependentEvidence(string $key): void {
        $this->assertCode('invoice_has_dependents',
            fn() => InvoiceDraftRevision::assertRemovable(self::draft(), 3, self::none([$key => 1]), true));
    }

    public static function evidenceProvider(): array {
        return array_map(static fn(string $k): array => [$k], InvoiceDraftRevision::BLOCKING_EVIDENCE);
    }

    public function testMissingOrInvalidEvidenceIsRefused(): void {
        $partial = self::none();
        unset($partial['journals']);
        $this->assertCode('invoice_dependency_unknown',
            fn() => InvoiceDraftRevision::assertRemovable(self::draft(), 3, $partial, false));
        $this->assertCode('invalid_invoice_dependency',
            fn() => InvoiceDraftRevision::assertRemovable(self::draft(), 3, self::none(['obligations' => -1]), false));
    }

    // Commercial cancellation of an issued unpaid document (issue #374).
    private static function issued(array $override = []): array {
        return $override + ['status' => 'issued', 'version' => 1, 'paid_minor' => 0, 'issued_at' => 1700000000];
    }

    private static function open(array $override = []): array {
        return $override + ['obligations' => 1, 'allocations' => 0, 'journals' => 0,
            'settlements' => 0, 'historical_paid' => 0];
    }

    public function testIssuedUnpaidDocumentIsCancellableAtItsRevision(): void {
        self::assertSame(['nextVersion' => 2, 'reason' => 'Customer withdrew'],
            InvoiceService::assertCancellable(self::issued(), 1, '  Customer withdrew ', self::open()));
        self::assertSame(['nextVersion' => 2, 'reason' => 'x'],
            InvoiceService::assertCancellable(self::issued(['version' => '1', 'paid_minor' => '0']), 1, 'x', self::open()));
    }

    public function testCancellationRejectsStaleAndInvalidRevisions(): void {
        $this->assertCode('invoice_concurrent_change',
            fn() => InvoiceService::assertCancellable(self::issued(), 0, 'Reason', self::open()));
        $this->assertCode('invalid_invoice_version',
            fn() => InvoiceService::assertCancellable(self::issued(), -1, 'Reason', self::open()));
        $this->assertCode('invalid_invoice_version',
            fn() => InvoiceService::assertCancellable(self::issued(['version' => '1abc']), 1, 'Reason', self::open()));
    }

    #[DataProvider('notCancellableProvider')]
    public function testCancellationRejectsEveryOtherState(array $row): void {
        $this->assertCode('invoice_not_cancellable',
            fn() => InvoiceService::assertCancellable($row, 1, 'Reason', self::open()));
    }

    public static function notCancellableProvider(): array {
        return [
            'draft' => [self::issued(['status' => 'draft'])],
            'removed' => [self::issued(['status' => 'removed'])],
            'partially paid' => [self::issued(['status' => 'partially_paid'])],
            'paid' => [self::issued(['status' => 'paid'])],
            'already cancelled' => [self::issued(['status' => 'cancelled'])],
            'issued with paid amount' => [self::issued(['paid_minor' => 1])],
            'issued with malformed paid amount' => [self::issued(['paid_minor' => '0.0'])],
            'issued without issue timestamp' => [self::issued(['issued_at' => null])],
            'missing status' => [['version' => 1, 'paid_minor' => 0, 'issued_at' => 1]],
        ];
    }

    #[DataProvider('cancellationReasonProvider')]
    public function testCancellationRequiresABoundedReason(string $reason): void {
        $this->assertCode('invalid_cancellation_reason',
            fn() => InvoiceService::assertCancellable(self::issued(), 1, $reason, self::open()));
    }

    public static function cancellationReasonProvider(): array {
        return [
            'empty' => [''], 'blank' => ["  \t "], 'too long' => [str_repeat('x', 501)],
            'control character' => ["bad\x07reason"], 'newline' => ["line\nbreak"],
            'invalid utf-8' => ["bad\xC3\x28"],
        ];
    }

    public function testReasonBoundaryAndMultibyteLengthAreCharacters(): void {
        self::assertSame(str_repeat('x', 500), InvoiceService::normalizeReason(str_repeat('x', 500)));
        self::assertSame(str_repeat('ç', 500), InvoiceService::normalizeReason(str_repeat('ç', 500)));
        $this->assertCode('invalid_cancellation_reason', fn() => InvoiceService::normalizeReason(str_repeat('ç', 501)));
    }

    #[DataProvider('cancellationEvidenceProvider')]
    public function testCancellationRejectsAllocationSettlementJournalAndHistoricalEvidence(string $key): void {
        $this->assertCode('invoice_has_dependents',
            fn() => InvoiceService::assertCancellable(self::issued(), 1, 'Reason', self::open([$key => 1])));
    }

    public static function cancellationEvidenceProvider(): array {
        return [['allocations'], ['journals'], ['settlements'], ['historical_paid']];
    }

    public function testCancellationRequiresExactlyOneLinkedObligationAndKnownEvidence(): void {
        $this->assertCode('invoice_obligation_unlinked',
            fn() => InvoiceService::assertCancellable(self::issued(), 1, 'Reason', self::open(['obligations' => 0])));
        $this->assertCode('invoice_obligation_mismatch',
            fn() => InvoiceService::assertCancellable(self::issued(), 1, 'Reason', self::open(['obligations' => 2])));
        $missing = self::open();
        unset($missing['historical_paid']);
        $this->assertCode('invoice_dependency_unknown',
            fn() => InvoiceService::assertCancellable(self::issued(), 1, 'Reason', $missing));
        foreach (['1', true, 1.0, null, -1] as $bad) {
            $this->assertCode('invalid_invoice_dependency',
                fn() => InvoiceService::assertCancellable(self::issued(), 1, 'Reason', self::open(['allocations' => $bad])));
        }
    }
}
