<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\OfxStatementExporter;
use OCA\LibreFinance\Domain\Banking\OfxStatementParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OfxStatementExporterTest extends TestCase {
    private const TIME = '20261201000000';
    private const HASH = 'a3f1c0de5b6a79d8e4f20b1c2d3e4f5061728394a5b6c7d8e9f0a1b2c3d4e5f6';

    /** @return list<array{external_id:string,booking_date:string,amount_minor:int,description:string}> */
    private static function rows(): array {
        return [
            ['external_id' => 'syn-1', 'booking_date' => '2026-11-20', 'amount_minor' => -2505,
                'description' => 'A & B <"synthetic"> ação'],
            ['external_id' => 'syn-2', 'booking_date' => '2026-11-21', 'amount_minor' => 9000000000000,
                'description' => 'Synthetic income'],
            ['external_id' => 'syn-3', 'booking_date' => '2026-11-30', 'amount_minor' => 1,
                'description' => 'One minor unit with a description longer than thirty-two characters'],
        ];
    }

    private static function export(array $rows = [], array $sources = [], bool $unpreserved = false): string {
        return OfxStatementExporter::export($rows === [] ? self::rows() : $rows, 'BRL', 2,
            '2026-11-01', '2026-11-30', self::TIME, $sources, $unpreserved);
    }

    public function testRoundTripsExactIdsAmountsDatesAndAbsentCheckpoints(): void {
        $rows = self::rows();
        $file = self::export();
        $parsed = OfxStatementParser::parse($file, 2, 'BRL');
        $this->assertSame('BRL', $parsed['currency']);
        $this->assertSame(['from' => '2026-11-01', 'through' => '2026-11-30'], $parsed['statementPeriod']);
        $this->assertNull($parsed['ledgerBalance']);
        $this->assertNull($parsed['availableBalance']);
        $this->assertSame(array_map(static fn(array $r): array => [
            'id' => $r['external_id'], 'date' => $r['booking_date'],
            'amount_minor' => $r['amount_minor'], 'description' => $r['description'],
        ], $rows), $parsed['rows']);
        $this->assertSame($file, self::export());
    }

    public function testNeverInventsBankIdentifiersBalancesOrOfficialOrigin(): void {
        $file = self::export();
        foreach (['BANKID', 'ACCTID', 'BRANCHID', 'LEDGERBAL', 'AVAILBAL', '<FI>', '<ORG>', '<FID>', 'BALAMT'] as $tag) {
            $this->assertStringNotContainsString($tag, $file);
        }
        $this->assertStringContainsString('Derived by LibreFinance from imported evidence; not issued by a bank', $file);
        $this->assertStringContainsString('<!-- derived-by=LibreFinance; not issued by a bank', $file);
        $this->assertStringContainsString('source-status=source_unpreserved', $file);
        $this->assertStringContainsString('<TRNTYPE>DEBIT</TRNTYPE>', $file);
        $this->assertStringContainsString('<TRNTYPE>CREDIT</TRNTYPE>', $file);
        $this->assertStringContainsString('<TRNAMT>-25.05</TRNAMT>', $file);
        $this->assertStringContainsString('<TRNAMT>90000000000.00</TRNAMT>', $file);
        $this->assertStringContainsString('<TRNAMT>0.01</TRNAMT>', $file);
        // NAME only when it fits the 32-character OFX limit.
        $this->assertSame(2, substr_count($file, '<NAME>'));
    }

    public function testCarriesCorrectionVersionAndOriginalHashInSourceMetadata(): void {
        $file = self::export([], [
            ['sourceId' => 'srcoriginal', 'originalSha256' => self::HASH, 'version' => 0],
            ['sourceId' => 'srccorrection', 'originalSha256' => self::HASH, 'version' => 1],
        ]);
        $this->assertSame(1, preg_match('/\A<\?xml[^\n]*\n<\?OFX[^\n]*\n<!-- ([^\n]*) -->\n<OFX>/', $file, $m));
        $this->assertSame(2, preg_match_all('/; source=(\S+); original-sha256=([0-9a-f]{64}); correction-version=(\d+)/',
            $m[1], $found, PREG_SET_ORDER));
        $this->assertSame(['srcoriginal', self::HASH, '0'], array_slice($found[0], 1));
        $this->assertSame(['srccorrection', self::HASH, '1'], array_slice($found[1], 1));
        $this->assertStringContainsString('source-status=preserved', $file);
        $this->assertStringNotContainsString('source_unpreserved', $file);
        // The standard STATUS message carries the same truthful provenance.
        $this->assertStringContainsString('<MESSAGE>Derived by LibreFinance from imported evidence; not issued by a bank; source=srcoriginal',
            $file);
        // The parser still reads every row and invents no checkpoint.
        $parsed = OfxStatementParser::parse($file, 2, 'BRL');
        $this->assertCount(3, $parsed['rows']);
        $this->assertNull($parsed['ledgerBalance']);
    }

    public function testManySourcesAreNotCappedSeparatelyFromTheFileLimits(): void {
        foreach ([20, 21, 60] as $count) {
            $sources = [];
            for ($i = 0; $i < $count; ++$i) {
                $sources[] = ['sourceId' => 'src' . $i, 'originalSha256' => self::HASH, 'version' => 0];
            }
            $file = self::export([], $sources);
            $this->assertSame($count, substr_count(explode("\n", $file)[2], '; source=src'), (string)$count);
            $this->assertCount(3, OfxStatementParser::parse($file, 2, 'BRL')['rows']);
        }
        // The byte limit still bounds the finished file.
        $sources = [];
        for ($i = 0; $i < 1500; ++$i) {
            $sources[] = ['sourceId' => 'src' . $i, 'originalSha256' => self::HASH, 'version' => 0];
        }
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('export_too_large');
        self::export([], $sources);
    }

    public function testMixedScopeIsMarkedUnpreservedNotVerified(): void {
        $file = self::export([], [['sourceId' => 'srcoriginal', 'originalSha256' => self::HASH, 'version' => 0]], true);
        $this->assertStringContainsString('source-status=source_unpreserved', $file);
    }

    public function testOtherPrecisionsAreExactDecimalText(): void {
        foreach ([[0, 'JPY', -5, '-5'], [3, 'KWD', 1, '0.001'], [3, 'KWD', -1234, '-1.234']] as [$precision, $currency, $minor, $text]) {
            $file = OfxStatementExporter::export([
                ['external_id' => 'p1', 'booking_date' => '2026-11-20', 'amount_minor' => $minor, 'description' => 'Synthetic'],
            ], $currency, $precision, '2026-11-01', '2026-11-30', self::TIME);
            $this->assertStringContainsString('<TRNAMT>' . $text . '</TRNAMT>', $file);
            $this->assertSame($minor, OfxStatementParser::parse($file, $precision, $currency)['rows'][0]['amount_minor']);
        }
    }

    /** @return array<string,array{0:list<array<string,mixed>>}> */
    public static function unrepresentableRows(): array {
        $row = ['external_id' => 'ok', 'booking_date' => '2026-11-20', 'amount_minor' => 100, 'description' => 'Synthetic'];
        return [
            'no rows' => [[]],
            'zero amount' => [[array_replace($row, ['amount_minor' => 0])]],
            'oversized amount' => [[array_replace($row, ['amount_minor' => 9000000000001])]],
            'float amount' => [[array_replace($row, ['amount_minor' => 1.5])]],
            'empty id' => [[array_replace($row, ['external_id' => ''])]],
            'padded id' => [[array_replace($row, ['external_id' => ' ok'])]],
            'control character' => [[array_replace($row, ['description' => "bad\x01"])]],
            'newline' => [[array_replace($row, ['description' => "bad\nline"])]],
            'nul byte' => [[array_replace($row, ['description' => "bad\0"])]],
            'delete character' => [[array_replace($row, ['external_id' => "bad\x7F"])]],
            'invalid utf-8' => [[array_replace($row, ['description' => "bad\xC3\x28"])]],
            'long memo' => [[array_replace($row, ['description' => str_repeat('x', 256)])]],
            'bad date' => [[array_replace($row, ['booking_date' => '2026-02-30'])]],
            'year zero' => [[array_replace($row, ['booking_date' => '0000-01-01'])]],
            'duplicate id' => [[$row, $row]],
        ];
    }

    #[DataProvider('unrepresentableRows')]
    public function testRejectsUnrepresentableValuesWithStableCodeOnly(array $rows): void {
        try {
            OfxStatementExporter::export($rows, 'BRL', 2, '2026-11-01', '2026-11-30', self::TIME);
            $this->fail('expected rejection');
        } catch (DomainException $e) {
            $this->assertSame('export_unrepresentable', $e->getMessage());
        }
    }

    public function testRejectsTooManyRowsAndTooManyBytesWithoutRowData(): void {
        $rows = [];
        for ($i = 0; $i < 501; ++$i) {
            $rows[] = ['external_id' => 'secret-id-' . $i, 'booking_date' => '2026-11-20',
                'amount_minor' => 100, 'description' => 'Synthetic'];
        }
        try {
            self::export($rows);
            $this->fail('expected rejection');
        } catch (DomainException $e) {
            $this->assertSame('export_too_large', $e->getMessage());
        }
        // 500 rows of maximal text exceed the 262144-byte parser limit.
        $rows = [];
        for ($i = 0; $i < 500; ++$i) {
            $rows[] = ['external_id' => 'id-' . $i, 'booking_date' => '2026-11-20',
                'amount_minor' => 100, 'description' => str_repeat('é', 255)];
        }
        try {
            self::export($rows);
            $this->fail('expected rejection');
        } catch (DomainException $e) {
            $this->assertSame('export_too_large', $e->getMessage());
            $this->assertStringNotContainsString('id-', $e->getMessage());
        }
    }

    public function testExactlyFiveHundredRowsRoundTrip(): void {
        $rows = [];
        for ($i = 0; $i < 500; ++$i) {
            $rows[] = ['external_id' => 'id-' . $i, 'booking_date' => '2026-11-20',
                'amount_minor' => $i + 1, 'description' => 'Synthetic'];
        }
        $this->assertCount(500, OfxStatementParser::parse(self::export($rows), 2, 'BRL')['rows']);
    }

    public function testRejectsInvalidScopeCurrencyAndProvenance(): void {
        $bad = [
            fn() => OfxStatementExporter::export(self::rows(), 'BRL', 2, '2026-13-01', '2026-11-30', self::TIME),
            fn() => OfxStatementExporter::export(self::rows(), 'BRL', 2, '2026-12-01', '2026-11-01', self::TIME),
            fn() => OfxStatementExporter::export(self::rows(), 'brl', 2, '2026-11-01', '2026-11-30', self::TIME),
            fn() => OfxStatementExporter::export(self::rows(), 'BRL', 4, '2026-11-01', '2026-11-30', self::TIME),
            fn() => OfxStatementExporter::export(self::rows(), 'BRL', 2, '2026-11-01', '2026-11-30', 'now'),
            fn() => self::export([], [['sourceId' => 'bad id --', 'originalSha256' => self::HASH, 'version' => 0]]),
            fn() => self::export([], [['sourceId' => 'src', 'originalSha256' => 'not-a-hash', 'version' => 0]]),
            fn() => self::export([], [['sourceId' => 'src', 'originalSha256' => self::HASH, 'version' => -1]]),
        ];
        foreach ($bad as $index => $run) {
            try {
                $run();
                $this->fail('expected rejection ' . $index);
            } catch (DomainException $e) {
                $this->assertSame('export_unrepresentable', $e->getMessage(), (string)$index);
            }
        }
    }

    public function testParserStillRejectsDoctypeAfterTheProvenanceComment(): void {
        $file = str_replace('<OFX>', '<!DOCTYPE x [<!ENTITY a "b">]><OFX>', self::export());
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_ofx');
        OfxStatementParser::parse($file, 2, 'BRL');
    }
}
