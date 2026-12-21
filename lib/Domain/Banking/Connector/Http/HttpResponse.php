<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector\Http;

/**
 * A bank answer: status 0 when nothing came back (network or TLS failure).
 * Only the response headers a connector needs are kept, lower-cased.
 */
final readonly class HttpResponse {
    /** @param array<string,string> $headers */
    public function __construct(
        public int $status,
        public ?string $body = null,
        public array $headers = [],
    ) {
    }

    public function header(string $name): ?string {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function ok(): bool {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * Decoded JSON object or list of a successful answer; an empty body is []. Any
     * other status throws HttpFailure (with a problem text when $withProblem).
     */
    public function json(bool $withProblem = false): array {
        if (!$this->ok()) {
            throw new HttpFailure($this->status, $this->header('retry-after'),
                $withProblem ? HttpFailure::problemFrom($this->body) : null);
        }
        if ($this->body === null || trim($this->body) === '') {
            return [];
        }
        try {
            $value = json_decode($this->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
        if (!is_array($value)) {
            throw new \RuntimeException('bank_api_response_invalid');
        }
        return $value;
    }
}
