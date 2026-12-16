<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use PHPUnit\Framework\TestCase;

/**
 * Source contract of the immutable issue-time party snapshot (issue #445).
 * Nextcloud classes are not loadable in the unit suite, so database behavior
 * (capture, immutability after edit/archival, replay, legacy unknown, no
 * backfill) is exercised by tests/integration/domains/invoicing.php and
 * tests/ci/upgrade-saas-snapshot.php; this verifies the structural contract.
 */
final class InvoicePartySnapshotTest extends TestCase {
    private static function source(string $path): string {
        return (string)file_get_contents(dirname(__DIR__, 5) . '/' . $path);
    }

    private static function issueBody(): string {
        $source = self::source('lib/Domain/Invoicing/InvoiceService.php');
        $start = strpos($source, 'public function issue(');
        self::assertNotFalse($start);
        return substr($source, $start, strpos($source, 'private function capturePartySnapshot') - $start);
    }

    public function testSnapshotIsCapturedInsideTheIssueTransactionAfterTheVersionedStatusChange(): void {
        $body = self::issueBody();
        $begin = strpos($body, '$this->db->beginTransaction()');
        $change = strpos($body, "changeStatus(\$spaceId,\$invoiceId,(int)\$inv['version'],'draft','issued')");
        $capture = strpos($body, 'capturePartySnapshot(');
        $link = strpos($body, 'linkIssuedInvoice(');
        $commit = strpos($body, '$this->commitTransaction()');
        self::assertNotFalse($begin);
        self::assertLessThan($change, $begin);
        self::assertLessThan($capture, $change);
        self::assertLessThan($commit, $capture);
        self::assertLessThan($commit, $link);
        // Any failure rolls the status change and the obligation link back.
        self::assertStringContainsString('throw $this->abortTransaction($e)', $body);
    }

    public function testReplayOfAnIssuedDocumentFailsBeforeAnySnapshotWrite(): void {
        $body = self::issueBody();
        $notDraft = strpos($body, "'invoice_not_draft'");
        $capture = strpos($body, 'capturePartySnapshot(');
        self::assertNotFalse($notDraft);
        self::assertLessThan($capture, $notDraft);
    }

    public function testHistoricalImportNeverInventsAnIssueTimeIdentity(): void {
        $source = self::source('lib/Domain/Invoicing/InvoiceService.php');
        self::assertStringContainsString('$paidMinor>0?$outstanding:null,false)', $source);
        self::assertStringContainsString('bool $captureParty=true', $source);
        self::assertStringContainsString('if($captureParty){$this->capturePartySnapshot(', $source);
    }

    public function testConcurrentIssueConflictMapsToConcurrentChange(): void {
        $source = self::source('lib/Domain/Invoicing/InvoiceService.php');
        $start = strpos($source, 'private function capturePartySnapshot');
        $body = substr($source, $start, strpos($source, 'public function partySnapshot(') - $start);
        self::assertStringContainsString('REASON_UNIQUE_CONSTRAINT_VIOLATION', $body);
        self::assertStringContainsString("throw new DomainException('invoice_concurrent_change'", $body);
        self::assertStringContainsString('contactIdentitySnapshot($spaceId,self::MODULE,$contactId)', $body);
        // Append-only: the snapshot service code never updates or deletes a row.
        self::assertStringNotContainsString("->update('lfi_party_snapshots')", $source);
        self::assertStringNotContainsString("->delete('lfi_party_snapshots')", $source);
    }

    public function testReadIsAuthorizedByInvoiceReadAndLegacyDocumentsAreUnknown(): void {
        $source = self::source('lib/Domain/Invoicing/InvoiceService.php');
        $start = strpos($source, 'public function partySnapshot(');
        $body = substr($source, $start, strpos($source, 'public function allocate(') - $start);
        $capability = strpos($body, "'invoice.read'");
        $lookup = strpos($body, '$this->find($spaceId,$invoiceId)');
        self::assertNotFalse($capability);
        self::assertLessThan($lookup, $capability);
        self::assertStringContainsString("'status'=>'unknown','snapshot'=>null", $body);
        self::assertStringContainsString("'status'=>'verified'", $body);
        // Never reads the live contact table: no backfill from lf_contacts.
        self::assertStringNotContainsString('lf_contacts', $body);
        self::assertStringContainsString('hash_equals(', $body);
    }

    public function testFinanceApiReadsTheContactEvenWhenArchivedUnderContactsRead(): void {
        $source = self::source('lib/PublicAPI/FinanceApi.php');
        $start = strpos($source, 'public function contactIdentitySnapshot(');
        self::assertNotFalse($start);
        $body = substr($source, $start, strpos($source, 'public function requireBankImportAccounts') - $start);
        self::assertStringContainsString("'contacts.read'", $body);
        self::assertStringContainsString('contact_snapshot_requires_transaction', $body);
        self::assertStringContainsString("'contact_not_found'", $body);
        self::assertStringNotContainsString("'active'", $body);
        self::assertStringContainsString("space_id'", $body);
    }

    public function testMigrationIsAdditiveUniquePerDocumentAndNeverBackfills(): void {
        $source = self::source('lib/Migration/Version004900Date20261214021433.php');
        self::assertStringContainsString("createTable('lfi_party_snapshots')", $source);
        self::assertStringContainsString("addUniqueIndex(['space_id', 'invoice_id']", $source);
        foreach (['contact_id', 'snapshot_version', 'identity', 'content_hash', 'created_by', 'created_at'] as $column) {
            self::assertStringContainsString("'" . $column . "'", $source);
        }
        self::assertStringNotContainsString('lf_contacts', substr($source, strpos($source, 'final class')));
        self::assertStringNotContainsString('getQueryBuilder', $source);
        self::assertStringNotContainsString('->insert(', $source);
    }

    public function testIntegrationCoversConflictingIssuanceAndSnapshotReadDenial(): void {
        $source = self::source('tests/integration/domains/invoicing.php');
        self::assertStringContainsString("insert('lfi_party_snapshots')", $source);
        self::assertStringContainsString("'invoice_concurrent_change'", $source);
        self::assertStringContainsString("'expectedVersion'=>", $source);
        self::assertStringContainsString('module_disabled', $source);
        self::assertStringContainsString("'/party-snapshot',null,403", $source);
        self::assertStringContainsString("'/party-snapshot',null,404", $source);
    }

    public function testRouteResponseTypesAndUiAreWired(): void {
        $controller = self::source('lib/Controller/InvoiceController.php');
        self::assertStringContainsString("url: '/api/spaces/{spaceId}/invoices/{invoiceId}/party-snapshot'", $controller);
        self::assertStringContainsString('LibreFinanceInvoicePartySnapshot', $controller);
        self::assertStringContainsString("status: 'verified'|'unknown'", self::source('lib/ResponseDefinitions.php'));
        self::assertStringContainsString('librefinance.invoice.partysnapshot',
            self::source('tests/ci/routes-expected.json'));
        self::assertStringContainsString('InvoicePartySnapshot', self::source('src/views/InvoicesView.vue'));
        self::assertStringContainsString('invoicePartySnapshot', self::source('src/services/api.js'));
        $component = self::source('src/components/InvoicePartySnapshot.vue');
        self::assertStringContainsString("t('librefinance', 'Party identity at issue')", $component);
        foreach (['l10n/pt_BR.js', 'l10n/pt_BR.json'] as $catalog) {
            self::assertStringContainsString('"Party identity at issue"', self::source($catalog));
        }
    }
}
