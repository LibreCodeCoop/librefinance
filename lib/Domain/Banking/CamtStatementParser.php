<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use DOMDocument;
use DOMElement;

/**
 * Strict, bounded reader of ISO 20022 end-of-day statements (camt.053.001.xx).
 *
 * The file is untrusted: any DTD is refused, nothing is fetched, and entities are never expanded. One booked
 * entry is one row, as it hits the balance; a batch entry is not split. Pending entries are ignored.
 */
final class CamtStatementParser {
    public const MAX_BYTES = 2097152;

    /**
     * @return array{account:string,currency:string,openingMinor:int,closingMinor:int,from:?string,through:?string,
     *     rows:list<array{id:string,date:string,value_date:?string,amount_minor:int,description:string}>}
     */
    public static function parse(string $bytes, string $currency, int $precision): array {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new DomainException('statement_too_large');
        }
        $root = self::load($bytes)->documentElement;
        if ($root === null || $root->localName !== 'Document'
            || preg_match('/^urn:iso:std:iso:20022:tech:xsd:camt\.053\.001\.\d{2}$/D', (string)$root->namespaceURI) !== 1) {
            throw new DomainException('unsupported_bank_import_format');
        }
        $pages = [];
        foreach (self::all($root, 'BkToCstmrStmt') as $message) {
            foreach (self::all($message, 'Stmt') as $statement) {
                $pages[] = self::page($statement, $currency, $precision);
            }
        }
        return StatementPages::assemble('camt', $pages);
    }

    private static function load(string $bytes): DOMDocument {
        if ($bytes === '' || preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $bytes) === 1) {
            throw new DomainException('invalid_statement_file');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            // No LIBXML_NOENT, DTDLOAD or PARSEHUGE: no expansion, no external subset, native depth and size limits.
            $loaded = $document->loadXML($bytes, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        // Also catches a DTD the byte check cannot see, such as one in UTF-16.
        if (!$loaded || $document->doctype !== null) {
            throw new DomainException('invalid_statement_file');
        }
        return $document;
    }

    /** @return array<string,mixed> */
    private static function page(DOMElement $statement, string $currency, int $precision): array {
        $account = self::text($statement, 'Acct/Id/IBAN') ?? self::text($statement, 'Acct/Id/Othr/Id');
        if ($account === null) {
            throw new DomainException('statement_accounts');
        }
        $declared = self::text($statement, 'Acct/Ccy');
        if ($declared !== null && $declared !== $currency) {
            throw new DomainException('bank_import_currency_mismatch');
        }
        [$opening, $closing] = self::balances($statement, $currency, $precision);
        $entries = [];
        $number = 0;
        foreach (self::all($statement, 'Ntry') as $entry) {
            ++$number;
            try {
                // The status is plain text up to version 07 and a code element from 08 on.
                $status = self::text($entry, 'Sts/Cd') ?? self::text($entry, 'Sts');
                if ($status === 'BOOK') {
                    $entries[] = self::entry($entry, $currency, $precision);
                } elseif (!in_array($status, ['PDNG', 'INFO', 'FUTR'], true)) {
                    throw new DomainException('invalid_statement_row');
                }
            } catch (DomainException $e) {
                throw new StatementParseException($e, $number);
            }
        }
        return ['account' => $account, 'currency' => $currency, 'openingMinor' => $opening['minor'],
            'closingMinor' => $closing['minor'], 'entries' => $entries,
            'from' => self::date($statement, 'FrToDt/FrDtTm') ?? $opening['date'],
            'through' => self::date($statement, 'FrToDt/ToDtTm') ?? $closing['date']];
    }

    /**
     * Booked balances that start and end the page. An intermediate page of a split statement may carry interim
     * booked balances (ITBD) instead, in the order start, end.
     *
     * @return array{0:array{minor:int,date:?string},1:array{minor:int,date:?string}}
     */
    private static function balances(DOMElement $statement, string $currency, int $precision): array {
        $found = [];
        $interim = [];
        foreach (self::all($statement, 'Bal') as $balance) {
            $code = self::text($balance, 'Tp/CdOrPrtry/Cd');
            if (!in_array($code, ['OPBD', 'PRCD', 'CLBD', 'ITBD'], true)) {
                continue; // Available, forward and proprietary balances do not bound the booked entries.
            }
            $value = ['minor' => self::signed($balance, $currency, $precision),
                'date' => self::date($balance, 'Dt/Dt') ?? self::date($balance, 'Dt/DtTm')
                    ?? throw new DomainException('invalid_statement_date')];
            if ($code === 'ITBD') {
                $interim[] = $value;
            } elseif (isset($found[$code])) {
                throw new DomainException('statement_balance_mismatch');
            } else {
                $found[$code] = $value;
            }
        }
        // The previous closing balance may stand for the opening one; when both come they must agree. Its date
        // is the day before the period, so it says nothing about where the statement starts.
        if (isset($found['OPBD'], $found['PRCD']) && $found['OPBD']['minor'] !== $found['PRCD']['minor']) {
            throw new DomainException('statement_balance_mismatch');
        }
        $previous = isset($found['PRCD']) ? ['date' => null] + $found['PRCD'] : null;
        $opening = $found['OPBD'] ?? $previous ?? array_shift($interim);
        $closing = $found['CLBD'] ?? array_pop($interim);
        if ($opening === null || $closing === null) {
            throw new DomainException('statement_balance_missing');
        }
        return [$opening, $closing];
    }

    /** @return array{date:string,valueDate:?string,amountMinor:int,reference:string,description:string} */
    private static function entry(DOMElement $entry, string $currency, int $precision): array {
        $value = self::date($entry, 'ValDt/Dt') ?? self::date($entry, 'ValDt/DtTm');
        $date = self::date($entry, 'BookgDt/Dt') ?? self::date($entry, 'BookgDt/DtTm') ?? $value
            ?? throw new DomainException('invalid_statement_date');
        $details = [];
        foreach (self::all($entry, 'NtryDtls') as $group) {
            array_push($details, ...self::all($group, 'TxDtls'));
        }
        $single = count($details) === 1 ? $details[0] : null;
        $reference = self::text($entry, 'AcctSvcrRef')
            ?? ($single === null ? null : self::text($single, 'Refs/AcctSvcrRef')) ?? '';
        return ['date' => $date, 'valueDate' => $value,
            'amountMinor' => self::signed($entry, $currency, $precision),
            'reference' => $reference, 'description' => self::describe($entry, $single, count($details))];
    }

    private static function describe(DOMElement $entry, ?DOMElement $single, int $details): string {
        $parts = [];
        if ($single !== null) {
            // The other side of the movement: who paid a credit, or who received a debit.
            $side = self::text($entry, 'CdtDbtInd') === 'CRDT' ? 'Dbtr' : 'Cdtr';
            $parts[] = self::text($single, 'RltdPties/' . $side . '/Pty/Nm')
                ?? self::text($single, 'RltdPties/' . $side . '/Nm');
            foreach (self::all($single, 'RmtInf') as $remittance) {
                foreach (self::all($remittance, 'Ustrd') as $line) {
                    $parts[] = $line->textContent;
                }
            }
        }
        $text = StatementPages::text(implode(' ', array_filter($parts, static fn($part) => $part !== null)));
        foreach (['AddtlNtryInf', 'AcctSvcrRef', 'NtryRef', 'BkTxCd/Prtry/Cd', 'BkTxCd/Domn/Cd'] as $fallback) {
            if ($text !== '') {
                break;
            }
            $text = StatementPages::text((string)self::text($entry, $fallback));
        }
        $count = $details > 1 ? $details : (int)self::text($entry, 'NtryDtls/Btch/NbOfTxs');
        if ($count > 1) {
            $text = StatementPages::text(mb_substr($text, 0, 240) . ' (' . $count . 'x)');
        }
        return $text !== '' ? $text : '-';
    }

    /**
     * Amount with the sign of CdtDbtInd, which already is the direction of the entry itself: a reversed debit
     * comes as CRDT with RvslInd, so the reversal mark never flips it again.
     */
    private static function signed(DOMElement $parent, string $currency, int $precision): int {
        $amount = self::first($parent, 'Amt');
        if ($amount === null) {
            throw new DomainException('invalid_statement_amount');
        }
        if ($amount->getAttribute('Ccy') !== $currency) {
            throw new DomainException('bank_import_currency_mismatch');
        }
        $minor = StatementPages::minor(trim($amount->textContent), $precision);
        return match (self::text($parent, 'CdtDbtInd')) {
            'CRDT' => $minor,
            'DBIT' => -$minor,
            default => throw new DomainException('invalid_statement_row'),
        };
    }

    private static function date(DOMElement $parent, string $path): ?string {
        $value = self::text($parent, $path);
        if ($value === null) {
            return null;
        }
        // The bank's own calendar day; a time or offset never moves it.
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:T[0-9:.]+)?(?:Z|[+-]\d{2}:\d{2})?$/D', $value, $m) !== 1
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new DomainException('invalid_statement_date');
        }
        return $m[1] . '-' . $m[2] . '-' . $m[3];
    }

    private static function text(DOMElement $parent, string $path): ?string {
        $node = self::first($parent, $path);
        if ($node === null) {
            return null;
        }
        $value = trim($node->textContent);
        return $value === '' ? null : $value;
    }

    private static function first(DOMElement $parent, string $path): ?DOMElement {
        foreach (explode('/', $path) as $name) {
            $parent = self::all($parent, $name)[0] ?? null;
            if ($parent === null) {
                return null;
            }
        }
        return $parent;
    }

    /** @return list<DOMElement> Direct children only: a nested element never answers for its parent. */
    private static function all(DOMElement $parent, string $name): array {
        $found = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $name) {
                $found[] = $child;
            }
        }
        return $found;
    }
}
