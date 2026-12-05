<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Evidence\EvidenceReference;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;

/**
 * Server-owned financial evidence references over native Nextcloud Files.
 *
 * Every operation performs two independent checks: the current workspace
 * capability (AccessService) and native read access of the acting user to the
 * file node (IRootFolder user folder). A file ID or a share link never grants
 * financial access, and a workspace role never grants file access. Only the
 * file ID, an immutable version identifier and the SHA-256 are persisted; no
 * path, name or byte is stored or returned, and original content leaves only
 * through download(), after the exact hash is re-verified.
 *
 * Version identity is the node's modification time and entity tag, plus the
 * newest stored revision of the native version manager when available. A change,
 * replacement, deletion, revocation or unshare yields the explicit
 * "unavailable" status; the historical reference is never reinterpreted as a
 * newer version.
 */
final class EvidenceService {
    public const MAX_BYTES = 16777216;
    private const TOKEN = '/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$/D';

    /** Set by observe() when the live content exceeded MAX_BYTES; reset on every observation. */
    private bool $overLimit = false;

    public function __construct(
        private IDBConnection $db,
        private AccessService $access,
        private WriteService $writer,
        private IRootFolder $root,
        private IUserManager $users,
        private ContainerInterface $container,
    ) {}

    /**
     * Link an observed file version as immutable evidence of an explicit subject.
     *
     * @return array<string,mixed>
     */
    public function link(int $spaceId, int $fileId, string $subjectType, string $subjectId,
        string $kind = EvidenceReference::ORIGINAL, ?string $derivativeId = null): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        $uid = $this->access->uid();
        // Validate the typed contract before touching the file.
        new EvidenceReference($spaceId, 'ev' . str_repeat('0', 32), $subjectType, $subjectId,
            $fileId, 'v0', str_repeat('0', 64), $kind, $derivativeId);
        if ($derivativeId !== null) {
            $parent = $this->find($spaceId, $derivativeId);
            // Native access to the original comes first: a caller who cannot read it gets the
            // same answer as for an absent original, so no subject binding is confirmed.
            // The by-ID lookup can answer from a stale filecache entry, so the live backend
            // must also confirm the original is readable (its bytes need not match the hash).
            if ($parent !== null && !$this->liveReadable($this->file($uid, (int)$parent['file_id']))) {
                $parent = null;
            }
            if ($parent === null || $parent['kind'] !== EvidenceReference::ORIGINAL
                || $parent['state'] !== 'active'
                || $parent['subject_type'] !== $subjectType || $parent['subject_id'] !== $subjectId) {
                throw new DomainException('evidence_not_found');
            }
        }
        $node = $this->file($uid, $fileId);
        if ($node === null) {
            throw new DomainException('file_not_found');
        }
        // No early size check on the cached node: observe() verifies the cache against the
        // backend first (a stale entry is a missing file) and then rejects an oversized file
        // without reading it, so evidence_too_large is only reported for a file that exists.
        [$versionId, $sha256] = $this->observe($uid, $node);
        if ($versionId === null || $sha256 === null) {
            // An existing file beyond the limit (found while observing) is reported as such,
            // instead of as missing. Nothing has been written at this point.
            throw new DomainException($this->overLimit ? 'evidence_too_large' : 'file_not_found');
        }
        $evidenceId = 'ev' . bin2hex(random_bytes(16));
        $reference = new EvidenceReference($spaceId, $evidenceId, $subjectType, $subjectId,
            $fileId, $versionId, $sha256, $kind, $derivativeId);
        $now = time();
        if ($derivativeId !== null) {
            // Re-check native access to the original after the observation and right before the
            // write transaction. The live read can block on remote storage, so it must never run
            // while the write lock is held; the parent's state is still re-checked under the lock.
            // This narrows, but cannot close, a race with a concurrent native share change.
            $originalNow = $this->find($spaceId, $derivativeId);
            if ($originalNow === null
                || !$this->liveReadable($this->file($uid, (int)$originalNow['file_id']))) {
                throw new DomainException('evidence_not_found');
            }
        }
        // Row and audit record commit together: a failed audit leaves no active
        // reference whose ID the caller never learned, so a retry cannot duplicate it.
        $this->db->beginTransaction();
        try {
            if ($derivativeId !== null) {
                // Serialize with revoke(): the same-value update takes the parent's row
                // lock, so revocation either committed first (seen below) or waits for us.
                $lock = $this->db->getQueryBuilder();
                $lock->update('lf_evidence')
                    ->set('state', $lock->createNamedParameter('active'))
                    ->where($lock->expr()->eq('space_id', $lock->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($lock->expr()->eq('evidence_id', $lock->createNamedParameter($derivativeId)))
                    ->andWhere($lock->expr()->eq('state', $lock->createNamedParameter('active')));
                $lock->executeStatement();
                $current = $this->find($spaceId, $derivativeId);
                if ($current === null || $current['state'] !== 'active'
                    || $current['kind'] !== EvidenceReference::ORIGINAL) {
                    throw new DomainException('evidence_not_found');
                }
            }
            $this->writer->insert('lf_evidence', [
                'space_id' => $spaceId,
                'evidence_id' => $evidenceId,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'file_id' => $fileId,
                'version_id' => $versionId,
                'sha256' => $sha256,
                'kind' => $reference->kind,
                'derivative_id' => $reference->derivativeId,
                'state' => 'active',
                'created_by' => $uid,
                'created_at' => $now,
            ]);
            $row = $this->require($spaceId, $evidenceId);
            $this->audit($spaceId, $row, 'evidence.linked');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        // The reference keeps the observed historical version; its status is whatever a
        // fresh observation says now (the file may have changed while a derivative link
        // waited for its parent's lock). A completed link is never turned into an error.
        try {
            [$status, , $accessible, $state] = $this->resolve($row, $uid, null, null, false);
        } catch (\Throwable) {
            $status = EvidenceReference::UNAVAILABLE;
            $accessible = false;
            $state = (string)$row['state'];
        }
        $row['state'] = $state;
        // The committed link and its ID are always returned (no retry of a done write), but
        // file ID, version and hash only while the final check still confirms native access.
        return $accessible && $state === 'active'
            ? $this->view($row, $status)
            : $this->redacted($row, EvidenceReference::UNAVAILABLE);
    }

    /**
     * Read bounded reference metadata and the explicit status; never content.
     * Optional expected subject lets a consumer assert its own binding.
     *
     * @return array<string,mixed>
     */
    public function read(int $spaceId, string $evidenceId, ?string $subjectType = null,
        ?string $subjectId = null): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.read');
        $uid = $this->access->uid();
        $row = $this->require($spaceId, $evidenceId);
        [$status, , $accessible] = $this->resolve($row, $uid, $subjectType, $subjectId, false);
        // Report the state as of now, so a revocation that committed meanwhile is not hidden.
        $row = $this->find($spaceId, $evidenceId) ?? $row;
        $this->audit($spaceId, $row, 'evidence.read');
        // The file ID, version, hash and subject are disclosed only to an actor who also
        // has native access to the file and only while the reference is active; a role
        // alone, an unshared, deleted or revoked reference yields the redacted view.
        return $accessible && $row['state'] === 'active'
            ? $this->view($row, $status)
            : $this->redacted($row, EvidenceReference::UNAVAILABLE);
    }

    /**
     * Explicit original-content endpoint: re-verifies the exact SHA-256 over
     * the very bytes returned.
     *
     * @return array{content:string,name:string}
     */
    public function download(int $spaceId, string $evidenceId, ?string $subjectType = null,
        ?string $subjectId = null): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.read');
        $uid = $this->access->uid();
        $row = $this->require($spaceId, $evidenceId);
        // An incomplete or empty subject pair is a validation error (422, no audit event) for
        // every reference, before the kind decides anything.
        $this->assertSubjectPair($subjectType, $subjectId);
        // This route serves original content only; a derivative reference (its own file,
        // version and hash) is metadata-readable but never an original download.
        if ($row['kind'] !== EvidenceReference::ORIGINAL) {
            $this->audit($spaceId, $row, 'evidence.refused');
            throw new DomainException('evidence_unavailable');
        }
        [$status, $bytes] = $this->resolve($row, $uid, $subjectType, $subjectId, true);
        // (the third element, native file access, is only needed by read())
        if ($status !== EvidenceReference::AVAILABLE || $bytes === null
            || !hash_equals((string)$row['sha256'], EvidenceReference::hashBytes($bytes))) {
            $this->audit($spaceId, $row, 'evidence.refused');
            throw new DomainException('evidence_unavailable');
        }
        $this->audit($spaceId, $row, 'evidence.downloaded');
        return ['content' => $bytes, 'name' => (string)$row['evidence_id']];
    }

