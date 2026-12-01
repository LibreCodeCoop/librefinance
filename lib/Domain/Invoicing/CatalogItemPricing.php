<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;

/**
 * Pure validation and compatibility contract for catalog item units and
 * separately defined sale/purchase prices. Amounts are exact integer minor
 * units within the same bounds CatalogService applies to unit_price_minor.
 * Null (missing) and 0 (free) are distinct. A missing sale or purchase price
 * is never inferred from the legacy unit price or from each other.
 */
final class CatalogItemPricing {
    public const MAPPING_VERSION = 'catalog-item-pricing.v1';
    public const MAX_MINOR = 9000000000000;
    public const MAX_UNIT_CODE_LENGTH = 16;
    public const MAX_UNIT_LABEL_LENGTH = 40;

    /**
     * @param array<string,mixed> $input keys: kind, unit_price_minor (legacy, required),
     *   unit_code, unit_label, sale_price_minor, purchase_price_minor, active
     * @return array<string,mixed>
     */
    public static function normalize(array $input): array {
        $kind = $input['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, ['product', 'service'], true)) {
            throw new DomainException('invalid_item_kind');
        }
        $legacy = self::price($input['unit_price_minor'] ?? null, 'invalid_unit_price', false);
        $sale = self::price($input['sale_price_minor'] ?? null, 'invalid_sale_price', true);
        $purchase = self::price($input['purchase_price_minor'] ?? null, 'invalid_purchase_price', true);
        $active = $input['active'] ?? true;
        if (!is_bool($active)) {
            throw new DomainException('invalid_active');
        }
        return [
            'kind' => $kind,
            'unit_code' => self::unitCode($input['unit_code'] ?? null),
            'unit_label' => self::unitLabel($input['unit_label'] ?? null),
            'unit_price_minor' => $legacy,
            'sale_price_minor' => $sale,
            'purchase_price_minor' => $purchase,
            'active' => $active,
            'mapping' => [
                'version' => self::MAPPING_VERSION,
                'legacy_unit_price_field' => 'unit_price_minor',
                'legacy_unit_price_minor' => $legacy,
                'sale_price' => $sale === null ? 'missing' : 'explicit',
                'purchase_price' => $purchase === null ? 'missing' : 'explicit',
            ],
        ];
    }

    private static function price(mixed $value, string $error, bool $nullable): ?int {
        if ($value === null && $nullable) {
            return null;
        }
        if (!is_int($value) || $value < 0 || $value > self::MAX_MINOR) {
            throw new DomainException($error);
        }
        return $value;
    }

    private static function unitCode(mixed $value): ?string {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new DomainException('invalid_unit_code');
        }
        $code = strtoupper(trim($value));
        if ($code === '') {
            return null;
        }
        if (!preg_match('/^[A-Z0-9._-]{1,' . self::MAX_UNIT_CODE_LENGTH . '}$/', $code)) {
            throw new DomainException('invalid_unit_code');
        }
        return $code;
    }

    private static function unitLabel(mixed $value): ?string {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new DomainException('invalid_unit_label');
        }
        $label = trim($value);
        if ($label === '') {
            return null;
        }
        if (mb_strlen($label) > self::MAX_UNIT_LABEL_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $label)) {
            throw new DomainException('invalid_unit_label');
        }
        return $label;
    }
}
