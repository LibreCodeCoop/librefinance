<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Accounting;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\ModuleJournalRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Module journal requests (synthetic accounts and contacts): validation, canonical form and hash. */
final class ModuleJournalRequestTest extends TestCase {
    /** @return array<string,mixed> */
    private static function journal(array $override = []): array {
        return array_replace([
            'date' => '2026-03-31',
            'description' => 'Capital retido na folha 2026-03',
            'reference' => 'run:7',
            'lines' => [
                ['accountId' => 11, 'debitMinor' => 5000, 'memberContactId' => 900],
                ['accountId' => 12, 'creditMinor' => 5000, 'memberContactId' => 900],
            ],
        ], $override);
    }

    public function testCanonicalFormAndLegs(): void {
        $n = ModuleJournalRequest::normalize([self::journal(['description' => '  Capital retido  '])], 'BRL');
        self::assertSame([
            'date' => '2026-03-31', 'description' => 'Capital retido', 'reference' => 'run:7',
            'lines' => [
                ['accountId' => 11, 'debitMinor' => 5000, 'creditMinor' => 0, 'memberContactId' => 900],
                ['accountId' => 12, 'debitMinor' => 0, 'creditMinor' => 5000, 'memberContactId' => 900],
            ],
        ], $n['journals'][0]);
        self::assertSame([
            ['accountId' => 11, 'functionalMinor' => 5000, 'kind' => 'conversion'],
            ['accountId' => 12, 'functionalMinor' => -5000, 'kind' => 'conversion'],
        ], ModuleJournalRequest::legs($n['journals'][0]));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $n['hash']);
    }

    public function testTheHashDecidesReplayAndConflict(): void {
        $a = ModuleJournalRequest::normalize([self::journal()], 'BRL')['hash'];
        self::assertSame($a, ModuleJournalRequest::normalize([self::journal(['description' => ' Capital retido na folha 2026-03 '])],
            'BRL')['hash'], 'trimmed description is the same request');
        $lines = self::journal()['lines'];
        $lines[0]['memberContactId'] = 901;
        foreach ([
            'amount' => [self::journal(['lines' => [['accountId' => 11, 'debitMinor' => 5001], ['accountId' => 12, 'creditMinor' => 5001]]])],
            'member' => [self::journal(['lines' => $lines])],
            'date' => [self::journal(['date' => '2026-03-30'])],
            'reference' => [self::journal(['reference' => null])],
            'one more journal' => [self::journal(), self::journal()],
        ] as $case => $journals) {
            self::assertNotSame($a, ModuleJournalRequest::normalize($journals, 'BRL')['hash'], $case);
        }
        self::assertNotSame($a, ModuleJournalRequest::normalize([self::journal()], 'USD')['hash'], 'book currency');
    }

    public function testJournalKeysAreDerivedReservedAndDistinctPerModuleKeyAndPosition(): void {
        $k = ModuleJournalRequest::journalKey('librefinance_coop_production', 'lfcp:cap:7', 0);
        self::assertMatchesRegularExpression('/^mj:[0-9a-f]{48}$/', $k);
        self::assertSame($k, ModuleJournalRequest::journalKey('librefinance_coop_production', 'lfcp:cap:7', 0));
        self::assertNotSame($k, ModuleJournalRequest::journalKey('librefinance_coop_production', 'lfcp:cap:7', 1));
        self::assertNotSame($k, ModuleJournalRequest::journalKey('librefinance_other', 'lfcp:cap:7', 0));
        self::assertNotSame($k, ModuleJournalRequest::journalKey('librefinance_coop_production', 'lfcp:cap:8', 0));
        self::assertSame(16, strlen(ModuleJournalRequest::CLASSIFICATION), 'fits lf_member_equity.classification');
    }

    /** @return array<string,array{array<mixed>,string}> */
    public static function invalidRequests(): array {
        $j = self::journal();
        return [
            'empty' => [[], 'invalid_module_journals'],
            'not a list' => [['a' => $j], 'invalid_module_journals'],
            'too many journals' => [array_fill(0, ModuleJournalRequest::MAX_JOURNALS + 1, $j), 'invalid_module_journals'],
            'unknown journal key' => [[$j + ['categoryId' => 3]], 'invalid_module_journals'],
            'impossible date' => [[self::journal(['date' => '2026-02-30'])], 'invalid_date'],
            'empty description' => [[self::journal(['description' => ' '])], 'invalid_memo'],
            'control character' => [[self::journal(['description' => "a\nb"])], 'invalid_memo'],
            'long reference' => [[self::journal(['reference' => str_repeat('r', 81)])], 'invalid_reference'],
            'one line' => [[self::journal(['lines' => [['accountId' => 11, 'debitMinor' => 1]]])], 'invalid_journal_legs'],
            'both sides' => [[self::journal(['lines' => [['accountId' => 11, 'debitMinor' => 1, 'creditMinor' => 1],
                ['accountId' => 12, 'creditMinor' => 1]]])], 'invalid_journal_legs'],
            'no side' => [[self::journal(['lines' => [['accountId' => 11], ['accountId' => 12, 'creditMinor' => 1]]])], 'invalid_journal_legs'],
            'zero amount' => [[self::journal(['lines' => [['accountId' => 11, 'debitMinor' => 0], ['accountId' => 12, 'creditMinor' => 0]]])], 'invalid_amount'],
            'negative amount' => [[self::journal(['lines' => [['accountId' => 11, 'debitMinor' => -5], ['accountId' => 12, 'creditMinor' => -5]]])], 'invalid_amount'],
            'string amount' => [[self::journal(['lines' => [['accountId' => 11, 'debitMinor' => '5'], ['accountId' => 12, 'creditMinor' => 5]]])], 'invalid_amount'],
            'unbalanced' => [[self::journal(['lines' => [['accountId' => 11, 'debitMinor' => 5], ['accountId' => 12, 'creditMinor' => 4]]])], 'unbalanced_journal'],
            'bad account' => [[self::journal(['lines' => [['accountId' => 0, 'debitMinor' => 5], ['accountId' => 12, 'creditMinor' => 5]]])], 'account_not_found'],
            'bad member' => [[self::journal(['lines' => [['accountId' => 11, 'debitMinor' => 5, 'memberContactId' => 0], ['accountId' => 12, 'creditMinor' => 5]]])], 'contact_not_found'],
            'unknown line key' => [[self::journal(['lines' => [['accountId' => 11, 'debitMinor' => 5, 'currency' => 'USD'], ['accountId' => 12, 'creditMinor' => 5]]])], 'invalid_journal_legs'],
        ];
    }

    /** @param array<mixed> $journals */
    #[DataProvider('invalidRequests')]
    public function testInvalidRequestsAreRefusedBeforeAnyWrite(array $journals, string $code): void {
        try {
            ModuleJournalRequest::normalize($journals, 'BRL');
            self::fail('accepted: ' . $code);
        } catch (DomainException $e) {
            self::assertSame($code, $e->getMessage());
        }
    }

    public function testKeyShape(): void {
        ModuleJournalRequest::assertKey('lfcp:cap:7:r1');
        foreach (['short', str_repeat('k', 65), 'lfcp cap 7 r1', 'lfcp/cap/7/r1'] as $key) {
            try {
                ModuleJournalRequest::assertKey($key);
                self::fail('accepted ' . $key);
            } catch (DomainException $e) {
                self::assertSame('invalid_idempotency_key', $e->getMessage());
            }
        }
    }
}
