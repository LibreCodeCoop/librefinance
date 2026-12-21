<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector\Http;

use RuntimeException;

/**
 * Non-sensitive bank HTTP error: the status, a safe code, the Retry-After delay
 * and, only where a caller asks for it, a short operator text built by
 * problemFrom() from the bank's error body (never the offending values, tokens,
 * paths, headers or curl messages). Status 0 means the request may not have
 * reached the bank (network or TLS failure). Bank apps may extend it.
 */
class HttpFailure extends RuntimeException {
    public const PROBLEM_MAX_LENGTH = 255;

    public readonly string $safeCode;
    public readonly ?int $retryAfterSeconds;

    public function __construct(
        public readonly int $status,
        ?string $retryAfter = null,
        public readonly ?string $problem = null,
    ) {
        $this->safeCode = self::safeCodeFor($status);
        $this->retryAfterSeconds = self::parseRetryAfter($retryAfter);
        parent::__construct($this->safeCode);
    }

    public static function safeCodeFor(int $status): string {
        return match (true) {
            $status === 0 => 'bank_api_network_failed',
            $status === 401 => 'bank_api_unauthorized',
            $status === 403 => 'bank_api_forbidden',
            $status === 429 => 'bank_api_rate_limited',
            in_array($status, [408, 425, 500, 502, 503, 504], true) => 'bank_api_temporarily_unavailable',
            default => 'bank_api_request_failed',
        };
    }

    public function retryDelaySeconds(): ?int {
        return $this->retryAfterSeconds;
    }

    /**
     * Pure rule: short operator text from a bank error body. Understands RFC 7807
     * problems (detail or title, plus BACEN "violacoes" property: reason) and the
     * "error_messages" list some Brazilian APIs use (description, parameter_name).
     * Control characters are dropped; the text is cut to PROBLEM_MAX_LENGTH.
     */
    public static function problemFrom(?string $body): ?string {
        if ($body === null || $body === '' || strlen($body) > 65536) {
            return null;
        }
        try {
            $json = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($json)) {
            return null;
        }
        $text = is_string($json['detail'] ?? null) && trim($json['detail']) !== '' ? $json['detail']
            : (is_string($json['title'] ?? null) ? $json['title'] : '');
        $violations = [];
        foreach (is_array($json['violacoes'] ?? null) ? $json['violacoes'] : [] as $v) {
            $reason = is_array($v) && is_string($v['razao'] ?? null) ? trim($v['razao']) : '';
            if ($reason === '') {
                continue;
            }
            $property = is_string($v['propriedade'] ?? null) ? trim($v['propriedade']) : '';
            $violations[] = $property !== '' ? $property . ': ' . $reason : $reason;
        }
        foreach (is_array($json['error_messages'] ?? null) ? $json['error_messages'] : [] as $v) {
            $reason = '';
            if (is_array($v)) {
                $reason = is_string($v['description'] ?? null) ? trim($v['description'])
                    : (is_string($v['message'] ?? null) ? trim($v['message']) : '');
            }
            if ($reason === '') {
                continue;
            }
            $property = is_array($v) && is_string($v['parameter_name'] ?? null) ? trim($v['parameter_name']) : '';
            $violations[] = $property !== '' ? $property . ': ' . $reason : $reason;
        }
        if ($violations !== []) {
            $text = trim($text) === '' ? implode('; ', $violations) : $text . ' (' . implode('; ', $violations) . ')';
        }
        $text = trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $text));
        return $text === '' ? null : mb_substr($text, 0, self::PROBLEM_MAX_LENGTH);
    }

    /** Pure rule: Retry-After as 1..3600 seconds (delta or strict IMF-fixdate), null otherwise. */
    public static function parseRetryAfter(?string $header, ?int $now = null): ?int {
        if ($header === null || strlen($header) > 128) {
            return null;
        }
        $header = trim($header);
        if ($header === '') {
            return null;
        }
        if (preg_match('/^[0-9]{1,7}$/D', $header)) {
            return min(3600, max(1, (int)$header));
        }
        // Strict RFC 9110 IMF-fixdate only; no free-form parsing of untrusted input.
        $date = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $header, new \DateTimeZone('GMT'));
        if ($date === false || $date->format('D, d M Y H:i:s \G\M\T') !== $header) {
            return null;
        }
        $seconds = $date->getTimestamp() - ($now ?? time());
        return $seconds > 0 ? min(3600, $seconds) : null;
    }
}
