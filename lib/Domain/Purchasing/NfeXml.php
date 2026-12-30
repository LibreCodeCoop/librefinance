<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Purchasing;

use DomainException;
use DOMDocument;
use DOMElement;

/**
 * Strict, bounded reader of authorized NF-e and NFC-e files (nfeProc) and of their cancellation events
 * (procEventoNFe).
 *
 * The file is untrusted: any DTD is refused, nothing is fetched and entities are never expanded. The digital
 * signature is not verified and the tax authority is not asked: this reads what the file says.
 */
final class NfeXml {
    public const MAX_BYTES = 2097152;
    private const NS = 'http://www.portalfiscal.inf.br/nfe';
    /** Authorized, and authorized after the deadline. */
    private const AUTHORIZED = ['100', '150'];
    /** Event registered and linked, registered without a link, and cancellation after the deadline. */
    private const REGISTERED = ['135', '136', '155'];
    /** Cancelled, and cancelled by substitution (NFC-e only). */
    private const CANCELLATIONS = ['110111', '110112'];

    /**
     * @return array{type:'cancellation',key:string}|array{type:'invoice',key:string,model:string,series:int,number:int,issuedOn:string,
     *     issuer:array{taxId:string,name:string},recipientTaxId:?string,totalMinor:int,
     *     items:list<array{code:string,description:string,unit:string,quantity:string,netMinor:int}>,
     *     installments:list<array{dueOn:string,minor:int}>}
     */
    public static function parse(string $bytes): array {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new DomainException('supplier_invoice_too_large');
        }
        $root = self::load($bytes)->documentElement;
        if ($root === null || $root->namespaceURI !== self::NS) {
            throw new DomainException('supplier_invoice_format');
        }
        return match ($root->localName) {
            'nfeProc' => self::invoice($root),
            'procEventoNFe' => self::cancellation($root),
            // The bare NFe has no authorization: it may never have been accepted.
            'NFe' => throw new DomainException('supplier_invoice_not_authorized'),
            default => throw new DomainException('supplier_invoice_format'),
        };
    }

    /** The check digit of an access key; a CNPJ inside it may have letters. */
    public static function validKey(string $key): bool {
        if (preg_match('/^[0-9]{6}[0-9A-Z]{12}[0-9]{26}$/D', $key) !== 1) {
            return false;
        }
        $sum = 0;
        for ($i = 42, $weight = 2; $i >= 0; --$i, $weight = $weight === 9 ? 2 : $weight + 1) {
            $sum += (ord($key[$i]) - 48) * $weight;
        }
        $digit = 11 - $sum % 11;
        return (int)$key[43] === ($digit > 9 ? 0 : $digit);
    }

    private static function load(string $bytes): DOMDocument {
        if ($bytes === '' || preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $bytes) === 1) {
            throw new DomainException('supplier_invoice_format');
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
            throw new DomainException('supplier_invoice_format');
        }
        return $document;
    }

    /** @return array{type:'cancellation',key:string} */
    private static function cancellation(DOMElement $root): array {
        $key = self::need($root, 'evento/infEvento/chNFe');
        if (!in_array(self::need($root, 'evento/infEvento/tpEvento'), self::CANCELLATIONS, true)) {
            throw new DomainException('supplier_invoice_event');
        }
        if (!self::validKey($key) || self::need($root, 'retEvento/infEvento/chNFe') !== $key) {
            throw new DomainException('supplier_invoice_inconsistent');
        }
        if (!in_array(self::need($root, 'retEvento/infEvento/cStat'), self::REGISTERED, true)) {
            throw new DomainException('supplier_invoice_not_authorized');
        }
        self::production($root, 'evento/infEvento/tpAmb');
        return ['type' => 'cancellation', 'key' => $key];
    }

    /** @return array<string,mixed> */
    private static function invoice(DOMElement $root): array {
        $info = self::one($root, 'NFe/infNFe') ?? throw new DomainException('supplier_invoice_format');
        $key = substr($info->getAttribute('Id'), 3);
        $model = self::need($info, 'ide/mod');
        $number = self::integer(self::need($info, 'ide/nNF'));
        $series = self::integer(self::need($info, 'ide/serie'));
        if (!str_starts_with($info->getAttribute('Id'), 'NFe') || !self::validKey($key)
            || self::need($root, 'protNFe/infProt/chNFe') !== $key || substr($key, 20, 2) !== $model
            || (int)substr($key, 22, 3) !== $series || (int)substr($key, 25, 9) !== $number) {
            throw new DomainException('supplier_invoice_inconsistent');
        }
        if (!in_array(self::need($root, 'protNFe/infProt/cStat'), self::AUTHORIZED, true)) {
            throw new DomainException('supplier_invoice_not_authorized');
        }
        self::production($info, 'ide/tpAmb');
        // Goods that leave the supplier, in an ordinary or complementary invoice. A return or an adjustment is not a bill.
        if (!in_array($model, ['55', '65'], true) || self::need($info, 'ide/tpNF') !== '1' || !in_array(self::need($info, 'ide/finNFe'), ['1', '2'], true)) {
            throw new DomainException('supplier_invoice_kind');
        }
        $items = [];
        foreach (self::all($info, 'det') as $detail) {
            if ((self::text($detail, 'prod/indTot') ?? '1') !== '1') {
                continue; // Shown on the invoice, but not part of its total.
            }
            $items[] = ['code' => self::words(self::need($detail, 'prod/cProd'), 60), 'description' => self::words(self::need($detail, 'prod/xProd'), 200),
                'unit' => self::words(self::need($detail, 'prod/uCom'), 6), 'quantity' => self::quantity(self::need($detail, 'prod/qCom')),
                'netMinor' => self::minor(self::need($detail, 'prod/vProd')) - self::minor(self::text($detail, 'prod/vDesc') ?? '0')];
        }
        $installments = [];
        foreach (self::all($info, 'cobr') as $charge) {
            foreach (self::all($charge, 'dup') as $part) {
                $due = self::text($part, 'dVenc');
                if ($due !== null) {
                    $installments[] = ['dueOn' => self::day($due), 'minor' => self::minor(self::need($part, 'vDup'))];
                }
            }
        }
        $total = self::minor(self::need($info, 'total/ICMSTot/vNF'));
        if ($total < 1) {
            throw new DomainException('supplier_invoice_kind');
        }
        return ['type' => 'invoice', 'key' => $key, 'model' => $model, 'series' => $series, 'number' => $number,
            'issuedOn' => self::day(substr(self::need($info, 'ide/dhEmi'), 0, 10)),
            'issuer' => ['taxId' => self::taxId($info, 'emit') ?? throw new DomainException('supplier_invoice_format'),
                'name' => self::words(self::need($info, 'emit/xNome'), 160)],
            'recipientTaxId' => self::taxId($info, 'dest'), 'totalMinor' => $total, 'items' => $items, 'installments' => $installments];
    }

    private static function production(DOMElement $from, string $path): void {
        if (self::need($from, $path) !== '1') {
            throw new DomainException('supplier_invoice_test');
        }
    }

    private static function taxId(DOMElement $info, string $party): ?string {
        $value = self::text($info, $party . '/CNPJ') ?? self::text($info, $party . '/CPF');
        if ($value !== null && preg_match('/^(?:[0-9]{11}|[0-9A-Z]{12}[0-9]{2})$/D', $value) !== 1) {
            throw new DomainException('supplier_invoice_format');
        }
        return $value;
    }

    private static function integer(string $value): int {
        return preg_match('/^[0-9]{1,9}$/D', $value) === 1 ? (int)$value : throw new DomainException('supplier_invoice_format');
    }

    private static function quantity(string $value): string {
        if (preg_match('/^[0-9]{1,11}(?:\.[0-9]{1,4})?$/D', $value) !== 1) {
            throw new DomainException('supplier_invoice_format');
        }
        [$whole, $decimals] = explode('.', $value . '.');
        $decimals = rtrim($decimals, '0');
        return (ltrim($whole, '0') ?: '0') . ($decimals === '' ? '' : '.' . $decimals);
    }

    /** Reais with up to two decimals, never through a float. */
    private static function minor(string $value): int {
        if (preg_match('/^([0-9]{1,13})(?:\.([0-9]{1,2}))?$/D', $value, $m) !== 1) {
            throw new DomainException('supplier_invoice_format');
        }
        return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
    }

    private static function day(string $value): string {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $d) !== 1 || !checkdate((int)$d[2], (int)$d[3], (int)$d[1])) {
            throw new DomainException('supplier_invoice_format');
        }
        return $value;
    }

    /** One visible line, without control or invisible format characters. */
    private static function words(string $value, int $length): string {
        $value = trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $value));
        return $value === '' ? '-' : mb_substr($value, 0, $length);
    }

    private static function need(DOMElement $from, string $path): string {
        return self::text($from, $path) ?? throw new DomainException('supplier_invoice_format');
    }

    private static function text(DOMElement $from, string $path): ?string {
        $value = trim(self::one($from, $path)?->textContent ?? '');
        return $value === '' ? null : $value;
    }

    private static function one(DOMElement $from, string $path): ?DOMElement {
        foreach (explode('/', $path) as $name) {
            $from = self::all($from, $name)[0] ?? null;
            if ($from === null) {
                return null;
            }
        }
        return $from;
    }

    /** @return list<DOMElement> */
    private static function all(DOMElement $from, string $name): array {
        $found = [];
        for ($node = $from->firstChild; $node !== null; $node = $node->nextSibling) {
            if ($node instanceof DOMElement && $node->localName === $name && $node->namespaceURI === self::NS) {
                $found[] = $node;
            }
        }
        return $found;
    }
}
