<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use OCA\LibreFinance\Domain\Reports\ReportCsv;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReportCsv::class)]
final class ReportCsvTest extends TestCase {
    public function testAmountsStayNumbersAndTextIsNeverAFormula(): void {
        self::assertSame("\u{FEFF}Item,-12.30,7\r\n'=1+1,'-cmd,'+55 11\r\n\"a,b\",\"say \"\"x\"\"\",\r\n",
            ReportCsv::build([['Item', '-12.30', 7], ['=1+1', '-cmd', '+55 11'], ['a,b', 'say "x"', null]]));
    }
}
