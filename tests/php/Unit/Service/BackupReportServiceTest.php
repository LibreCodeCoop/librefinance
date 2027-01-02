<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\Service\BackupReportService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BackupReportServiceTest extends TestCase {
    private const NOW = 1800000000;

    /** @return iterable<string,array{string,?string,int,string}> */
    public static function states(): iterable {
        yield 'nothing reported' => ['backup', null, 0, 'missing'];
        yield 'recent success' => ['backup', 'success', 7, 'reported'];
        yield 'old backup' => ['backup', 'success', 8, 'old'];
        yield 'a restore test lasts longer' => ['restore-test', 'success', 180, 'reported'];
        yield 'old restore test' => ['restore-test', 'success', 181, 'old'];
        yield 'failed now' => ['backup', 'failed', 0, 'failed'];
        yield 'failed long ago is still failed' => ['backup', 'failed', 90, 'failed'];
        yield 'partial' => ['backup', 'partial', 0, 'partial'];
    }

    #[DataProvider('states')]
    public function testStateComesFromTheLastReport(string $kind, ?string $result, int $days, string $state): void {
        $last = $result === null ? null : ['at' => self::NOW - $days * 86400, 'result' => $result, 'tool' => 'x'];
        self::assertSame($state, BackupReportService::state($kind, $last, self::NOW));
    }

    public function testAValidReportKeepsOnlyKnownFields(): void {
        self::assertSame(['at' => self::NOW, 'result' => 'success', 'tool' => 'restic 0.20.0 (nightly)'],
            BackupReportService::validate('backup', 'success', ' restic 0.20.0 (nightly) ', self::NOW, self::NOW));
    }

    /** @return iterable<string,array{string,string,string,int,string}> */
    public static function invalid(): iterable {
        yield 'unknown kind' => ['snapshot', 'success', 'x', self::NOW, 'invalid_backup_report_kind'];
        yield 'unknown result' => ['backup', 'ok', 'x', self::NOW, 'invalid_backup_report_result'];
        yield 'no tool' => ['backup', 'success', '', self::NOW, 'invalid_backup_report_tool'];
        yield 'a path' => ['backup', 'success', '/srv/backup', self::NOW, 'invalid_backup_report_tool'];
        yield 'an address with a credential' => ['backup', 'success', 'user:pass@host', self::NOW, 'invalid_backup_report_tool'];
        yield 'too long' => ['backup', 'success', str_repeat('x', 61), self::NOW, 'invalid_backup_report_tool'];
        yield 'in the future' => ['backup', 'success', 'x', self::NOW + 301, 'invalid_backup_report_time'];
        yield 'not a real time' => ['backup', 'success', 'x', 0, 'invalid_backup_report_time'];
    }

    #[DataProvider('invalid')]
    public function testAnInvalidReportIsRefused(string $kind, string $result, string $tool, int $at, string $error): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($error);
        BackupReportService::validate($kind, $result, $tool, $at, self::NOW);
    }
}
