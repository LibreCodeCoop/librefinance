<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace LibreFinance\Tests\Integration;

/**
 * Pure PHP integration client. No Nextcloud internals or separate language runtime.
 * Tests accept only loopback endpoints and synthetic identities.
 */
final class TestHarness {
    private int $checks = 0;
    private string $baseUrl;
    private string $password;

    public function __construct() {
        $this->baseUrl = rtrim((string)getenv('LF_BASE_URL'), '/');
        $parts = parse_url($this->baseUrl);
        if (!is_array($parts) || !in_array($parts['host'] ?? null, ['localhost', '127.0.0.1'], true)
            || !str_ends_with((string)($parts['path'] ?? ''), '/apps/librefinance/api')) {
            throw new \RuntimeException('Integration test URL must use a loopback Nextcloud API endpoint');
        }
        $this->password = (string)getenv('LF_TEST_USER_PASS');
        if ($this->password === '') {
            throw new \RuntimeException('LF_TEST_USER_PASS must be set');
        }
    }

    /**
     * @return array{code:int,body:array<string,mixed>}
     */
    public function request(string $user, string $method, string $path, array|string|null $data = null): array {
        if (!in_array($user, ['lfmaintestA', 'lfmaintestB'], true)) {
            throw new \InvalidArgumentException('Only synthetic test identities are allowed');
        }
        $handle = $this->prepareCurl($user, $method, $path, $data);
        return $this->decode($handle);
    }

    /**
     * Send a pre-encoded body with an explicit Content-Type spelling (for example a
     * differently cased JSON media type); everything else matches request().
     *
     * @return array{code:int,body:array<string,mixed>}
     */
    public function requestWithContentType(string $user, string $method, string $path, string $body,
        string $contentType): array {
        if (!in_array($user, ['lfmaintestA', 'lfmaintestB'], true)) {
            throw new \InvalidArgumentException('Only synthetic test identities are allowed');
        }
        $handle = $this->prepareCurl($user, $method, $path, $body, contentType: $contentType);
        return $this->decode($handle);
    }

