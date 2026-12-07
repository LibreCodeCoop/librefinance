<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;

/**
 * Pure serializer of normalized bank evidence into a derived OFX 2.x subset.
 *
 * Profile: XML prolog, OFX processing instruction (VERSION 220), SIGNONMSGSRSV1
 * with a STATUS message and BANKMSGSRSV1 / STMTTRNRS / STMTRS carrying CURDEF and
 * one BANKTRANLIST (DTSTART, DTEND, STMTTRN rows). It deliberately emits NO
 * FI/ORG/FID, BANKID, ACCTID, LEDGERBAL or AVAILBAL: the product never holds
 * those facts as verified data, so an unknown checkpoint stays absent. The file
 * is marked as derived and is never presented as issued by a bank.
 *
 * Errors are stable codes only; no row data ever appears in a message.
 */
final class OfxStatementExporter {
    public const MAX_BYTES = 262144;
    public const MAX_ROWS = 500;
    public const DERIVED_NOTICE = 'Derived by LibreFinance from imported evidence; not issued by a bank';
    private const MAX_MINOR = 9000000000000;

    /**
     * @param list<array{external_id:string,booking_date:string,amount_minor:int,description:string}> $rows
     * @param string $serverTime UTC YYYYMMDDHHMMSS stamp of generation
     * @param list<array{sourceId:string,originalSha256:string,version:int}> $sources
     *        Preserved-original metadata actually known; version 0 is the original,
     *        n >= 1 the n-th correction. Nothing is invented when empty.
     * @param bool $unpreserved True when some row has no preserved original source
     */
    public static function export(array $rows, string $currency, int $precision,
        string $from, string $through, string $serverTime, array $sources = [],
        bool $unpreserved = false): string {
        if ($precision < 0 || $precision > 3 || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1
            || preg_match('/\A\d{14}\z/', $serverTime) !== 1) {
            throw new DomainException('export_unrepresentable');
        }
        if ($rows === []) {
            throw new DomainException('export_unrepresentable');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new DomainException('export_too_large');
        }
        $period = [];
        foreach ([$from, $through] as $date) {
            $period[] = self::compactDate($date);
        }
        if ($period[0] > $period[1]) {
            throw new DomainException('export_unrepresentable');
        }
        $mark = self::DERIVED_NOTICE;
        $comment = 'derived-by=LibreFinance; not issued by a bank';
        // No separate source cap: the provenance block is bounded by the
        // 500-row and MAX_BYTES limits enforced on the finished file below.
        $meta = '';
        foreach ($sources as $source) {
            if (preg_match('/\A[A-Za-z0-9_.:]{1,64}\z/D', (string)($source['sourceId'] ?? '')) !== 1
                || preg_match('/\A[0-9a-f]{64}\z/D', (string)($source['originalSha256'] ?? '')) !== 1
                || !is_int($source['version'] ?? null) || $source['version'] < 0
                || $source['version'] > 9999) {
                throw new DomainException('export_unrepresentable');
            }
            $meta .= '; source=' . $source['sourceId']
                . '; original-sha256=' . $source['originalSha256']
                . '; correction-version=' . $source['version'];
        }
        $meta .= '; source-status=' . ($unpreserved || $sources === [] ? 'source_unpreserved' : 'preserved');
        $comment .= $meta;
        $mark .= $meta;
        $lines = [];
        $seen = [];
        foreach ($rows as $row) {
            $id = (string)$row['external_id'];
            $memo = (string)$row['description'];
            $minor = $row['amount_minor'];
            self::text($id);
            self::text($memo);
            if (!is_int($minor) || $minor === 0 || abs($minor) > self::MAX_MINOR) {
                throw new DomainException('export_unrepresentable');
            }
            if (isset($seen[$id])) {
                throw new DomainException('export_unrepresentable');
            }
            $seen[$id] = true;
            $posted = self::compactDate((string)$row['booking_date']);
            $abs = abs($minor);
            $amount = ($minor < 0 ? '-' : '') . intdiv($abs, 10 ** $precision)
                . ($precision > 0
                    ? '.' . str_pad((string)($abs % (10 ** $precision)), $precision, '0', STR_PAD_LEFT) : '');
            $line = '<STMTTRN><TRNTYPE>' . ($minor < 0 ? 'DEBIT' : 'CREDIT') . '</TRNTYPE><DTPOSTED>'
                . $posted . '</DTPOSTED><TRNAMT>' . $amount . '</TRNAMT><FITID>' . self::xml($id) . '</FITID>';
            // OFX NAME is limited to 32 characters; never truncate evidence.
            if (mb_strlen($memo) <= 32) {
                $line .= '<NAME>' . self::xml($memo) . '</NAME>';
            }
            $lines[] = $line . '<MEMO>' . self::xml($memo) . '</MEMO></STMTTRN>';
        }
        $content = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<?OFX OFXHEADER="200" VERSION="220" SECURITY="NONE" OLDFILEUID="NONE" NEWFILEUID="NONE"?>' . "\n"
            . '<!-- ' . $comment . ' -->' . "\n"
            . '<OFX><SIGNONMSGSRSV1><SONRS><STATUS><CODE>0</CODE><SEVERITY>INFO</SEVERITY>'
            . '<MESSAGE>' . self::xml(self::DERIVED_NOTICE) . '</MESSAGE></STATUS>'
            . '<DTSERVER>' . $serverTime . '</DTSERVER><LANGUAGE>ENG</LANGUAGE>'
            . '</SONRS></SIGNONMSGSRSV1><BANKMSGSRSV1><STMTTRNRS><TRNUID>0</TRNUID><STATUS><CODE>0</CODE>'
            . '<SEVERITY>INFO</SEVERITY><MESSAGE>' . self::xml($mark) . '</MESSAGE></STATUS>'
            . '<STMTRS><CURDEF>' . $currency . '</CURDEF><BANKTRANLIST>'
            . '<DTSTART>' . $period[0] . '</DTSTART><DTEND>' . $period[1] . '</DTEND>'
            . implode('', $lines) . '</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>' . "\n";
        if (strlen($content) > self::MAX_BYTES || !mb_check_encoding($content, 'UTF-8')) {
            throw new DomainException('export_too_large');
        }
        return $content;
    }

    private static function text(string $text): void {
        if ($text === '' || $text !== trim($text) || mb_strlen($text) > 255
            || !mb_check_encoding($text, 'UTF-8')
            || preg_match('/[\p{Cc}\x{FFFE}\x{FFFF}]/u', $text) !== 0) {
            throw new DomainException('export_unrepresentable');
        }
    }

    private static function compactDate(string $date): string {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $date, $p) !== 1
            || (int)$p[1] < 1 || !checkdate((int)$p[2], (int)$p[3], (int)$p[1])) {
            throw new DomainException('export_unrepresentable');
        }
        return $p[1] . $p[2] . $p[3];
    }

    private static function xml(string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
