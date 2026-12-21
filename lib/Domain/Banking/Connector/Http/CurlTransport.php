<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking\Connector\Http;

/**
 * The only place a connector built on this kit talks to the network. Peer and host
 * verification are always on, redirects are never followed and mTLS material is
 * passed by path. Tests inject any callable(HttpRequest): HttpResponse instead.
 *
 * An optional deployment egress proxy (a plain http://host:port without
 * credentials, from an environment variable the bank app names) CONNECT-tunnels
 * the request, so TLS and mTLS stay end to end with the bank.
 */
final class CurlTransport {
    /** Response headers kept for connectors. */
    private const KEPT_HEADERS = ['retry-after', 'validado', 'location', 'x-payload-signature', 'content-type'];

    public function __construct(private readonly ?string $proxyEnv = null, private readonly int $timeoutSeconds = 30) {
    }

    /** Pure rule: the validated proxy URL, null when unset; anything else fails closed. */
    public static function proxyFrom(?string $value): ?string {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        $p = parse_url($value);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'http' || !isset($p['host'], $p['port'])
            || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
            || !in_array($p['path'] ?? '', ['', '/'], true)
            || preg_match('/\A[A-Za-z0-9.-]{1,253}\z/D', $p['host']) !== 1) {
            throw new \InvalidArgumentException('bank_proxy_invalid');
        }
        return 'http://' . $p['host'] . ':' . (int)$p['port'];
    }

    public function __invoke(HttpRequest $request): HttpResponse {
        $failed = new HttpResponse(0);
        try {
            $proxy = $this->proxyEnv === null ? null : self::proxyFrom(getenv($this->proxyEnv) ?: null);
        } catch (\InvalidArgumentException) {
            return $failed;
        }
        $password = null;
        if ($request->tls !== null) {
            if (!$request->tls->usable()) {
                return $failed;
            }
            if ($request->tls->keyPasswordPath !== null) {
                $password = @file_get_contents($request->tls->keyPasswordPath);
                if (!is_string($password)) {
                    return $failed;
                }
            }
        }
        $ch = curl_init($request->url);
        if ($ch === false) {
            return $failed;
        }
        $headers = [];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $request->headers,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($h, string $line) use (&$headers): int {
                $at = strpos($line, ':');
                if ($at !== false) {
                    $name = strtolower(trim(substr($line, 0, $at)));
                    if (in_array($name, self::KEPT_HEADERS, true)) {
                        $headers[$name] = trim(substr($line, $at + 1));
                    }
                }
                return strlen($line);
            },
            // Explicit: an unset proxy disables any proxy inherited from the process environment.
            CURLOPT_PROXY => $proxy ?? '',
        ];
        if ($request->tls !== null) {
            $options[CURLOPT_SSLCERT] = $request->tls->certificatePath;
            $options[CURLOPT_SSLKEY] = $request->tls->keyPath;
            if ($password !== null) {
                $options[CURLOPT_KEYPASSWD] = rtrim($password, "\r\n");
            }
        }
        if ($request->body !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->body;
        }
        if ($proxy !== null) {
            $options[CURLOPT_PROXYTYPE] = CURLPROXY_HTTP;
            $options[CURLOPT_HTTPPROXYTUNNEL] = true;
        }
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // TLS/network errors (including untrusted or mismatched server certificates) give status 0.
        return is_string($body) ? new HttpResponse($status, $body, $headers) : $failed;
    }
}
