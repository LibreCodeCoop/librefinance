<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Catalog;

use DomainException;
use NumberFormatter;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;

/** What a person may write on the public page, and the only shape in which an item leaves the workspace. */
final class PublicPageRules {
    public const CONTACTS = ['none', 'email', 'phone', 'website'];
    public const MAX_SEARCH = 80;

    public static function title(string $title): string {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 120 || preg_match('/[\p{Cc}\p{Cf}]/u', $title) !== 0) {
            throw new DomainException('invalid_catalog_title');
        }
        return $title;
    }

    /** @return ?string the contact as it will be shown; null without one */
    public static function contact(string $kind, string $value): ?string {
        $value = trim($value);
        $valid = match ($kind) {
            'none' => true,
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false && strlen($value) <= 190,
            'phone' => preg_match('/^\+?[0-9][0-9 ()-]{5,29}$/D', $value) === 1,
            // Never a script or a local address scheme: it becomes a link.
            'website' => strlen($value) <= 190 && filter_var($value, FILTER_VALIDATE_URL) !== false && preg_match('~^https://[^\s"<>\\\\@]+$~iD', $value) === 1,
            default => false,
        };
        if (!$valid) {
            throw new DomainException('invalid_catalog_contact');
        }
        return $kind === 'none' ? null : $value;
    }

    public static function contactLink(string $kind, string $value): string {
        return match ($kind) {
            'email' => 'mailto:' . $value,
            'phone' => 'tel:' . preg_replace('/[^0-9+]/', '', $value),
            default => $value,
        };
    }

    /** What a visitor may ask for: anything else is ignored, never an error that tells something. */
    public static function search(string $search): string {
        return mb_check_encoding($search, 'UTF-8') ? mb_substr(trim((string)preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $search)), 0, self::MAX_SEARCH) : '';
    }

    /** The largest price of the catalog keeps its cents in a float, which is only used to write it. */
    public static function price(int $minor, string $currency, string $locale): string {
        $digits = CurrencyMetadata::readMetadata($currency)['currencyPrecision'] ?? 2;
        $format = new NumberFormatter($locale, NumberFormatter::CURRENCY);
        $text = $format->formatCurrency($minor / 10 ** $digits, $currency);
        return $text === false ? $currency : $text;
    }

    /**
     * An item as a visitor gets it. Each field is named here, so a new column of the item is never published by accident.
     *
     * @param array<string,mixed> $row
     * @return array{ref:string,name:string,kind:string,description:string,unit:string,priceMinor:?int,currency:string,hasImage:bool}
     */
    public static function item(array $row, bool $showPrices): array {
        return ['ref' => (string)$row['public_ref'], 'name' => (string)$row['name'], 'kind' => $row['kind'] === 'service' ? 'service' : 'product',
            'description' => trim((string)$row['description']), 'unit' => (string)($row['unit_label'] ?? ''),
            'priceMinor' => $showPrices && $row['sale_price_minor'] !== null ? (int)$row['sale_price_minor'] : null,
            'currency' => (string)$row['currency'], 'hasImage' => $row['logo_version'] !== null];
    }
}
