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

    /**
     * HEAD request (no body is transferred) for a synthetic identity.
     *
     * @return array{code:int,allow:list<string>}
     */
    public function requestHead(string $user, string $path): array {
        if (!in_array($user, ['lfmaintestA', 'lfmaintestB'], true)) {
            throw new \InvalidArgumentException('Only synthetic test identities are allowed');
        }
        $handle = $this->prepareCurl($user, 'HEAD', $path, accept: 'application/json');
        curl_setopt($handle, CURLOPT_NOBODY, true);
        $allow = [];
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, static function (\CurlHandle $handle, string $line)
            use (&$allow): int {
            if (str_starts_with($line, 'HTTP/')) {
                $allow = [];
            } elseif (stripos($line, 'Allow:') === 0) {
                $allow[] = trim(substr($line, strlen('Allow:')));
            }
            return strlen($line);
        });
        if (curl_exec($handle) === false) {
            throw new \RuntimeException('Test HEAD request failed: ' . curl_error($handle));
        }
        return ['code' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'allow' => $allow];
    }

    private function serverRoot(): string {
        $root = substr($this->baseUrl, 0, -strlen('/apps/librefinance/api'));
        return str_ends_with($root, '/index.php') ? substr($root, 0, -strlen('/index.php')) : $root;
    }

    /**
     * CalDAV request in the synthetic user's own calendar home ($path relative to it).
     *
     * @param list<string> $headers
     * @return array{code:int,body:string}
     */
    public function calDav(string $user, string $method, string $path, ?string $body = null, array $headers = []): array {
        if (preg_match('#^[A-Za-z0-9._-]*(/[A-Za-z0-9._-]+)*/?$#D', $path) !== 1) {
            throw new \InvalidArgumentException('Invalid synthetic calendar path');
        }
        $r = $this->nativeFiles($user, $method, '/remote.php/dav/calendars/' . $user . '/' . $path, $body, false, $headers);
        return ['code' => $r['code'], 'body' => $r['body']];
    }

    /**
     * OCS request of a synthetic user to a Nextcloud app (dashboard, notifications...).
     *
     * @return array{code:int,data:mixed}
     */
    public function ocs(string $user, string $method, string $route, ?array $data = null): array {
        if (preg_match('#^/ocs/v2\.php/apps/[a-z_]+/api/v[0-9]+/[a-z0-9/-]+(\?[A-Za-z0-9=&%._-]*)?$#D', $route) !== 1) {
            throw new \InvalidArgumentException('Invalid synthetic OCS route');
        }
        $r = $this->nativeFiles($user, $method, $route, $data === null ? null : json_encode($data, JSON_THROW_ON_ERROR),
            false, ['Accept: application/json', 'Content-Type: application/json']);
        return ['code' => $r['code'], 'data' => json_decode($r['body'], true)['ocs']['data'] ?? null];
    }

    /**
     * Native Nextcloud Files/Sharing request (WebDAV or OCS) for synthetic evidence tests.
     * Only loopback and synthetic identities; paths are restricted to plain names.
     *
     * @return array{code:int,body:string,ocId:string,mtimeAccepted:bool}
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
        $ocId = '';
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
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $h, string $line) use (&$ocId, &$mtimeAccepted): int {
                if (stripos($line, 'OC-FileId:') === 0) {
                    // Full opaque header (padded ID plus instance ID): never cast, the instance ID may start with digits.
                    $ocId = trim(substr($line, strlen('OC-FileId:')));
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
            'body' => $response, 'ocId' => $ocId, 'mtimeAccepted' => $mtimeAccepted];
    }

    private static function davName(string $name): string {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,80}$/D', $name) !== 1) {
            throw new \InvalidArgumentException('Invalid synthetic file name');
        }
        return $name;
    }

    /** Create or replace a synthetic file in the user's home through native WebDAV. @return array{code:int,ocId:string,mtimeAccepted:bool} ocId is the full opaque OC-FileId header; compare it with davIdentity()['ocId']. */
    public function davPut(string $user, string $name, string $bytes, ?int $mtime = null, bool $createOnly = false, ?string $ifMatch = null): array {
        $headers = $mtime === null ? [] : ['X-OC-Mtime: ' . $mtime];
        if ($ifMatch !== null) {
            if (preg_match('/^"?[A-Za-z0-9._:+\\/=-]{1,128}"?$/D', $ifMatch) !== 1) {
                throw new \InvalidArgumentException('Invalid ETag');
            }
            $headers[] = 'If-Match: "' . trim($ifMatch, '"') . '"'; // overwrite only the observed version
        }
        if ($createOnly) {
            $headers[] = 'If-None-Match: *'; // never overwrite an existing file
        }
        $r = $this->nativeFiles($user, 'PUT',
            '/remote.php/dav/files/' . $user . '/' . self::davName($name), $bytes, false, $headers);
        return ['code' => $r['code'], 'ocId' => $r['ocId'], 'mtimeAccepted' => $r['mtimeAccepted']];
    }

    /**
     * File ID and ETag of a synthetic file through native WebDAV (one PROPFIND), for a
     * conditional overwrite. Throws unless the answer is conclusive; absence is ['fileId' => 0].
     *
     * @return array{fileId:int,etag:string,ocId:string}
     */
    public function davIdentity(string $user, string $name): array {
        $r = $this->nativeFiles($user, 'PROPFIND',
            '/remote.php/dav/files/' . $user . '/' . self::davName($name),
            '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
            . '<d:prop><oc:id/><oc:fileid/><d:getetag/></d:prop></d:propfind>', false,
            ['Depth: 0', 'Content-Type: application/xml']);
        if ($r['code'] === 404) {
            return ['fileId' => 0, 'etag' => '', 'ocId' => ''];
        }
        if (in_array($r['code'], [200, 207], true)
            && preg_match('~<oc:id>([^<]+)</oc:id>~', $r['body'], $ocid) === 1
            && preg_match('~<oc:fileid>(\d+)</oc:fileid>~', $r['body'], $id) === 1
            && preg_match('~<d:getetag>&quot;?([^<&]+?)&quot;?</d:getetag>|<d:getetag>"?([^<"]+)"?</d:getetag>~', $r['body'], $tag) === 1) {
            return ['fileId' => (int)$id[1], 'etag' => $tag[1] !== '' ? $tag[1] : ($tag[2] ?? ''), 'ocId' => $ocid[1]];
        }
        throw new \RuntimeException('File identity lookup inconclusive: HTTP ' . $r['code']);
    }

    /** Resolve the Nextcloud file ID of a synthetic file through native WebDAV. */
    public function davFileId(string $user, string $name): int {
        $r = $this->nativeFiles($user, 'PROPFIND',
            '/remote.php/dav/files/' . $user . '/' . self::davName($name),
            '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
            . '<d:prop><oc:fileid/></d:prop></d:propfind>', false,
            ['Depth: 0', 'Content-Type: application/xml']);
        if ($r['code'] === 404) {
            return 0; // the only confirmed absence
        }
        if (in_array($r['code'], [200, 207], true)
            && preg_match('~<oc:fileid>(\d+)</oc:fileid>~', $r['body'], $m) === 1) {
            return (int)$m[1];
        }
        // Any other status, or a successful answer without a file ID, is inconclusive.
        throw new \RuntimeException('File ID lookup inconclusive: HTTP ' . $r['code']);
    }

    /**
     * Resolve the file ID of an incoming share at its actual mount path: the recipient's
     * share folder may differ from the root, so the path comes from the native share target.
     */
    public function incomingShareFileId(string $user, int $shareId): int {
        $list = $this->nativeFiles($user, 'GET',
            '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json&shared_with_me=true', null, true);
        $entries = json_decode($list['body'], true)['ocs']['data'] ?? null;
        if ($list['code'] !== 200 || !is_array($entries)) {
            return 0;
        }
        foreach ($entries as $entry) {
            if (!is_array($entry) || (int)($entry['id'] ?? 0) !== $shareId) {
                continue;
            }
            $target = (string)($entry['file_target'] ?? '');
            $segments = array_values(array_filter(explode('/', $target), static fn(string $s): bool => $s !== ''));
            if ($segments === [] || in_array('..', $segments, true) || in_array('.', $segments, true)) {
                return 0;
            }
            $r = $this->nativeFiles($user, 'PROPFIND',
                '/remote.php/dav/files/' . $user . '/' . implode('/', array_map('rawurlencode', $segments)),
                '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
                . '<d:prop><oc:fileid/></d:prop></d:propfind>', false,
                ['Depth: 0', 'Content-Type: application/xml']);
            return preg_match('~<oc:fileid>(\d+)</oc:fileid>~', $r['body'], $m) === 1 ? (int)$m[1] : 0;
        }
        return 0;
    }

    /**
     * Native WebDAV GET of an incoming share at its actual mount path (the share target).
     *
     * @return array{code:int,body:string}
     */
    public function incomingShareContent(string $user, int $shareId): array {
        $list = $this->nativeFiles($user, 'GET',
            '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json&shared_with_me=true', null, true);
        $entries = json_decode($list['body'], true)['ocs']['data'] ?? null;
        if ($list['code'] !== 200 || !is_array($entries)) {
            if ($list['code'] === 200) {
                // A 200 listing without an OCS data array is inconclusive: it must never look like a
                // successful (empty) file response, since no DAV GET was sent.
                throw new \RuntimeException('Incoming share listing returned no OCS data');
            }
            return ['code' => $list['code'], 'body' => ''];
        }
        foreach ($entries as $entry) {
            if (!is_array($entry) || (int)($entry['id'] ?? 0) !== $shareId) {
                continue;
            }
            $segments = array_values(array_filter(explode('/', (string)($entry['file_target'] ?? '')),
                static fn(string $s): bool => $s !== ''));
            if ($segments === [] || in_array('..', $segments, true) || in_array('.', $segments, true)) {
                break;
            }
            $r = $this->nativeFiles($user, 'GET',
                '/remote.php/dav/files/' . $user . '/' . implode('/', array_map('rawurlencode', $segments)));
            return ['code' => $r['code'], 'body' => (string)$r['body']];
        }
        return ['code' => 0, 'body' => ''];
    }

    /**
     * Whether the recipient's native share entry carries the stored attribute
     * permissions/download=false (read back from the Sharing API, never inferred from a refusal).
     */
    public function incomingShareDownloadDisabled(string $user, int $shareId): bool {
        $list = $this->nativeFiles($user, 'GET',
            '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json&shared_with_me=true', null, true);
        $entries = json_decode($list['body'], true)['ocs']['data'] ?? null;
        if ($list['code'] !== 200 || !is_array($entries)) {
            return false;
        }
        foreach ($entries as $entry) {
            if (!is_array($entry) || (int)($entry['id'] ?? 0) !== $shareId) {
                continue;
            }
            $attributes = $entry['attributes'] ?? null;
            $decoded = is_string($attributes) ? json_decode($attributes, true) : $attributes;
            foreach (is_array($decoded) ? $decoded : [] as $attribute) {
                if (is_array($attribute) && ($attribute['scope'] ?? null) === 'permissions'
                    && ($attribute['key'] ?? null) === 'download' && ($attribute['value'] ?? null) === false) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Isolated synthetic folder name (random per-run tag) or an exception: folder operations never touch anything else. */
    private static function fixtureDir(string $name): string {
        if (preg_match('/^lf-evidence-dir-[0-9a-f]{8}$/D', $name) !== 1) {
            throw new \InvalidArgumentException('Folder operations are limited to isolated synthetic fixtures');
        }
        return $name;
    }

    /** One plain name, or "<isolated folder>/<plain name>". */
    private static function davPath(string $path): string {
        $segments = explode('/', $path);
        if (count($segments) === 1) {
            return self::davName($segments[0]);
        }
        if (count($segments) !== 2) {
            throw new \InvalidArgumentException('Invalid synthetic path');
        }
        return self::fixtureDir($segments[0]) . '/' . self::davName($segments[1]);
    }

    /** Create an isolated synthetic folder through native WebDAV (MKCOL never overwrites). */
    public function davMkcol(string $user, string $dir): int {
        return $this->nativeFiles($user, 'MKCOL',
            '/remote.php/dav/files/' . $user . '/' . self::fixtureDir($dir))['code'];
    }

    /** Move a synthetic file between the home root and an isolated folder (never overwrites). The file ID is kept. */
    public function davMove(string $user, string $from, string $to): int {
        return $this->nativeFiles($user, 'MOVE',
            '/remote.php/dav/files/' . $user . '/' . self::davPath($from), null, false,
            ['Destination: ' . $this->serverRoot() . '/remote.php/dav/files/' . $user . '/' . self::davPath($to),
                'Overwrite: F'])['code'];
    }

    /** File or folder ID of a synthetic path through native WebDAV; 0 only when confirmed absent. */
    public function davFileIdAt(string $user, string $path): int {
        $r = $this->nativeFiles($user, 'PROPFIND',
            '/remote.php/dav/files/' . $user . '/' . self::davPath($path),
            '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
            . '<d:prop><oc:fileid/></d:prop></d:propfind>', false,
            ['Depth: 0', 'Content-Type: application/xml']);
        if ($r['code'] === 404) {
            return 0;
        }
        if (in_array($r['code'], [200, 207], true)
            && preg_match('~<oc:fileid>(\d+)</oc:fileid>~', $r['body'], $m) === 1) {
            return (int)$m[1];
        }
        throw new \RuntimeException('File ID lookup inconclusive: HTTP ' . $r['code']);
    }

    /** Delete an isolated synthetic folder (only a per-run tagged name is accepted). */
    public function davDeleteDir(string $user, string $dir): int {
        return $this->nativeFiles($user, 'DELETE',
            '/remote.php/dav/files/' . $user . '/' . self::fixtureDir($dir))['code'];
    }

    /**
     * Delete an isolated synthetic folder only while it is still the recorded folder: the current
     * ID is read natively and nothing is deleted when it differs. 404 only when the
     * path is confirmed empty, -404 for a DELETE 404 on a path that had just resolved, -1 when the
     * path now resolves to a different ID (nothing is deleted), -2 when the folder still has children
     * (nothing is deleted). Throws when the lookup is inconclusive.
     */
    public function davDeleteDirBound(string $user, string $dir, int $dirId): int {
        if ($dirId <= 0) {
            throw new \InvalidArgumentException('A recorded folder ID is required');
        }
        $url = '/remote.php/dav/files/' . $user . '/' . self::fixtureDir($dir);
        $r = $this->nativeFiles($user, 'PROPFIND', $url,
            '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
            . '<d:prop><oc:fileid/></d:prop></d:propfind>', false,
            ['Depth: 0', 'Content-Type: application/xml']);
        if ($r['code'] === 404) {
            return 404;
        }
        if (!in_array($r['code'], [200, 207], true)
            || preg_match('~<oc:fileid>(\d+)</oc:fileid>~', $r['body'], $id) !== 1) {
            throw new \RuntimeException('Folder lookup before delete inconclusive: HTTP ' . $r['code']);
        }
        if ((int)$id[1] !== $dirId) {
            return -1;
        }
        // The collection is deleted only when it has no children (Depth:1 lists the folder itself
        // plus any child), so a fixture that is still inside it is never removed with it.
        $children = $this->nativeFiles($user, 'PROPFIND', $url,
            '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
            . '<d:prop><oc:fileid/></d:prop></d:propfind>', false,
            ['Depth: 1', 'Content-Type: application/xml']);
        if (!in_array($children['code'], [200, 207], true)) {
            throw new \RuntimeException('Folder listing before delete inconclusive: HTTP ' . $children['code']);
        }
        if (preg_match_all('~<(?:[A-Za-z0-9_-]+:)?response[\s>]~', $children['body']) !== 1) {
            return -2;
        }
        // HTTP-only limit: a collection ETag is not a usable If-Match precondition (Nextcloud answers
        // 412 for it even right after the lookup), so the recorded-ID check above is the guard. The
        // name is confined to the per-run random fixture namespace by fixtureDir().
        $code = $this->nativeFiles($user, 'DELETE', $url)['code'];
        return $code === 404 ? -404 : $code;
    }

    public function davDelete(string $user, string $name): int {
        return $this->nativeFiles($user, 'DELETE',
            '/remote.php/dav/files/' . $user . '/' . self::davName($name))['code'];
    }

    /**
     * Delete a synthetic file only while it is still the recorded file: the current file ID and
     * ETag are read natively and the DELETE carries the ETag as a server-side If-Match
     * precondition, so a replacement that took the name in between is refused with 412 instead
     * of being deleted. Returns the HTTP status; 404 only when the path is confirmed empty,
     * -404 for a DELETE 404 on a path that had just resolved (inconclusive), and -1 when the
     * path now resolves to a different file ID (nothing is deleted). Throws when the lookup
     * itself is inconclusive.
     */
    public function davDeleteBound(string $user, string $name, int $fileId): int {
        if ($fileId <= 0) {
            throw new \InvalidArgumentException('A recorded file ID is required');
        }
        // HTTP-only limit: If-Match compares the ETag of whatever file is at the path now, not its
        // file ID, and Nextcloud allows distinct files to share an ETag, so the ID check above the
        // DELETE cannot be made atomic here. Destructive cleanup is therefore confined to the
        // isolated fixture namespace: create-only synthetic files whose name carries a per-run
        // random tag that no other actor knows. Any other name is refused.
        if (preg_match('/^(?:earlier-)?lf-evidence-[A-Za-z0-9._-]*[0-9a-f]{8}[A-Za-z0-9._-]*\.txt$/D', $name) !== 1) {
            throw new \InvalidArgumentException('Cleanup is limited to isolated synthetic fixtures');
        }
        $r = $this->nativeFiles($user, 'PROPFIND',
            '/remote.php/dav/files/' . $user . '/' . self::davName($name),
            '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
            . '<d:prop><oc:fileid/><d:getetag/></d:prop></d:propfind>', false,
            ['Depth: 0', 'Content-Type: application/xml']);
        if ($r['code'] === 404) {
            return 404;
        }
        if (!in_array($r['code'], [200, 207], true)
            || preg_match('~<oc:fileid>(\d+)</oc:fileid>~', $r['body'], $id) !== 1
            || preg_match('~<d:getetag>(.*?)</d:getetag>~s', $r['body'], $etag) !== 1) {
            throw new \RuntimeException('File lookup before delete inconclusive: HTTP ' . $r['code']);
        }
        if ((int)$id[1] !== $fileId) {
            return -1;
        }
        $code = $this->nativeFiles($user, 'DELETE',
            '/remote.php/dav/files/' . $user . '/' . self::davName($name), null, false,
            ['If-Match: ' . html_entity_decode($etag[1], ENT_QUOTES | ENT_XML1)])['code'];
        return $code === 404 ? -404 : $code;
    }

    /**
     * Native Nextcloud share of a synthetic file: type 0 = user (read only), 3 = public link.
     *
     * @return array{code:int,id:int}
     */
    public function share(string $user, string $name, int $type, ?string $with = null, bool $viewOnly = false, int $expectedFileId = 0): array {
        $fields = ['path' => '/' . self::davName($name), 'shareType' => $type, 'permissions' => 1];
        if ($viewOnly) {
            // Native share attribute that disables downloads (view only).
            $fields['attributes'] = json_encode([['scope' => 'permissions', 'key' => 'download', 'value' => false]],
                JSON_THROW_ON_ERROR);
        }
        if ($with !== null) {
            $fields['shareWith'] = $with;
        }
        if ($expectedFileId > 0) {
            // The Sharing API accepts only a path: the path is resolved to the recorded file ID
            // first, and nothing is created when it no longer names that file (or cannot be
            // resolved). The window between this check and the POST cannot be closed by the API.
            try {
                $current = $this->davFileId($user, $name);
            } catch (\Throwable) {
                $current = -1;
            }
            if ($current !== $expectedFileId) {
                return ['code' => 409, 'id' => 0];
            }
        }
        // A unique per-call marker travels with the share (native note for user shares, label
        // for link shares), so a share whose create response is lost can be found and removed
        // even when the path no longer names the intended file.
        $marker = 'lf-fixture-' . bin2hex(random_bytes(8));
        $fields[$type === 3 ? 'label' : 'note'] = $marker;
        // The field that carries the marker: recovery matches it by exact equality there only.
        $this->markerFields[$marker] = $type === 3 ? 'label' : 'note';
        // Registered before the POST and kept until a conclusive outcome, so shutdown cleanup can
        // still remove a share whose response or immediate recovery was lost.
        $this->pendingShareMarkers[$marker] = $user;
        try {
            $r = $this->nativeFiles($user, 'POST', '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json',
                http_build_query($fields), true);
        } catch (\Throwable $e) {
            // The POST outcome is unknown: the server may still commit the share, so an empty
            // listing never clears this marker (not even on the conclusive pass).
            $this->uncertainShareMarkers[$marker] = true;
            try {
                $this->recoverPendingShares();
            } catch (\Throwable) {
                // recovery is best effort here; the marker stays pending for shutdown cleanup
            }
            throw $e;
        }
        $decoded = json_decode($r['body'], true);
        $id = (int)($decoded['ocs']['data']['id'] ?? 0);
        if ($id > 0 && (string)($decoded['ocs']['data'][$type === 3 ? 'label' : 'note'] ?? '') !== $marker) {
            // The answer does not carry this call's marker: the ID may name a share this call did
            // not create. It is neither tracked nor removed; the marker stays pending and uncertain
            // so marker-based recovery still finds any share this call really created.
            $this->uncertainShareMarkers[$marker] = true;
            return ['code' => 409, 'id' => 0];
        }
        if ($id > 0) {
            // The ID is recorded below; the marker is no longer needed.
            unset($this->pendingShareMarkers[$marker]);
        } elseif ($r['code'] < 400 || $r['code'] >= 500 || $r['code'] === 408 || $r['code'] === 403) {
            // No usable ID without a 4xx that confirms nothing was created (timeout, gateway or
            // server error, or a success answer without an ID): the share may still exist or appear.
            // A 403 is not such proof: Sharing can insert the share and then fail in post-create work.
            $this->uncertainShareMarkers[$marker] = true;
        }
        if ($id > 0) {
            $this->ownedShares[$user . ':' . $id] = true;
            $this->sharedNames[$user . ':' . $id] = $name;
            // The file the share was created on: the native share answer names it (item_source).
            $source = (int)($decoded['ocs']['data']['item_source'] ?? 0);
            // The native share API only accepts a path. When the caller recorded the fixture file ID,
            // the share's own item_source must name it; otherwise (including an answer without
            // item_source) the share may have landed on another file that took the path, so it is
            // removed at once and reported as not created. This is decided before any DAV lookup,
            // so a lookup failure can never discard the known share ID.
            if ($expectedFileId > 0 && $source !== $expectedFileId) {
                $this->sharedFileIds[$user . ':' . $id] = $source;
                try {
                    $removed = $this->unshare($user, $id);
                } catch (\Throwable) {
                    // A transport failure proves nothing: keep the ID for cleanup.
                    $removed = 0;
                }
                // Only a confirmed removal drops the ID; otherwise it is kept so cleanup can retry.
                return ['code' => 409, 'id' => $removed === 200 ? 0 : $id];
            }
            if ($source <= 0) {
                try {
                    $source = $this->davFileId($user, $name);
                } catch (\Throwable) {
                    // Unknown source (0): the share ID stays recorded for cleanup.
                    $source = 0;
                }
            }
            $this->sharedFileIds[$user . ':' . $id] = $source;
        }
        return ['code' => $r['code'], 'id' => $id];
    }

    /** @var array<string,string> Owner of each share-create marker whose outcome is not yet conclusive. */
    private array $pendingShareMarkers = [];

    /** @var array<string,true> Shares this harness created (recorded ID) or matched by an exact marker. */
    private array $ownedShares = [];

    /**
     * Adopts a listed share for every pending marker of this user whose exact value sits in the
     * marker's own field. Only associates and records ownership; a marker is cleared solely after
     * a confirmed deletion by ID.
     *
     * @param array<string,mixed> $entry
     */
    private function adoptMarkerMatch(string $user, int $shareId, array $entry): void {
        foreach ($this->pendingShareMarkers as $marker => $markerUser) {
            if ($markerUser === $user
                && (string)($entry[$this->markerFields[$marker] ?? 'note'] ?? '') === (string)$marker) {
                $this->markerShareIds[$marker][$shareId] = $shareId;
                $this->ownedShares[$user . ':' . $shareId] = true;
            }
        }
    }

    /** Whether any share-create marker still has an unresolved outcome. */
    public function hasPendingShareMarkers(): bool {
        return $this->pendingShareMarkers !== [];
    }

    /** Whether this run created the share; a file-ID match alone never authorizes its deletion. */
    public function shareOwned(string $user, int $shareId): bool {
        return isset($this->ownedShares[$user . ':' . $shareId]);
    }

    /** @var array<string,string> Share field ('note' or 'label') that carries each marker. */
    private array $markerFields = [];

    /** @var array<string,bool> Markers whose POST threw: the create outcome is unknown. */
    private array $uncertainShareMarkers = [];

    /** @var array<string,array<int,int>> Share IDs found by each marker (for confirmation by ID). */
    private array $markerShareIds = [];

    /**
     * Removes every share carrying a pending marker of this harness (native listing with the OCS
     * header). A marker is cleared only after the listing completed and each matching share was
     * removed; a failure leaves it pending for another attempt. Returns the markers still pending.
     *
     * @return list<string>
     */
    public function recoverPendingShares(bool $conclusive = false): array {
        foreach ($this->pendingShareMarkers as $marker => $user) {
            // A share found by this marker earlier and later confirmed deleted by its ID (for
            // example through the file-ID recovery) resolves the marker; an empty listing alone
            // never does for a marker that was never matched.
            $knownIds = $this->markerShareIds[$marker] ?? [];
            if ($knownIds !== [] && array_reduce($knownIds,
                function (bool $all, int $id) use ($user): bool {
                    if (!$all) {
                        return false;
                    }
                    if ($this->shareDeletionConfirmed($user, $id)) {
                        return true;
                    }
                    // A DELETE whose answer was lost: the discovered ID is deleted again by ID (an
                    // owner listing can omit a share whose node no longer resolves, so absence
                    // from it is not proof). Only 200, or 404 with a verified absence, confirms.
                    try {
                        $code = $this->unshare($user, $id);
                        return $code === 200 || ($code === 404 && !$this->shareExists($user, $id));
                    } catch (\Throwable) {
                        return false;
                    }
                }, true)) {
                unset($this->pendingShareMarkers[$marker], $this->uncertainShareMarkers[$marker], $this->markerShareIds[$marker]);
                continue;
            }
            try {
                $list = $this->nativeFiles($user, 'GET', '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json', null, true);
                $data = json_decode($list['body'], true)['ocs']['data'] ?? null;
                if ($list['code'] !== 200 || !is_array($data)) {
                    continue;
                }
                // An empty listing right after a failed POST proves nothing (the server may still
                // commit the share): only a conclusive (final) pass clears a marker without a match.
                $clean = true;
                $matched = false;
                foreach ($data as $candidate) {
                    // Exact equality in the field the marker was sent in: a longer note or label
                    // of another share that merely contains the marker is never adopted.
                    $field = $this->markerFields[$marker] ?? 'note';
                    if (is_array($candidate) && (string)($candidate[$field] ?? '') === (string)$marker
                        && (int)($candidate['id'] ?? 0) > 0) {
                        $matched = true;
                        $this->ownedShares[$user . ':' . (int)$candidate['id']] = true;
                        $this->markerShareIds[$marker][(int)$candidate['id']] = (int)$candidate['id'];
                        // The identity shareExists() needs to confirm absence later (its 404 path is
                        // scoped by the file ID and name) is saved before the DELETE, in case its
                        // answer is lost. The name is stored only when the path maps to that ID.
                        $sourceId = (int)($candidate['item_source'] ?? 0);
                        $key = $user . ':' . (int)$candidate['id'];
                        if ($sourceId > 0 && ($this->sharedFileIds[$key] ?? 0) <= 0) {
                            $this->sharedFileIds[$key] = $sourceId;
                        }
                        if ($sourceId > 0 && !isset($this->sharedNames[$key])) {
                            $listedName = basename((string)($candidate['path'] ?? ''));
                            try {
                                if ($listedName !== '' && $this->davFileId($user, $listedName) === $sourceId) {
                                    $this->sharedNames[$key] = $listedName;
                                }
                            } catch (\Throwable) {
                                // The name stays unknown; the listing-based absence check still applies.
                            }
                        }
                        $code = $this->unshare($user, (int)$candidate['id']);
                        $clean = $clean && ($code === 200 || ($code === 404 && !$this->shareExists($user, (int)$candidate['id'])));
                    }
                }
                if ($clean && ($matched || ($conclusive && !isset($this->uncertainShareMarkers[$marker])))) {
                    unset($this->pendingShareMarkers[$marker], $this->uncertainShareMarkers[$marker]);
                }
            } catch (\Throwable) {
                // inconclusive: the marker stays pending
            }
        }
        return array_map('strval', array_keys($this->pendingShareMarkers));
    }

    /** @var array<string,string> Synthetic file name of each share this harness created. */
    private array $sharedNames = [];

    /** @var array<string,int> File ID each recorded share was created on (0 = unknown). */
    private array $sharedFileIds = [];

    /** Whether native Sharing still answers for the share (a locked deletion also answers 404 to DELETE). */
    public function shareExists(string $user, int $shareId): bool {
        $code = $this->nativeFiles($user, 'GET',
            '/ocs/v2.php/apps/files_sharing/api/v1/shares/' . $shareId . '?format=json', null, true)['code'];
        if ($code === 200) {
            return true;
        }
        if ($code === 404) {
            // The share API also answers 404 when a provider lookup or formatting fails, so a
            // single 404 is not proof. This harness runs over HTTP only (no server bootstrap):
            // absence is confirmed by the native listing of the user's own shares, which must
            // answer 200 and must not contain the ID.
            $list = $this->nativeFiles($user, 'GET',
                '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json', null, true);
            $decoded = json_decode($list['body'], true);
            $entries = $decoded['ocs']['data'] ?? null;
            if ($list['code'] !== 200 || !is_array($entries)) {
                throw new \RuntimeException('Share listing status HTTP ' . $list['code'] . ' cannot confirm absence');
            }
            foreach ($entries as $entry) {
                if (is_array($entry) && (int)($entry['id'] ?? 0) === $shareId) {
                    throw new \RuntimeException('Share ' . $shareId . ' answers 404 but is still listed');
                }
            }
            if (isset($this->deletedShares[$user . ':' . $shareId])) {
                // A successful DELETE (HTTP 200) for this exact share was observed earlier.
                return false;
            }
            // 404 plus an absent listing entry can also mean the share's file could not be
            // resolved while the share still exists (or a DELETE succeeded but its response was
            // lost). Independent check: the recorded file must still resolve to a nonzero ID and
            // the path-scoped listing must answer 200 without the share; otherwise inconclusive.
            $name = $this->sharedNames[$user . ':' . $shareId] ?? null;
            $recordedFileId = $this->sharedFileIds[$user . ':' . $shareId] ?? 0;
            $currentFileId = $name === null ? 0 : $this->davFileId($user, $name);
            // The name must still resolve to the very file the share was created on: a different
            // file now at that path would make the path-scoped listing say nothing about the share.
            if ($name !== null && $currentFileId > 0 && $recordedFileId > 0 && $currentFileId === $recordedFileId) {
                $scoped = $this->nativeFiles($user, 'GET',
                    '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json&path=' . rawurlencode('/' . $name),
                    null, true);
                $scopedEntries = json_decode($scoped['body'], true)['ocs']['data'] ?? null;
                if ($scoped['code'] === 200 && is_array($scopedEntries)) {
                    foreach ($scopedEntries as $entry) {
                        if (is_array($entry) && (int)($entry['id'] ?? 0) === $shareId) {
                            throw new \RuntimeException('Share ' . $shareId . ' is still listed for its file');
                        }
                    }
                    // The path must still resolve to the recorded file after the listing; a lookup
                    // that is inconclusive (it throws) or a different ID leaves absence unproven.
                    if ($this->davFileId($user, $name) === $recordedFileId) {
                        // Retain the verified absence: the fixture may be deleted next, after
                        // which this path-scoped check can no longer be repeated.
                        $this->deletedShares[$user . ':' . $shareId] = true;
                        return false;
                    }
                }
            }
            throw new \RuntimeException('Share ' . $shareId . ' absence is inconclusive: 404 without a confirmed deletion');
        }
        // Anything else (for example 503) does not prove the share was removed: fail so the
        // caller or the shutdown cleanup retries instead of recording a false success.
        throw new \RuntimeException('Unexpected share lookup status HTTP ' . $code);
    }

    public function unshare(string $user, int $shareId): int {
        $code = $this->nativeFiles($user, 'DELETE',
            '/ocs/v2.php/apps/files_sharing/api/v1/shares/' . $shareId . '?format=json', null, true)['code'];
        if ($code === 200) {
            $this->deletedShares[$user . ':' . $shareId] = true;
        }
        return $code;
    }

    /**
     * IDs of the user's native shares for one synthetic file, listed path-scoped; used to
     * recover a share whose create response was lost. Throws unless the listing answers 200.
     *
     * @return list<int>
     */
    public function sharesForFile(string $user, string $name, ?int $onlyFileId = null): array {
        $r = $this->nativeFiles($user, 'GET',
            '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json&path=' . rawurlencode('/' . self::davName($name)),
            null, true);
        $entries = json_decode($r['body'], true)['ocs']['data'] ?? null;
        if ($r['code'] === 404) {
            // The share API also answers 404 when it cannot lock an existing file: only a native
            // WebDAV 404 for the fixture proves that no share can be attached to it.
            $probe = $this->nativeFiles($user, 'PROPFIND',
                '/remote.php/dav/files/' . $user . '/' . self::davName($name), '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/></d:prop></d:propfind>',
                false, ['Depth: 0', 'Content-Type: application/xml']);
            // A missing path proves nothing about shares (Sharing is bound to the file ID, and the
            // fixture may have been renamed or moved): callers recover by ID with sharesForFileId().
            throw new \RuntimeException('Share listing 404 is inconclusive; fixture path state is HTTP ' . $probe['code']);
        }
        if ($r['code'] !== 200 || !is_array($entries)) {
            throw new \RuntimeException('Share listing for fixture failed: HTTP ' . $r['code']);
        }
        $ids = [];
        foreach ($entries as $entry) {
            // With $onlyFileId, an entry of a different file (another file now at the path), or one
            // that does not report its source, is never returned.
            if (is_array($entry) && (int)($entry['id'] ?? 0) > 0
                && ($onlyFileId === null || (int)($entry['item_source'] ?? 0) === $onlyFileId)) {
                $ids[] = (int)$entry['id'];
                // Exact marker ownership is recorded for scoped listings too (never from item_source).
                $this->adoptMarkerMatch($user, (int)$entry['id'], $entry);
                // Lets shareExists() run its path-scoped absence check for a recovered share.
                $this->sharedNames[$user . ':' . (int)$entry['id']] ??= $name;
                $listedSource = (int)($entry['item_source'] ?? 0);
                if ($listedSource > 0) {
                    // An unknown source (0) is replaced; a conflicting positive ID is kept.
                    if (($this->sharedFileIds[$user . ':' . (int)$entry['id']] ?? 0) <= 0) {
                        $this->sharedFileIds[$user . ':' . (int)$entry['id']] = $listedSource;
                    }
                }
            }
        }
        return $ids;
    }

    /**
     * IDs of the user's native shares whose item_source is the recorded file ID, from the owner's
     * full native share listing (independent of the current path). Throws unless it answers 200
     * with an array. The file ID is always recorded; the name only if it still resolves to that ID.
     *
     * @return list<int>
     */
    public function sharesForFileId(string $user, int $fileId, string $name): array {
        if ($fileId <= 0) {
            throw new \InvalidArgumentException('A recorded file ID is required');
        }
        $r = $this->nativeFiles($user, 'GET',
            '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json', null, true);
        $entries = json_decode($r['body'], true)['ocs']['data'] ?? null;
        if ($r['code'] !== 200 || !is_array($entries)) {
            throw new \RuntimeException('Owner share listing failed: HTTP ' . $r['code']);
        }
        $ids = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && (int)($entry['id'] ?? 0) > 0 && (int)($entry['item_source'] ?? 0) === $fileId) {
                $shareId = (int)$entry['id'];
                $ids[] = $shareId;
                if (($this->sharedFileIds[$user . ':' . $shareId] ?? 0) <= 0) {
                    $this->sharedFileIds[$user . ':' . $shareId] = $fileId;
                }
                // Keep the marker-to-ID association when this fallback listing finds a share whose
                // create response was lost, so confirmed deletion of the ID later clears the marker.
                $this->adoptMarkerMatch($user, $shareId, $entry);
                try {
                    // A renamed fixture is still found by item_source: the listed basename is used
                    // only when it is a plain synthetic name and a DAV probe confirms the recorded
                    // file ID (a replacement at the old path is never trusted).
                    $listed = basename((string)($entry['path'] ?? ''));
                    if ($listed !== '' && $listed !== $name && preg_match('/^[A-Za-z0-9._-]+$/D', $listed) === 1
                        && $this->davFileId($user, $listed) === $fileId) {
                        $this->sharedNames[$user . ':' . $shareId] = $listed;
                    } elseif ($this->davFileId($user, $name) === $fileId) {
                        $this->sharedNames[$user . ':' . $shareId] ??= $name;
                    }
                } catch (\Throwable) {
                    // The name is optional: the IDs from the successful owner listing are kept.
                }
            }
        }
        return $ids;
    }

    /** Whether this share's deletion (HTTP 200, or a verified absence) was already confirmed. */
    public function shareDeletionConfirmed(string $user, int $shareId): bool {
        return isset($this->deletedShares[$user . ':' . $shareId]);
    }

    /** @var array<string,true> Shares whose deletion native Sharing confirmed (DELETE 200 or verified absence). */
    private array $deletedShares = [];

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
     * Additive, deterministic start barrier for two requests (parallel() is unchanged).
     *
     * Each request is sent over its own loopback socket with the complete header block and
     * every body byte except the last, so the server holds both connections open and cannot
     * start either handler before the test releases them. Only after BOTH requests are armed
     * does the harness send the final byte of each back-to-back, so the two handlers start
     * together. Nothing depends on response codes, sleeps or timing guesses. When $release
     * is false (negative control) or arming does not complete within $armTimeout, nothing is
     * released, the sockets are closed in finally, and released=false is returned.
     *
     * @param array{user:string,method:string,path:string,data:array<string,mixed>} $a
     * @param array{user:string,method:string,path:string,data:array<string,mixed>} $b
     * @return array{armed:int,released:bool,sent:int,results:array<int,array{code:int,body:array<string,mixed>}>}
     */
    public function parallelBarrier(array $a, array $b, bool $release = true,
        float $armTimeout = 5.0, float $readTimeout = 20.0): array {
        $parts = parse_url($this->baseUrl);
        $scheme = (string)($parts['scheme'] ?? 'http');
        $host = (string)($parts['host'] ?? '');
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $prefix = (string)($parts['path'] ?? '');
        $requests = [];
        foreach ([$a, $b] as $spec) {
            if (!in_array($spec['user'], ['lfmaintestA', 'lfmaintestB'], true)) {
                throw new \InvalidArgumentException('Only synthetic test identities are allowed');
            }
            if (!str_starts_with($spec['path'], '/') || str_contains($spec['path'], '//')
                || str_contains($spec['path'], '..')) {
                throw new \InvalidArgumentException('Invalid test route');
            }
            $appId = $spec['module'] ?? null;
            $target = $prefix;
            if ($appId !== null) {
                if ($appId !== 'librefinance' && !preg_match('/^librefinance_[a-z][a-z0-9_]+$/', $appId)) {
                    throw new \InvalidArgumentException('Invalid synthetic test module');
                }
                $internal = $appId === 'librefinance' || in_array($appId, [
                    'librefinance_reports', 'librefinance_banking',
                    'librefinance_invoicing', 'librefinance_obligations',
                ], true);
                if (!$internal) {
                    $target = str_replace('/apps/librefinance/api', '/apps/' . $appId . '/api', $target);
                }
            }
            $body = json_encode($spec['data'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
                | JSON_PRESERVE_ZERO_FRACTION);
            $head = $spec['method'] . ' ' . $target . $spec['path'] . " HTTP/1.1\r\n"
                . 'Host: ' . $host . ($parts['port'] ?? null ? ':' . $port : '') . "\r\n"
                . 'Authorization: Basic ' . base64_encode($spec['user'] . ':' . $this->password) . "\r\n"
                . "OCS-APIREQUEST: true\r\nAccept: application/json\r\n"
                . "Content-Type: application/json\r\nContent-Length: " . strlen($body)
                . "\r\nConnection: close\r\n\r\n";
            $requests[] = $head . $body;
        }
        $sockets = [];
        $armed = 0;
        try {
            $deadline = microtime(true) + $armTimeout;
            foreach ($requests as $bytes) {
                $left = max(0.1, $deadline - microtime(true));
                $socket = @stream_socket_client(($scheme === 'https' ? 'ssl' : 'tcp') . '://' . $host . ':' . $port,
                    $errno, $errstr, $left, STREAM_CLIENT_CONNECT,
                    stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]));
                if ($socket === false) {
                    break;
                }
                $sockets[] = $socket;
                $held = substr($bytes, 0, -1);
                for ($sent = 0; $sent < strlen($held);) {
                    $n = @fwrite($socket, substr($held, $sent));
                    if ($n === false || $n === 0) {
                        break 2;
                    }
                    $sent += $n;
                }
                ++$armed;
            }
            if ($armed !== 2 || !$release) {
                return ['armed' => $armed, 'released' => false, 'sent' => 0, 'results' => []];
            }
            // Both are armed: release the final byte of each together.
            $sentFinal = 0;
            foreach ($sockets as $i => $socket) {
                if (@fwrite($socket, substr($requests[$i], -1)) !== 1) {
                    return ['armed' => $armed, 'released' => false, 'sent' => $sentFinal, 'results' => []];
                }
                ++$sentFinal;
            }
            $buffers = ['', ''];
            $open = [0, 1];
            $deadline = microtime(true) + $readTimeout;
            while ($open !== [] && microtime(true) < $deadline) {
                $read = [];
                foreach ($open as $i) {
                    $read[] = $sockets[$i];
                }
                $write = $except = null;
                if (@stream_select($read, $write, $except, 1) === false) {
                    break;
                }
                foreach ($read as $socket) {
                    $i = array_search($socket, $sockets, true);
                    $chunk = fread($socket, 65536);
                    if ($chunk === false || ($chunk === '' && feof($socket))) {
                        $open = array_values(array_diff($open, [$i]));
                    } else {
                        $buffers[$i] .= $chunk;
                    }
                }
            }
            $results = [];
            foreach ($buffers as $raw) {
                $results[] = self::decodeRaw($raw);
            }
            return ['armed' => $armed, 'released' => true, 'sent' => $sentFinal, 'results' => $results];
        } finally {
            foreach ($sockets as $socket) {
                @fclose($socket);
            }
        }
    }

    /** @return array{code:int,body:array<string,mixed>} */
    private static function decodeRaw(string $raw): array {
        $split = strpos($raw, "\r\n\r\n");
        if ($split === false || preg_match('#^HTTP/\d(?:\.\d)? (\d{3})#', $raw, $m) !== 1) {
            return ['code' => 0, 'body' => ['unexpected_non_http' => mb_substr($raw, 0, 150)]];
        }
        $headers = strtolower(substr($raw, 0, $split));
        $payload = substr($raw, $split + 4);
        if (str_contains($headers, 'transfer-encoding: chunked')) {
            $decoded = '';
            while ($payload !== '' && ($eol = strpos($payload, "\r\n")) !== false) {
                $size = (int)hexdec(trim(explode(';', substr($payload, 0, $eol))[0]));
                if ($size === 0) {
                    break;
                }
                $decoded .= substr($payload, $eol + 2, $size);
                $payload = substr($payload, $eol + 2 + $size + 2);
            }
            $payload = $decoded;
        }
        $json = json_decode($payload, true);
        return ['code' => (int)$m[1], 'body' => is_array($json) ? $json
            : ['unexpected_non_json' => mb_substr($payload, 0, 150)]];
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