    /** @return array{code:int,body:string,contentType:string,cacheControl:list<string>} */
    public function requestImage(string $user, string $path): array {
        if (!in_array($user, ['lfmaintestA', 'lfmaintestB'], true)) {
            throw new \InvalidArgumentException('Only synthetic test identities are allowed');
        }
        $handle = $this->prepareCurl($user, 'GET', $path, accept: 'image/png, application/json');
        $cacheControl = [];
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, static function (\CurlHandle $handle, string $line)
            use (&$cacheControl): int {
            if (str_starts_with($line, 'HTTP/')) {
                $cacheControl = [];
            } elseif (stripos($line, 'Cache-Control:') === 0) {
                $cacheControl[] = trim(substr($line, strlen('Cache-Control:')));
            }
            return strlen($line);
        });
        $body = curl_exec($handle);
        if (!is_string($body)) {
            throw new \RuntimeException('Test image request failed: ' . curl_error($handle));
        }
        return [
            'code' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'body' => $body,
            'contentType' => (string)curl_getinfo($handle, CURLINFO_CONTENT_TYPE),
            'cacheControl' => $cacheControl,
        ];
    }

    private function serverRoot(): string {
        $root = substr($this->baseUrl, 0, -strlen('/apps/librefinance/api'));
        return str_ends_with($root, '/index.php') ? substr($root, 0, -strlen('/index.php')) : $root;
    }

    /**
     * Native Nextcloud Files/Sharing request (WebDAV or OCS) for synthetic evidence tests.
     * Only loopback and synthetic identities; paths are restricted to plain names.
     *
     * @return array{code:int,body:string,fileId:int,mtimeAccepted:bool}
     */
    private function nativeFiles(string $user, string $method, string $route, ?string $body = null,
        bool $ocs = false, array $extraHeaders = []): array {
        if (!in_array($user, ['lfmaintestA', 'lfmaintestB'], true)) {
            throw new \InvalidArgumentException('Only synthetic test identities are allowed');
        }
        $handle = curl_init($this->serverRoot() . $route);
        if ($handle === false) {
            throw new \RuntimeException('curl_init failed');
        }
        $fileId = 0;
        $mtimeAccepted = false;
        $headers = array_merge($ocs ? ['OCS-APIREQUEST: true', 'Accept: application/json'] : [], $extraHeaders);
        if ($ocs && $body !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $user . ':' . $this->password,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '', // loopback only: never route synthetic credentials through an environment proxy
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $h, string $line) use (&$fileId, &$mtimeAccepted): int {
                if (stripos($line, 'OC-FileId:') === 0) {
                    $fileId = (int)trim(substr($line, strlen('OC-FileId:')));
                }
                if (stripos($line, 'X-OC-MTime:') === 0) {
                    $mtimeAccepted = strtolower(trim(substr($line, strlen('X-OC-MTime:')))) === 'accepted';
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($handle);
        if (!is_string($response)) {
            throw new \RuntimeException('Test files request failed: ' . curl_error($handle));
        }
        return ['code' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'body' => $response, 'fileId' => $fileId, 'mtimeAccepted' => $mtimeAccepted];
    }

    private static function davName(string $name): string {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,80}$/D', $name) !== 1) {
            throw new \InvalidArgumentException('Invalid synthetic file name');
        }
        return $name;
    }

    /** Create or replace a synthetic file in the user's home through native WebDAV. @return array{code:int,fileId:int,mtimeAccepted:bool} */
    public function davPut(string $user, string $name, string $bytes, ?int $mtime = null): array {
        $r = $this->nativeFiles($user, 'PUT',
            '/remote.php/dav/files/' . $user . '/' . self::davName($name), $bytes, false,
            $mtime === null ? [] : ['X-OC-Mtime: ' . $mtime]);
        return ['code' => $r['code'], 'fileId' => $r['fileId'], 'mtimeAccepted' => $r['mtimeAccepted']];
    }

    /** Resolve the Nextcloud file ID of a synthetic file through native WebDAV. */
    public function davFileId(string $user, string $name): int {
        $r = $this->nativeFiles($user, 'PROPFIND',
            '/remote.php/dav/files/' . $user . '/' . self::davName($name),
            '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
            . '<d:prop><oc:fileid/></d:prop></d:propfind>', false,
            ['Depth: 0', 'Content-Type: application/xml']);
        return preg_match('~<oc:fileid>(\d+)</oc:fileid>~', $r['body'], $m) === 1 ? (int)$m[1] : 0;
    }

    public function davDelete(string $user, string $name): int {
        return $this->nativeFiles($user, 'DELETE',
            '/remote.php/dav/files/' . $user . '/' . self::davName($name))['code'];
    }

    /**
     * Native Nextcloud share of a synthetic file: type 0 = user (read only), 3 = public link.
     *
     * @return array{code:int,id:int}
     */
    public function share(string $user, string $name, int $type, ?string $with = null, bool $viewOnly = false): array {
        $fields = ['path' => '/' . self::davName($name), 'shareType' => $type, 'permissions' => 1];
        if ($viewOnly) {
            // Native share attribute that disables downloads (view only).
            $fields['attributes'] = json_encode([['scope' => 'permissions', 'key' => 'download', 'value' => false]],
                JSON_THROW_ON_ERROR);
        }
        if ($with !== null) {
            $fields['shareWith'] = $with;
        }
        $r = $this->nativeFiles($user, 'POST', '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json',
            http_build_query($fields), true);
        $decoded = json_decode($r['body'], true);
        return ['code' => $r['code'], 'id' => (int)($decoded['ocs']['data']['id'] ?? 0)];
    }

    /** Whether native Sharing still answers for the share (a locked deletion also answers 404 to DELETE). */
    public function shareExists(string $user, int $shareId): bool {
        $code = $this->nativeFiles($user, 'GET',
            '/ocs/v2.php/apps/files_sharing/api/v1/shares/' . $shareId . '?format=json', null, true)['code'];
        if ($code === 200) {
            return true;
        }
        if ($code === 404) {
            // The share API also answers 404 when a provider lookup or formatting fails, so
            // absence is proven only by the missing share row of the installed Nextcloud.
            $q = \OC::$server->get(\OCP\IDBConnection::class)->getQueryBuilder();
            $row = $q->select('id')->from('share')
                ->where($q->expr()->eq('id', $q->createNamedParameter($shareId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->executeQuery()->fetchOne();
            if ($row !== false) {
                throw new \RuntimeException('Share ' . $shareId . ' answers 404 but its row still exists');
            }
            return false;
        }
        // Anything else (for example 503) does not prove the share was removed: fail so the
        // caller or the shutdown cleanup retries instead of recording a false success.
        throw new \RuntimeException('Unexpected share lookup status HTTP ' . $code);
    }

    public function unshare(string $user, int $shareId): int {
        return $this->nativeFiles($user, 'DELETE',
            '/ocs/v2.php/apps/files_sharing/api/v1/shares/' . $shareId . '?format=json', null, true)['code'];
    }

    /** @return array{code:int,body:array<string,mixed>} */
    public function requestModule(string $user, string $appId, string $method, string $path, ?array $data = null): array {
        if (!in_array($user, ['lfmaintestA', 'lfmaintestB'], true)) {
            throw new \InvalidArgumentException('Only synthetic test identities');
        }
        $handle = $this->prepareCurl($user, $method, $path, $data, $appId);
        return $this->decode($handle);
    }

    /** @return array<string,mixed> */
    public function checkModule(string $name, string $user, string $appId, string $method, string $route,
        ?array $payload, int $status, ?callable $predicate = null): array {
        $r = $this->requestModule($user, $appId, $method, $route, $payload);
        $valid = $r['code'] === $status && ($predicate === null || $predicate($r['body']));
        $this->record($name, $valid, 'HTTP ' . $r['code'], $r['body']);
        return $r['body'];
    }

    /** @return \CurlHandle */
    private function prepareCurl(string $user, string $method, string $path, array|string|null $data = null,
        ?string $appId = null, string $accept = 'application/json', ?string $contentType = null): \CurlHandle {
        if (!str_starts_with($path, '/') || str_contains($path, '//') || str_contains($path, '..')) {
            throw new \InvalidArgumentException('Invalid test route');
        }
        $url = $this->baseUrl . $path;
        if ($appId !== null) {
            if ($appId !== 'librefinance' && !preg_match('/^librefinance_[a-z][a-z0-9_]+$/', $appId)) {
                throw new \InvalidArgumentException('Invalid synthetic test module');
            }
            $internal = $appId === 'librefinance' || in_array($appId, [
                'librefinance_reports', 'librefinance_banking',
                'librefinance_invoicing', 'librefinance_obligations',
            ], true);
            if (!$internal) {
                $url = str_replace('/apps/librefinance/api', '/apps/' . $appId . '/api', $url);
            }
        }
        $handle = curl_init($url);
        if ($handle === false) {
            throw new \RuntimeException('curl_init failed');
        }
        $headers = ['OCS-APIREQUEST: true', 'Accept: ' . $accept];
        if ($path === '/mcp') {
            $headers[] = 'MCP-Protocol-Version: 2025-06-18';
            $headers[1] = 'Accept: application/json, text/event-stream';
        }
        if ($data !== null) {
            $headers[] = 'Content-Type: ' . ($contentType ?? 'application/json');
            // A string is a pre-encoded synthetic JSON body, used to exercise exact wire literals.
            curl_setopt($handle, CURLOPT_POSTFIELDS, is_string($data) ? $data
                : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
                    | JSON_PRESERVE_ZERO_FRACTION));
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $user . ':' . $this->password,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '', // loopback only: never route synthetic credentials through an environment proxy
        ]);
        return $handle;
    }

    /** @return array{code:int,body:array<string,mixed>} */
    private function decode(\CurlHandle $handle, ?string $response = null): array {
        if ($response === null) {
            $response = curl_exec($handle);
        }
        if ($response === false) {
            throw new \RuntimeException('Test network error: ' . curl_error($handle));
        }
        $code = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            $decoded = ['unexpected_non_json' => mb_substr((string)$response, 0, 150)];
        }
        return ['code' => $code, 'body' => $decoded];
    }

    /**
     * Execute two actual parallel HTTP calls; returns two results in request order.
     *
     * @param array{user:string,method:string,path:string,data:array<string,mixed>} $a
     * @param array{user:string,method:string,path:string,data:array<string,mixed>} $b
     * @return array<int,array{code:int,body:array<string,mixed>}>
     */
    public function parallel(array $a, array $b): array {
        $handles = [
            $this->prepareCurl($a['user'], $a['method'], $a['path'], $a['data'], $a['module'] ?? null),
            $this->prepareCurl($b['user'], $b['method'], $b['path'], $b['data'], $b['module'] ?? null),
        ];
        $multi = curl_multi_init();
        try {
            foreach ($handles as $handle) {
                curl_multi_add_handle($multi, $handle);
            }
            do {
                $result = curl_multi_exec($multi, $running);
                if ($result !== CURLM_OK) {
                    throw new \RuntimeException('curl_multi_exec failed');
                }
                if ($running > 0) {
                    curl_multi_select($multi, 1.0);
                }
            } while ($running > 0);
            return array_map(fn(\CurlHandle $handle): array => $this->decode($handle, curl_multi_getcontent($handle)), $handles);
        } finally {
            foreach ($handles as $handle) {
                curl_multi_remove_handle($multi, $handle);
            }
        }
    }

    /**
     * Assert HTTP code and optional response contract; stop immediately on failure.
     *
     * @param callable(array<string,mixed>):bool|null $predicate
     * @return array<string,mixed>
     */
    public function check(
        string $name, string $user, string $method, string $route, array|string|null $payload,
        int $status, ?callable $predicate = null
    ): array {
        $r = $this->request($user, $method, $route, $payload);
        $valid = $r['code'] === $status && ($predicate === null || $predicate($r['body']));
        $this->record($name, $valid, 'HTTP ' . $r['code'], $r['body']);
        return $r['body'];
    }

    /** @param array<string,mixed> $details */
    public function record(string $name, bool $pass, string $summary, array $details = []): void {
        echo ($pass ? 'PASS ' : 'FAIL ') . $name . ' -> ' . $summary;
        if (!$pass) {
            echo ' ' . substr(json_encode($details, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 220);
        }
        echo PHP_EOL;
        if (!$pass) {
            throw new \RuntimeException('Test failed: ' . $name);
        }
        ++$this->checks;
    }

    public function finish(): void {
        echo 'ALL CHECKS PASSED: ' . $this->checks . PHP_EOL;
    }
}