    /**
     * Fail-closed revocation. It only needs the financial capability: it
     * discloses nothing about the file and must remain possible after the
     * file was deleted or unshared. Idempotent; the row is never deleted.
     *
     * @return array<string,mixed>
     */
    public function revoke(int $spaceId, string $evidenceId): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.revoke');
        $row = $this->require($spaceId, $evidenceId);
        if ($row['state'] === 'active') {
            // State change and audit record commit together; a failed audit rolls
            // the revocation back so a retry can complete both.
            $this->db->beginTransaction();
            try {
                // Guarded update: only the request that actually changes the row
                // writes the audit event; a lost race stays idempotent and silent.
                $qb = $this->db->getQueryBuilder();
                $qb->update('lf_evidence')
                    ->set('state', $qb->createNamedParameter('revoked'))
                    ->set('revoked_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                    ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($qb->expr()->eq('evidence_id', $qb->createNamedParameter($evidenceId)))
                    ->andWhere($qb->expr()->eq('state', $qb->createNamedParameter('active')));
                $changed = $qb->executeStatement();
                $row = $this->require($spaceId, $evidenceId);
                if ($changed === 1) {
                    $this->audit($spaceId, $row, 'evidence.revoked');
                }
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        }
        // Revocation needs no file access, so it discloses nothing about the file.
        return $this->redacted($row, EvidenceReference::UNAVAILABLE);
    }

    /**
     * @param array<string,mixed> $row
     * @return array{0:string,1:?string,2:bool,3:string} status, the verified bytes when
     *     requested, whether the actor's own native node was found, and the reference
     *     state from the final lookup
     */
    private function resolve(array $row, string $uid, ?string $subjectType, ?string $subjectId,
        bool $withBytes): array {
        // null means omitted (use the stored binding); a supplied value must be nonempty
        // and supplied together with its pair.
        $this->assertSubjectPair($subjectType, $subjectId);
        $expectedType = $subjectType ?? (string)$row['subject_type'];
        $expectedId = $subjectId ?? (string)$row['subject_id'];
        // The revision suffix is provenance only; the comparison identity is the
        // mtime/etag/content base, so an unavailable Versions app never invalidates evidence.
        $reference = $this->reference($row, true);
        if ($row['state'] !== 'active') {
            return [EvidenceReference::UNAVAILABLE, null, false, (string)$row['state']];
        }
        $node = $this->file($uid, (int)$row['file_id']);
        if ($node === null) {
            // A revocation can commit after the caller's row was read: report the current state.
            $current = $this->find((int)$row['space_id'], (string)$row['evidence_id']);
            return [EvidenceReference::UNAVAILABLE, null, false, (string)($current['state'] ?? 'revoked')];
        }
        [$versionId, $sha256, $bytes] = $this->observe($uid, $node, $withBytes, false);
        $status = $reference->status((int)$row['space_id'], $expectedType, $expectedId,
            (int)$row['file_id'], $versionId, $sha256);
        // Access is the result of the final lookup: if the file vanished or became unreadable
        // while observing (observation failed), re-probe so a lost node is never reported as
        // accessible, while a changed but still readable file keeps the full unavailable view.
        // The by-ID lookup and isReadable() use cached entries, so a file already removed from
        // the backend could still resolve: require the live backend to confirm it as well.
        $accessible = $versionId !== null || $this->liveReadable($this->file($uid, (int)$row['file_id']));
        // Revocation can commit while the file is observed: neither metadata nor bytes may
        // leave unless the same workspace-scoped row is still active after the observation.
        $current = $this->find((int)$row['space_id'], (string)$row['evidence_id']);
        if ($current === null || $current['state'] !== 'active') {
            return [EvidenceReference::UNAVAILABLE, null, false, (string)($current['state'] ?? 'revoked')];
        }
        return [$status, $status === EvidenceReference::AVAILABLE ? $bytes : null, $accessible, 'active'];
    }

    /** Both subject values omitted, or both supplied and nonempty; anything else is invalid. */
    private function assertSubjectPair(?string $subjectType, ?string $subjectId): void {
        if (($subjectType === null) !== ($subjectId === null) || $subjectType === '' || $subjectId === '') {
            throw new DomainException('invalid_evidence_reference');
        }
        // Supplied values follow the same bounded token rule as link (EvidenceReference), so
        // a malformed filter is a validation error, never an "unavailable" mismatch.
        foreach ([$subjectType, $subjectId] as $token) {
            if ($token !== null && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$/D', $token) !== 1) {
                throw new DomainException('invalid_evidence_reference');
            }
        }
    }

    /**
     * Native node resolution through the acting user's own file view; a file
     * the actor cannot read (never shared, unshared, deleted) is simply absent.
     */
    private function file(string $uid, int $fileId): ?File {
        try {
            foreach ($this->root->getUserFolder($uid)->getById($fileId) as $node) {
                if ($node instanceof File && $node->isReadable() && !$this->downloadDisabled($node)) {
                    return $node;
                }
            }
        } catch (\Throwable) {
            // Fail closed and generic; never reveal why the node is unavailable.
        }
        return null;
    }

    /**
     * A share marked "not downloadable" (view only) must never release bytes: fopen() does not
     * enforce that attribute, only the WebDAV plugin does. Every content read resolves the node
     * through file(), so refusing here covers link, observe, read and download. Fails closed
     * when the share attributes cannot be determined.
     */
    private function downloadDisabled(File $node): bool {
        try {
            $storage = $node->getStorage();
            $shared = 'OCA\\Files_Sharing\\SharedStorage';
            if (!$storage->instanceOfStorage($shared)) {
                return false;
            }
            $inner = method_exists($storage, 'getInstanceOfStorage') ? $storage->getInstanceOfStorage($shared) : $storage;
            if ($inner === null || !method_exists($inner, 'getShare')) {
                return true;
            }
            return $inner->getShare()->getAttributes()?->getAttribute('permissions', 'download') === false;
        } catch (\Throwable) {
            return true;
        }
    }

    /** Native access confirmed against the storage backend, not only the filecache. */
    private function liveReadable(?File $node): bool {
        if ($node === null) {
            return false;
        }
        try {
            // On primary object storage file_exists()/isReadable() answer from the same
            // filecache entry, so only actually opening the stream proves the object exists.
            $handle = $node->fopen('r');
            if (!is_resource($handle)) {
                return false;
            }
            // The cached size is not trusted here (it may be stale): a failed read is a
            // failure, a byte proves access, and a clean EOF is an empty file that is
            // accepted on regular storage but confirmed against the backend on object storage.
            $first = fread($handle, 1);
            $eof = feof($handle);
            fclose($handle);
            if ($first === false) {
                return false;
            }
            if ($first !== '') {
                return true;
            }
            return $eof && $this->emptyObjectConfirmed($node, false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * A zero-byte read proves nothing on primary object storage: Nextcloud serves a cached
     * empty file from an in-memory stream without opening the stored object. There the
     * object store itself must confirm the object; when it cannot, fail closed. Other
     * backends really open the file, so an empty stream is a genuine observation.
     */
    private function emptyObjectConfirmed(File $node, bool $requireEmpty = true): bool {
        try {
            $storage = $node->getStorage();
            if (!$storage->instanceOfStorage('OC\\Files\\ObjectStore\\ObjectStoreStorage')) {
                return true;
            }
            // Walk every storage wrapper (trashbin, quota, ...) down to the backend that
            // declares the object store; the bound keeps a cyclic chain from looping.
            $candidate = $storage;
            for ($depth = 0; $candidate !== null && $depth < 16; $depth++) {
                if (method_exists($candidate, 'getObjectStore') && method_exists($candidate, 'getURN')) {
                    $store = $candidate->getObjectStore();
                    $urn = $candidate->getURN((int)$node->getId());
                    $metaData = 'OCP\\Files\\ObjectStore\\IObjectStoreMetaData';
                    if (interface_exists($metaData) && $store instanceof $metaData) {
                        // Live size of the stored object (a HEAD request on S3, which would
                        // reject a ranged read of an empty object); a missing object throws.
                        $meta = $store->getObjectMetaData($urn);
                        return isset($meta['size']) && (!$requireEmpty || (int)$meta['size'] === 0);
                    }
                    // Read the stored object itself: it must open and be empty at its end,
                    // so a replaced non-empty object never passes as the cached empty file.
                    $stream = $store->readObject($urn);
                    if (!is_resource($stream)) {
                        return false;
                    }
                    $first = fread($stream, 1);
                    $empty = ($first === '' || $first === false) && feof($stream);
                    fclose($stream);
                    // Readability only needs the object to exist and open; its cached size
                    // may be stale. Accepting empty content still requires the empty object.
                    return $first !== false && (!$requireEmpty || $empty);
                }
                $candidate = method_exists($candidate, 'getWrapperStorage') ? $candidate->getWrapperStorage() : null;
            }
        } catch (\Throwable) {
            // Cannot confirm: fail closed.
        }
        return false;
    }

    /**
     * Backend generation of the stored object (size, etag and modification markers reported by
     * the object store's own metadata call), or null when the storage is not an object store
     * or its object store has no metadata facility (unsupported: the fallback applies). A
     * metadata lookup that is supported but fails, or reports no marker at all, returns false,
     * which the observation treats as a failure so a version without the generation part is
     * never committed. Compared before the reads and at the final probe, it detects a
     * replacement that keeps the size, which an existence or size probe alone would accept.
     */
    private function objectGeneration(File $node): string|false|null {
        return $this->generationOf($this->objectMeta($node));
    }

    /**
     * One metadata response of the stored object: the array, null when the storage is not an
     * object store with a metadata facility (unsupported), or false when a supported lookup
     * failed.
     *
     * @return array<string,mixed>|false|null
     */
    private function objectMeta(File $node): array|false|null {
        $supported = false;
        try {
            $storage = $node->getStorage();
            if (!$storage->instanceOfStorage('OC\\Files\\ObjectStore\\ObjectStoreStorage')) {
                return null;
            }
            $candidate = $storage;
            for ($depth = 0; $candidate !== null && $depth < 16; $depth++) {
                if (method_exists($candidate, 'getObjectStore') && method_exists($candidate, 'getURN')) {
                    $store = $candidate->getObjectStore();
                    $metaData = 'OCP\\Files\\ObjectStore\\IObjectStoreMetaData';
                    if (!interface_exists($metaData) || !($store instanceof $metaData)) {
                        return null;
                    }
                    $supported = true;
                    $meta = $store->getObjectMetaData($candidate->getURN((int)$node->getId()));
                    return is_array($meta) ? $meta : false;
                }
                $candidate = method_exists($candidate, 'getWrapperStorage') ? $candidate->getWrapperStorage() : null;
            }
        } catch (\Throwable) {
            // A failed lookup on a supporting backend must fail the observation (false); before
            // support was established nothing is known about the backend, so it is unsupported.
            return $supported ? false : null;
        }
        return null;
    }

    /**
     * Generation string of one metadata response (null unsupported, false failed or without
     * any marker).
     *
     * @param array<string,mixed>|false|null $meta
     */
    private function generationOf(array|false|null $meta): string|false|null {
        if ($meta === null || $meta === false) {
            return $meta;
        }
        $parts = [];
        foreach (['size', 'Size', 'ContentLength', 'etag', 'ETag', 'mtime', 'LastModified',
            'VersionId', 'version'] as $key) {
            $value = $meta[$key] ?? null;
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('U.u');
            }
            if (is_scalar($value)) {
                $parts[] = $key . '=' . (string)$value;
            }
        }
        return $parts === [] ? false : implode('|', $parts);
    }

    /**
     * Final backend confirmation from one metadata response: existence, size and generation are
     * all read from the same answer, so they cannot describe different object states. A store
     * without metadata support keeps the stream fallback (and must have had no generation); on
     * an object store without a generation (for example Swift) a same-size replacement is
     * invisible to existence and size, so the complete bounded content is read once more and
     * must equal the buffered bytes (an unchanged object passes, a missing or different one
     * does not).
     */
    private function finalObjectProbe(File $node, bool $requireEmpty, ?string $generation,
        string $bytes): bool {
        $meta = $this->objectMeta($node);
        if ($meta === null) {
            if ($generation !== null) {
                return false;
            }
            if ($node->getStorage()->instanceOfStorage('OC\\Files\\ObjectStore\\ObjectStoreStorage')) {
                $again = $this->readAll($node);
                if ($again === null) {
                    return false;
                }
                if ($bytes !== '') {
                    // The full comparison is the content check and the last observation: a
                    // trailing existence probe would only be a later, weaker one.
                    return hash_equals($bytes, $again);
                }
                if ($again !== '') {
                    return false;
                }
            }
            return $this->emptyObjectConfirmed($node, $requireEmpty);
        }
        $final = $this->generationOf($meta);
        return $meta !== false && $final !== false && $final === $generation
            && isset($meta['size']) && (!$requireEmpty || (int)$meta['size'] === 0);
    }

    /** @return array{0:?string,1:?string,2:?string} version, SHA-256 and optionally the bytes */
    private function observe(string $uid, File $node, bool $withBytes = false,
        bool $withRevision = true): array {
        $this->overLimit = false;
        try {
            // The filecache must be current against the backend before the version
            // identity is trusted; otherwise bytes and version could disagree.
            if ($this->cacheStale($node)) {
                // Stale metadata never creates a link, but the live size decides the error: a
                // bounded stream read sets overLimit only when the live stream exceeds the limit
                // (evidence_too_large); anything else, including a missing object, stays not found.
                $this->readAll($node);
                return [null, null, null];
            }
            $versionId = $this->versionOf($uid, $node, $withRevision);
            // Captured before any byte is read; the final probe must see the same generation.
            $generation = $this->objectGeneration($node);
            if ($generation === false) {
                // The backend supports generation metadata but the lookup failed.
                return [null, null, null];
            }
            if ($node->getSize() > self::MAX_BYTES) {
                // The cached size alone never reports "too large": it may be stale (the object
                // may have shrunk or vanished). A bounded stream read confirms the limit: it
                // stops as soon as the live stream exceeds MAX_BYTES (and only then sets
                // overLimit); a live stream within the limit disagrees with the cached size,
                // which is a stale observation, and a missing object cannot be opened.
                $this->readAll($node);
                return [null, null, null];
            }
            $bytes = $this->readAll($node);
            if ($bytes === null) {
                return [null, null, null];
            }
            if ($bytes === '' && !$this->emptyObjectConfirmed($node)) {
                // An object store serves a cached empty file from memory: the live object may
                // have grown past the limit. Its own metadata size names the limit, never a
                // missing or unreadable object (those stay not found).
                $meta = $this->objectMeta($node);
                if (is_array($meta) && isset($meta['size']) && is_numeric($meta['size'])
                    && (int)$meta['size'] > self::MAX_BYTES) {
                    $this->overLimit = true;
                }
                return [null, null, null];
            }
            // A backend writer can change the bytes in place between chunks without moving
            // the size or the integer mtime. Nextcloud offers no backend snapshot, so the
            // stream is read a second time and must be byte-identical; otherwise the
            // observation fails closed and no digest is persisted or reported available.
            $again = $this->readAll($node);
            if ($again === null || !hash_equals($bytes, $again)) {
                return [null, null, null];
            }
            unset($again);
            // Version and hash must describe one observation: re-resolve the node
            // (not the cached snapshot) and reject the result if the identity moved.
            $fresh = $this->file($uid, $node->getId());
            // fopen() resolves the path, not the ID: if the file moved (and another file took
            // its path) while the bytes were read, the storage or internal path differs here
            // and the observation is rejected, so the hash always belongs to this file ID.
            if ($fresh === null || $this->cacheStale($fresh)
                || $fresh->getStorage()->getId() !== $node->getStorage()->getId()
                || $fresh->getInternalPath() !== $node->getInternalPath()
                || $this->versionOf($uid, $fresh, false) !== $this->baseVersion($versionId)) {
                return [null, null, null];
            }
            // The filecache can outlive a deleted backend object (and an empty stream never
            // touches the backend): confirm the object against the freshly resolved node, after
            // every other check has run. An empty file must still be size zero; a nonempty one
            // only needs to exist. No further full read happens here.
            if (!$this->finalObjectProbe($fresh, $bytes === '', $generation, $bytes)) {
                return [null, null, null];
            }
            // Bind the identity to the hashed bytes: even a backend overwrite that restores
            // the earlier mtime cannot keep an identity that names different content. The
            // optional revision suffix stays last (provenance only).
            $sha256 = EvidenceReference::hashBytes($bytes);
            // When the object store reports its own generation (size, ETag, version or
            // modification markers), a short digest of it joins the identity: the same bytes
            // restored as a later object generation, behind an unchanged filecache, then do
            // not revive an older reference. It is never substituted by cached mtime, ETag or
            // content hash, and an unchanged object keeps the same identity.
            $marker = '-h' . substr($sha256, 0, 16)
                . ($generation === null ? '' : '-g' . substr(hash('sha256', $generation), 0, 16));
            $versionId = preg_replace('/(-r\d+)?$/D', $marker . '$1', $versionId, 1) ?? $versionId;
            return [$versionId, $sha256, $withBytes ? $bytes : null];
        } catch (\Throwable) {
            return [null, null, null];
        }
    }

    /** Complete, bounded read of the node's stream; null on any failure or a partial read. */
    private function readAll(File $node): ?string {
        $handle = $node->fopen('r');
        if (!is_resource($handle)) {
            return null;
        }
        $bytes = '';
        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if ($chunk === false) {
                fclose($handle);
                return null;
            }
            if (strlen($bytes) + strlen($chunk) > self::MAX_BYTES) {
                // The live stream is larger than the limit (the cached size was smaller).
                $this->overLimit = true;
                fclose($handle);
                return null;
            }
            if ($chunk === '') {
                // No progress is only acceptable at EOF; a stalled stream fails closed
                // instead of spinning.
                if (!feof($handle)) {
                    fclose($handle);
                    return null;
                }
                break;
            }
            $bytes .= $chunk;
        }
        $ended = feof($handle);
        fclose($handle);
        // A stream failure can masquerade as EOF: never hash a partial read.
        return $ended && strlen($bytes) === (int)$node->getSize() ? $bytes : null;
    }

    /** True when the backend changed after the cache entry, or when that cannot be told. */
    private function cacheStale(File $node): bool {
        try {
            // Like Nextcloud's own watcher: compare the backend with the cache entry's
            // storage_mtime, not the logical mtime (a sync client may have set an older one).
            $storage = $node->getStorage();
            $entry = $storage->getCache()->get($node->getInternalPath());
            if ($entry === false || $entry === null) {
                return true;
            }
            // The probe and the version identity must describe one snapshot: an entry that
            // differs from the node's own id, mtime or etag means it changed in between.
            if ((int)($entry['fileid'] ?? 0) !== (int)$node->getId()
                || (int)($entry['mtime'] ?? -1) !== (int)$node->getMTime()
                || (string)($entry['etag'] ?? '') !== (string)$node->getEtag()) {
                return true;
            }
            $stored = (int)($entry['storage_mtime'] ?? $entry['mtime'] ?? $node->getMTime());
            if ($storage->hasUpdated($node->getInternalPath(), $stored)) {
                return true;
            }
            // Any difference is stale on a real backend, including a restore that set an
            // earlier mtime (hasUpdated() only reports a later one). Object-store primary
            // storage has no independent backend mtime: touch() only rewrites the cache
            // mtime, content writes go through the cache, so a client-set mtime is not a
            // content change and must not be compared.
            if ($storage->instanceOfStorage('OC\\Files\\ObjectStore\\ObjectStoreStorage')) {
                return false;
            }
            return (int)$storage->filemtime($node->getInternalPath()) !== $stored;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Immutable version identity: mtime and etag of the node, extended with the
     * newest stored revision of the native file version facility when the
     * optional Files Versions app is enabled. Any failure falls back to the
     * mtime/etag identity; the SHA-256 stays authoritative either way.
     */
    private function versionOf(string $uid, File $node, bool $withRevision = true): string {
        $id = 'v' . $node->getMTime() . '-' . substr(hash('sha256', (string)$node->getEtag()), 0, 16);
        if (!$withRevision) {
            return $id;
        }
        try {
            $manager = 'OCA\\Files_Versions\\Versions\\IVersionManager';
            $user = $this->users->get($uid);
            if ($user !== null && interface_exists($manager)) {
                // Files Versions registers its manager in its own app container, which this
                // app's container does not search; the server container resolves across apps.
                $versions = $this->container->has($manager)
                    ? $this->container->get($manager)
                    : \OCP\Server::get($manager);
                $latest = 0;
                foreach ($versions->getVersionsForFile($user, $node) as $version) {
                    // The legacy backend also lists the live file; its entry is identified by
                    // the backend's own revision identity (the live mtime), never by ordering
                    // timestamps, so a backdated live mtime cannot hide or replace a stored
                    // revision. The live entry must neither become nor mask the suffix.
                    $timestamp = (int)$version->getTimestamp();
                    if ($timestamp > 0 && (string)$version->getRevisionId() !== (string)$node->getMTime()) {
                        $latest = max($latest, $timestamp);
                    }
                }
                if ($latest > 0) {
                    $id .= '-r' . $latest;
                }
            }
        } catch (\Throwable) {
            // Versions app absent or unavailable: mtime/etag fallback.
        }
        return $id;
    }

    /** Identity without the optional provenance-only revision suffix. */
    private function baseVersion(string $versionId): string {
        return preg_replace('/-r\d+$/D', '', $versionId) ?? $versionId;
    }

    /** @return array<string,mixed>|null */
    private function find(int $spaceId, string $evidenceId): ?array {
        if (preg_match(self::TOKEN, $evidenceId) !== 1) {
            return null;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_evidence')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('evidence_id', $q->createNamedParameter($evidenceId)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed> */
    private function require(int $spaceId, string $evidenceId): array {
        return $this->find($spaceId, $evidenceId) ?? throw new DomainException('evidence_not_found');
    }

    /** @param array<string,mixed> $row */
    private function reference(array $row, bool $comparable = false): EvidenceReference {
        $version = (string)$row['version_id'];
        if ($comparable) {
            $version = preg_replace('/-r\d+$/D', '', $version) ?? $version;
        }
        return new EvidenceReference((int)$row['space_id'], (string)$row['evidence_id'],
            (string)$row['subject_type'], (string)$row['subject_id'], (int)$row['file_id'],
            $version, (string)$row['sha256'], (string)$row['kind'],
            $row['derivative_id'] === null ? null : (string)$row['derivative_id']);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function view(array $row, string $status): array {
        return [
            'contractVersion' => EvidenceReference::CONTRACT_VERSION,
            'spaceId' => (int)$row['space_id'],
            'evidenceId' => (string)$row['evidence_id'],
            'subjectType' => (string)$row['subject_type'],
            'subjectId' => (string)$row['subject_id'],
            'fileId' => (int)$row['file_id'],
            'versionId' => (string)$row['version_id'],
            'sha256' => (string)$row['sha256'],
            'kind' => (string)$row['kind'],
            'derivativeId' => $row['derivative_id'] === null ? null : (string)$row['derivative_id'],
            'state' => (string)$row['state'],
            'status' => $status,
            'createdBy' => (string)$row['created_by'],
            'createdAt' => (int)$row['created_at'],
        ];
    }

    /**
     * Minimal view: no file ID, version, hash, subject or creator.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function redacted(array $row, string $status): array {
        return [
            'contractVersion' => EvidenceReference::CONTRACT_VERSION,
            'spaceId' => (int)$row['space_id'],
            'evidenceId' => (string)$row['evidence_id'],
            'state' => (string)$row['state'],
            'status' => $status,
        ];
    }

    /** @param array<string,mixed> $row Bounded audit: identifiers only, never content. */
    private function audit(int $spaceId, array $row, string $action): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId,
            'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => 'evidence', 'entity_id' => (int)$row['id'], 'occurred_at' => time()]);
    }
}
