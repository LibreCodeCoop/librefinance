<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector\Http;

use InvalidArgumentException;

/**
 * One HTTPS request to a bank. Only https URLs on an explicit host allowlist are
 * accepted; headers are "Name: value" lines without line breaks; the body is sent
 * as given (the caller sets Content-Type). The client certificate, when the bank
 * wants mTLS, is given by file paths so key material never sits in PHP strings.
 */
final readonly class HttpRequest {
    /**
     * @param list<string> $headers
     * @param list<string> $allowedHosts
     */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers = [],
        public ?string $body = null,
        public ?MtlsCredentials $tls = null,
        array $allowedHosts = [],
    ) {
        $parts = parse_url($url);
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true) || !is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || !in_array(strtolower($parts['host']), $allowedHosts, true)) {
            throw new InvalidArgumentException('invalid_bank_http_request');
        }
        foreach ($headers as $header) {
            if (!is_string($header) || preg_match('/^[A-Za-z0-9-]{1,64}: [^\r\n]{0,8192}$/D', $header) !== 1) {
                throw new InvalidArgumentException('invalid_bank_http_request');
            }
        }
    }

    /** JSON body, unescaped unicode and slashes; fails closed on unencodable values. */
    public static function json(array $value): string {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new InvalidArgumentException('invalid_bank_http_request');
        }
        return $encoded;
    }
}
