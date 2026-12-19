<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

/**
 * Check-digit validation of Brazilian tax ids given without punctuation:
 * CPF (11 digits) and CNPJ (14 characters: 12 digits or, since July 2026,
 * uppercase letters, followed by 2 check digits). Money must never leave for
 * a mistyped id, so a wrong check digit is rejected before any bank call.
 */
final class BrazilianTaxId {
    private function __construct() {
    }

    public static function isValid(string $taxId): bool {
        return self::isCpf($taxId) || self::isCnpj($taxId);
    }

    public static function isCpf(string $cpf): bool {
        if (!preg_match('/^[0-9]{11}$/D', $cpf) || preg_match('/^(\d)\1{10}$/D', $cpf)) {
            return false;
        }
        foreach ([9, 10] as $length) {
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int)$cpf[$i] * ($length + 1 - $i);
            }
            $digit = ($sum * 10) % 11 % 10;
            if ($digit !== (int)$cpf[$length]) {
                return false;
            }
        }
        return true;
    }

    public static function isCnpj(string $cnpj): bool {
        if (!preg_match('/^[0-9A-Z]{12}[0-9]{2}$/D', $cnpj) || preg_match('/^(\d)\1{13}$/D', $cnpj)) {
            return false;
        }
        foreach ([12, 13] as $length) {
            $sum = 0;
            $weight = $length - 7;
            for ($i = 0; $i < $length; $i++) {
                $sum += (ord($cnpj[$i]) - 48) * $weight;
                $weight = $weight === 2 ? 9 : $weight - 1;
            }
            $rest = $sum % 11;
            $digit = $rest < 2 ? 0 : 11 - $rest;
            if ($digit !== (int)$cnpj[$length]) {
                return false;
            }
        }
        return true;
    }
}
