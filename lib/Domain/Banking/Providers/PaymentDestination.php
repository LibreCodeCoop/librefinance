<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;

use InvalidArgumentException;

/**
 * Where an outbound payment goes. Exactly one shape per method:
 *  - pix_key: $keyType + $key (DICT key); every account field is null;
 *  - pix_account: Pix by bank data ("Pix manual"): $ispb, $branch, $account,
 *    $accountType, $holderName, $holderTaxId; $bankCode optional;
 *  - ted: same as pix_account plus a mandatory $bankCode (COMPE);
 *  - internal: transfer to another account of the connection's own bank;
 *    $ispb and $bankCode optional, the rest as pix_account.
 * Ids are digits without punctuation (a CNPJ may hold uppercase letters).
 * Invalid Pix keys throw invalid_pix_key, anything else invalid_payment_destination.
 */
final readonly class PaymentDestination {
    public const PIX_KEY = 'pix_key';
    public const PIX_ACCOUNT = 'pix_account';
    public const TED = 'ted';
    public const INTERNAL = 'internal';
    public const METHODS = [self::PIX_KEY, self::PIX_ACCOUNT, self::TED, self::INTERNAL];

    public const KEY_TYPES = ['cpf', 'cnpj', 'email', 'phone', 'evp'];
    public const ACCOUNT_TYPES = ['checking', 'savings', 'payment', 'salary'];
    public const ISPB_PATTERN = '/^[0-9]{8}$/D';
    public const PHONE_PATTERN = '/^\+55[1-9]{2}[0-9]{8,9}$/D';
    /** Keys are canonical: e-mail and EVP keys in lowercase, as the DICT stores them. */
    public const EVP_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
    /** DICT limit for e-mail keys. */
    public const EMAIL_MAX_LENGTH = 77;
    public const HOLDER_NAME_MAX_LENGTH = 140;

    public function __construct(
        public string $method,
        public ?string $keyType = null,
        public ?string $key = null,
        public ?string $ispb = null,
        public ?string $bankCode = null,
        public ?string $branch = null,
        public ?string $account = null,
        public ?string $accountDigit = null,
        public ?string $accountType = null,
        public ?string $holderName = null,
        public ?string $holderTaxId = null,
    ) {
        if ($method === self::PIX_KEY) {
            if ($ispb !== null || $bankCode !== null || $branch !== null || $account !== null
                || $accountDigit !== null || $accountType !== null || $holderName !== null || $holderTaxId !== null) {
                throw new InvalidArgumentException('invalid_payment_destination');
            }
            if ($keyType === null || $key === null || !self::isValidPixKey($keyType, $key)) {
                throw new InvalidArgumentException('invalid_pix_key');
            }
            return;
        }
        if (!in_array($method, self::METHODS, true) || $keyType !== null || $key !== null
            || ($method !== self::INTERNAL && $ispb === null)
            || ($method === self::TED && $bankCode === null)
            || ($ispb !== null && !preg_match(self::ISPB_PATTERN, $ispb))
            || ($bankCode !== null && !preg_match('/^[0-9]{3}$/D', $bankCode))
            || $branch === null || !preg_match('/^[0-9]{1,4}$/D', $branch)
            || $account === null || !preg_match('/^[0-9]{1,20}$/D', $account)
            || ($accountDigit !== null && !preg_match('/^[0-9A-Za-z]{1,2}$/D', $accountDigit))
            || !in_array($accountType, self::ACCOUNT_TYPES, true)
            || $holderName === null || !self::isValidName($holderName)
            || $holderTaxId === null || !BrazilianTaxId::isValid($holderTaxId)) {
            throw new InvalidArgumentException('invalid_payment_destination');
        }
    }

    public static function pixKey(string $keyType, string $key): self {
        return new self(self::PIX_KEY, $keyType, $key);
    }

    public static function isValidPixKey(string $keyType, string $key): bool {
        return match ($keyType) {
            'cpf' => BrazilianTaxId::isCpf($key),
            'cnpj' => BrazilianTaxId::isCnpj($key),
            'email' => strlen($key) <= self::EMAIL_MAX_LENGTH && $key === strtolower($key)
                && filter_var($key, FILTER_VALIDATE_EMAIL) !== false,
            'phone' => preg_match(self::PHONE_PATTERN, $key) === 1,
            'evp' => preg_match(self::EVP_PATTERN, $key) === 1,
            default => false,
        };
    }

    /** Printable, trimmed, 1-140 characters, no control characters. */
    public static function isValidName(string $name): bool {
        return $name === trim($name) && preg_match('/^[^\p{C}]{1,' . self::HOLDER_NAME_MAX_LENGTH . '}$/uD', $name) === 1;
    }

    public function isPix(): bool {
        return $this->method === self::PIX_KEY || $this->method === self::PIX_ACCOUNT;
    }

    /**
     * Display form that never shows the full key or account number, e.g.
     * "***.982.247-**", "f***@example.org", "+55*******4321",
     * "756 ag 0001 cc ****5678-9" or "ISPB 00000000 ag 1 cc ****2".
     */
    public function masked(): string {
        if ($this->method === self::PIX_KEY) {
            return self::maskPixKey((string)$this->keyType, (string)$this->key);
        }
        $account = (string)$this->account;
        $visible = strlen($account) > 4 ? 4 : 1;
        $text = 'ag ' . $this->branch . ' cc ****' . substr($account, -$visible)
            . ($this->accountDigit !== null ? '-' . $this->accountDigit : '');
        if ($this->bankCode !== null) {
            return $this->bankCode . ' ' . $text;
        }
        return $this->ispb !== null ? 'ISPB ' . $this->ispb . ' ' . $text : $text;
    }

    public static function maskPixKey(string $keyType, string $key): string {
        return match ($keyType) {
            'cpf' => '***.' . substr($key, 3, 3) . '.' . substr($key, 6, 3) . '-**',
            'cnpj' => '**.' . substr($key, 2, 3) . '.' . substr($key, 5, 3) . '/' . substr($key, 8, 4) . '-**',
            'email' => substr($key, 0, 1) . '***' . substr($key, (int)strrpos($key, '@')),
            'phone' => substr($key, 0, 3) . str_repeat('*', max(0, strlen($key) - 7)) . substr($key, -4),
            default => substr($key, 0, 4) . '****' . substr($key, -4),
        };
    }

    /**
     * Canonical form with every field in a fixed order (nulls included), for
     * storage and for hashing: equal destinations give equal arrays.
     * @return array{method: string, keyType: ?string, key: ?string, ispb: ?string, bankCode: ?string, branch: ?string, account: ?string, accountDigit: ?string, accountType: ?string, holderName: ?string, holderTaxId: ?string}
     */
    public function toArray(): array {
        return [
            'method' => $this->method,
            'keyType' => $this->keyType,
            'key' => $this->key,
            'ispb' => $this->ispb,
            'bankCode' => $this->bankCode,
            'branch' => $this->branch,
            'account' => $this->account,
            'accountDigit' => $this->accountDigit,
            'accountType' => $this->accountType,
            'holderName' => $this->holderName,
            'holderTaxId' => $this->holderTaxId,
        ];
    }
}
