<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector\Http;

use Closure;

/**
 * In-memory OAuth2 access tokens per scope for one connection, renewed a minute
 * before they expire (or when a call drops one after a 401). How a token is
 * obtained is bank-specific: $issue posts the bank's token request and returns
 * the decoded answer. Tokens never leave this object.
 */
final class BearerTokens {
    /** @var array<string,array{token:string,until:int}> */
    private array $tokens = [];

    /**
     * @param Closure(string $scope):array $issue decoded token answer (access_token, expires_in)
     * @param ?Closure():int $clock
     */
    public function __construct(private readonly Closure $issue, private readonly ?Closure $clock = null) {
    }

    public function token(string $scope): string {
        $now = $this->clock !== null ? (int)($this->clock)() : time();
        $cached = $this->tokens[$scope] ?? null;
        if ($cached !== null && $cached['until'] > $now) {
            return $cached['token'];
        }
        $answer = ($this->issue)($scope);
        $token = $answer['access_token'] ?? null;
        $expires = $answer['expires_in'] ?? 300;
        if (is_string($expires) && preg_match('/^[0-9]{1,9}$/D', $expires)) {
            $expires = (int)$expires;
        }
        if (!is_string($token) || preg_match('/^[\x21-\x7E]{8,4096}$/D', $token) !== 1 || !is_int($expires) || $expires < 1) {
            throw new \RuntimeException('bank_api_token_invalid');
        }
        $this->tokens[$scope] = ['token' => $token, 'until' => $now + max(1, min($expires, 86400) - 60)];
        return $token;
    }

    public function forget(string $scope): void {
        unset($this->tokens[$scope]);
    }
}
