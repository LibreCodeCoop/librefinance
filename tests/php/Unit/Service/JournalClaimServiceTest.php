<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\Service\JournalClaimService;
use PHPUnit\Framework\TestCase;

/**
 * JournalClaimService and AccessService are final, so the release contract is
 * pinned on the method source here; behaviour against a real database
 * (closed period, wrong owner, retry, concurrency) is covered by
 * tests/integration/domains/banking.php.
 */
final class JournalClaimServiceTest extends TestCase {
    private function releaseSource(): string {
        $method = new \ReflectionMethod(JournalClaimService::class, 'release');
        $lines = file((string)$method->getFileName());
        $this->assertIsArray($lines);
        return implode('', array_slice($lines, $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1));
    }

    public function testReleaseRequiresLedgerPostingAndStrictIdentifiers(): void {
        $source = $this->releaseSource();
        $this->assertStringContainsString("requireFinancialCapability(\$spaceId, 'ledger.post')", $source);
        $this->assertStringContainsString("'invalid_journal_claim'", $source);
    }

    public function testLockOrderIsPeriodThenJournalThenClaim(): void {
        $source = $this->releaseSource();
        $period = strpos($source, 'lockPeriodClosed');
        $journal = strpos($source, '$this->journal(');
        $claim = strpos($source, "from('lf_journal_claims')");
        $this->assertNotFalse($period);
        $this->assertLessThan($journal, $period);
        $this->assertLessThan($claim, $journal);
    }

    public function testClosedPeriodAndForeignOwnerAreRejected(): void {
        $source = $this->releaseSource();
        $this->assertStringContainsString("'fiscal_period_closed'", $source);
        $this->assertStringContainsString("'journal_claim_owner_mismatch'", $source);
        $this->assertStringContainsString("'journal_claim_not_found'", $source);
    }

    public function testOnlyTheSelectedClaimRowIsDeletedAndNoLedgerTableIsWritten(): void {
        $source = $this->releaseSource();
        $this->assertSame(1, substr_count($source, '->delete('));
        $this->assertStringContainsString("->delete('lf_journal_claims')", $source);
        foreach (["'id'", "'space_id'", "'journal_id'", "'module_id'", "'reference'"] as $column) {
            $this->assertStringContainsString($column, $source);
        }
        foreach (['lf_journals\')->set', '->update(', '->insert(', 'lf_postings'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
    }
}
