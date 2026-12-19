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

    /** Set by link() after commit when this call inserted a row (false for a reused duplicate). */
    private bool $linkInserted = false;

    /** Links committed by this instance; never reset, so a caller compares it before and after its own call. */
    private int $linkCommits = 0;

    /** The technical identity while downloadForPortal() reads through it; null otherwise. */
    private ?string $portalReader = null;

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
        string $kind = EvidenceReference::ORIGINAL, ?string $derivativeId = null,
        ?string $expectedRevision = null, ?string $approvedWorkspace = null,
        ?string $sourceOrigin = null): array {
        $authorize = fn(): string => $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        return $this->linkAs($spaceId, $fileId, $subjectType, $subjectId, $kind, $derivativeId, $expectedRevision,
            $approvedWorkspace, $sourceOrigin, $this->access->uid(), $authorize);
    }

    /**
     * Link a file a portal account just sent for a document of its granted contact. The file is read through the
     * technical identity that wrote it (the portal account has no access to the folder); $authorize re-checks
     * the portal grant wherever a member link re-checks the workspace role. Only PortalService calls this.
     *
     * Both hooks run inside the link's own write transaction (which reads no file content): $begin as its first
     * statement (PortalService takes its document lock there), $record right before the commit with the new
     * evidence ID (PortalService writes the review row there). Whatever they throw rolls the link back.
     *
     * @internal
     * @param callable():void $authorize
     * @param callable():void $begin
     * @param callable(string):void $record
     * @return array<string,mixed>
     */
    public function linkForPortal(int $spaceId, int $fileId, string $subjectType, string $subjectId,
        string $readerUid, callable $authorize, callable $begin, callable $record): array {
        $previous = $this->portalReader;
        $this->portalReader = $readerUid;
        try {
            return $this->linkAs($spaceId, $fileId, $subjectType, $subjectId, EvidenceReference::ORIGINAL, null, null,
                null, null, $readerUid, static function () use ($authorize): string {
                    $authorize();
                    return 'portal';
                }, $begin, $record);
        } finally {
            $this->portalReader = $previous;
        }
    }

    /**
     * @param callable():string $authorize Re-checks the caller's right to link; returns the role it holds.
     * @param ?callable():void $begin Runs as the first statement of the write transaction (portal links only).
     * @param ?callable(string):void $record Runs with the new evidence ID right before the commit (portal links only).
     * @return array<string,mixed>
     */
    private function linkAs(int $spaceId, int $fileId, string $subjectType, string $subjectId, string $kind,
        ?string $derivativeId, ?string $expectedRevision, ?string $approvedWorkspace, ?string $sourceOrigin,
        string $uid, callable $authorize, ?callable $begin = null, ?callable $record = null): array {
        if (($begin !== null || $record !== null) && ($expectedRevision !== null || $derivativeId !== null)) {
            // The hooks are for plain originals; a bulk confirmation keeps its own first-statement lock.
            throw new DomainException('invalid_evidence_reference');
        }
        $authorize();
        // The source origin is an internal argument (never an HTTP item field) and only applies
        // to a confirmed original; it is bound or checked under the workspace lock below.
        if ($sourceOrigin !== null
            && (preg_match('/^o[0-9a-f]{64}$/D', $sourceOrigin) !== 1
                || $kind !== EvidenceReference::ORIGINAL || $derivativeId !== null || $expectedRevision === null)) {
            throw new DomainException('invalid_evidence_reference');
        }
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
        // A confirmed bulk item persists exactly the version and hash the operator approved:
        // the observation that is about to be written must equal the expected revision, or
        // the item is refused before any row exists.
        if ($expectedRevision !== null
            && !$this->revisionMatches($versionId, $sha256, $expectedRevision)) {
            throw new DomainException('evidence_stale_revision');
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
            $originalPre = $originalNow === null ? null : $this->file($uid, (int)$originalNow['file_id']);
            if ($originalNow === null || !$this->liveReadable($originalPre)) {
                throw new DomainException('evidence_not_found');
            }
            // Enumerating share maintenance ran just now, outside the row lock; inside the lock
            // only the side-effect-free mount check is used, and only a grant that was not
            // already restricted at this point can be refused by it.
            $originalGrant = $this->downloadGrant($originalPre);
            if ($originalGrant === null) {
                throw new DomainException('evidence_not_found');
            }
        }
        // Native access to the linked file itself is resolved again after the storage work, for
        // originals as well as derivatives, so a share lost meanwhile writes nothing.
        $nodePre = $this->file($uid, $fileId);
        if ($nodePre === null) {
            throw new DomainException('file_not_found');
        }
        $nodeGrant = $this->downloadGrant($nodePre);
        if ($nodeGrant === null) {
            throw new DomainException('file_not_found');
        }
        // The workspace grant is re-checked after the storage work and before anything commits.
        $authorize();
        // Row and audit record commit together: a failed audit leaves no active
        // reference whose ID the caller never learned, so a retry cannot duplicate it.
        $this->db->beginTransaction();
        try {
            if ($begin !== null) {
                $begin();
            }
            $duplicate = null;
            if ($derivativeId === null && $expectedRevision !== null) {
                // A confirmed bulk original is idempotent: the workspace row lock (same-value
                // update, no schema change) serializes overlapping confirmations. It is the FIRST
                // statement of the transaction, so no earlier read can fix an older REPEATABLE READ
                // snapshot; the reads after it (grant, active-original lookup) see rows committed
                // by a confirmation that was waited for.
                $wl = $this->db->getQueryBuilder();
                $wl->update('lf_spaces')->set('id', 'id')
                    ->where($wl->expr()->eq('id', $wl->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
                $wl->executeStatement();
            }
            // The grant must hold when the reference (original or derivative) becomes durable.
            $authorize();
            if ($derivativeId === null && $expectedRevision !== null) {
                // The lock may have been waited for: re-check the grant before anything is written,
                // and the role the batch was approved under (a changed role refuses this item).
                $roleLocked = $authorize();
                if ($approvedWorkspace !== null
                    && !hash_equals($this->workspaceRevision($spaceId, $roleLocked), $approvedWorkspace)) {
                    throw new DomainException('evidence_stale_workspace');
                }
                $duplicate = $this->activeOriginal($spaceId, $subjectType, $subjectId, $fileId,
                    $versionId . ':' . $sha256);
                if ($sourceOrigin !== null) {
                    // Atomic origin check under the workspace lock: the origin may be held only by
                    // the exact active pair requested; anything else is refused before a write.
                    $holder = $this->originHolder($spaceId, $sourceOrigin);
                    if ($holder !== null) {
                        if ($duplicate === null || (string)$holder['evidence_id'] !== (string)$duplicate['evidence_id']) {
                            throw new DomainException('evidence_origin_conflict');
                        }
                    } elseif ($duplicate !== null && ($duplicate['source_origin'] ?? null) !== null) {
                        // The pair is already bound to a different origin: never reassigned.
                        throw new DomainException('evidence_origin_conflict');
                    }
                }
            }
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
                // The lock may have been waited for: re-check the grant before anything is written.
                $authorize();
                // Native access to the original is re-checked under the lock with the cheap
                // metadata-only lookup (no stream read while the row lock is held).
                $parentRow = $this->find($spaceId, $derivativeId);
                // The stream read happened before the transaction (see above); under the lock
                // only the metadata lookup confirms the actor still resolves the node.
                // No share provider is enumerated while the row lock is held (share maintenance
                // could delete shares and dispatch events there, delaying a concurrent revoke).
                $parentLocked = $parentRow === null ? null
                    : $this->file($uid, (int)$parentRow['file_id'], false);
                if ($parentLocked === null
                    || !$this->grantHolds($parentLocked, $originalGrant)) {
                    throw new DomainException('evidence_not_found');
                }
                $current = $this->find($spaceId, $derivativeId);
                if ($current === null || $current['state'] !== 'active'
                    || $current['kind'] !== EvidenceReference::ORIGINAL) {
                    throw new DomainException('evidence_not_found');
                }
            }
            // Native access to the linked file itself (original or derivative) is re-resolved with
            // the metadata-only lookup right before the write, so a share lost during a lock wait or
            // since the pre-transaction check writes nothing. Loss after the commit is redacted below.
            $nodeLocked = $this->file($uid, $fileId, false);
            if ($nodeLocked === null
                || !$this->grantHolds($nodeLocked, $nodeGrant)) {
                throw new DomainException('file_not_found');
            }
            // A confirmed bulk item persists exactly the approved version: the metadata identity is
            // read again under the workspace lock (no content read here), so a file replaced
            // while the lock was awaited is refused and nothing is written.
            if ($expectedRevision !== null
                && !hash_equals(
                    // The observation adds a content/generation tag and an optional revision
                    // suffix to the metadata identity; only the metadata identity is compared here.
                    preg_replace('/-h[0-9a-f]{16}(-g[0-9a-f]{16})?$/D', '', $this->baseVersion($versionId)) ?? '',
                    $this->versionOf($uid, $nodeLocked, false))) {
                throw new DomainException('evidence_stale_revision');
            }
            $adopted = false;
            if ($duplicate !== null) {
                // The same pair was committed meanwhile: return it. An ordinary reference without
                // origin is adopted by a conditional update under the lock (a real write, counted
                // only when exactly one row changed); an equal origin writes nothing.
                $row = $duplicate;
                if ($sourceOrigin !== null && ($duplicate['source_origin'] ?? null) === null) {
                    $adopt = $this->db->getQueryBuilder();
                    $adopt->update('lf_evidence')
                        ->set('source_origin', $adopt->createNamedParameter($sourceOrigin))
                        ->where($adopt->expr()->eq('space_id', $adopt->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                        ->andWhere($adopt->expr()->eq('evidence_id', $adopt->createNamedParameter((string)$duplicate['evidence_id'])))
                        ->andWhere($adopt->expr()->eq('state', $adopt->createNamedParameter('active')))
                        ->andWhere($adopt->expr()->isNull('source_origin'));
                    try {
                        $changed = $adopt->executeStatement();
                    } catch (\OCP\DB\Exception $e) {
                        if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                            throw new DomainException('evidence_origin_conflict');
                        }
                        throw $e;
                    }
                    if ($changed !== 1) {
                        throw new DomainException('evidence_origin_conflict');
                    }
                    $row = $this->require($spaceId, (string)$duplicate['evidence_id']);
                    $adopted = true;
                }
            } else {
                $values = [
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
                    'created_by' => $this->access->uid(),
                    'created_at' => $now,
                ];
                if ($sourceOrigin !== null) {
                    $values['source_origin'] = $sourceOrigin;
                }
                try {
                    $this->writer->insert('lf_evidence', $values);
                } catch (\OCP\DB\Exception $e) {
                    if ($sourceOrigin !== null
                        && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                        throw new DomainException('evidence_origin_conflict');
                    }
                    throw $e;
                }
                $row = $this->require($spaceId, $evidenceId);
                $this->audit($spaceId, $row, 'evidence.linked');
            }
            if ($record !== null) {
                $record((string)$row['evidence_id']);
            }
            $this->db->commit();
            // A real insert or origin adoption counts as a write of this call; a reused duplicate does not.
            $this->linkInserted = $duplicate === null || $adopted;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->linkCommits++;
        // The reference keeps the observed historical version; its status is whatever a
        // fresh observation says now (the file may have changed while a derivative link
        // waited for its parent's lock). A completed link is never turned into an error:
        // nothing after the commit may throw, whatever storage or the grant checks do.
        try {
            return $this->committedView($row, $uid, $authorize);
        } catch (\Throwable) {
            return ['contractVersion' => EvidenceReference::CONTRACT_VERSION, 'spaceId' => $spaceId,
                'evidenceId' => (string)$row['evidence_id'], 'state' => (string)$row['state'],
                'status' => EvidenceReference::UNAVAILABLE];
        }
    }

    /**
     * How many links this instance has committed. A caller that must undo its own side effects when a link
     * fails reads it before and after the link: a change means the link is done, whatever was thrown later.
     *
     * @internal
     */
    public function linkCommits(): int {
        return $this->linkCommits;
    }

    /**
     * The answer for a link that already committed; it may throw only from the storage or grant reads.
     *
     * @param array<string,mixed> $row
     * @param callable():string $authorize
     * @return array<string,mixed>
     */
    private function committedView(array $row, string $uid, callable $authorize): array {
        try {
            [$status, , $accessible, $state] = $this->resolve($row, $uid, null, null, false);
        } catch (\Throwable) {
            $status = EvidenceReference::UNAVAILABLE;
            $accessible = false;
            $state = (string)$row['state'];
        }
        $row['state'] = $state;
        // The live download grant (as in existingView()/listForSubject()) is evaluated first,
        // because it may block on storage; the workspace capability is checked last so a grant
        // removed during that read still discloses nothing.
        try {
            $disclosable = $accessible && $state === 'active' && $this->disclosable($uid, (int)$row['file_id']);
        } catch (\Throwable) {
            $disclosable = false;
        }
        try {
            $authorize();
        } catch (\Throwable) {
            $disclosable = false;
        }
        // The committed link and its ID are always returned (no retry of a done write), but
        // file ID, version and hash only while the final check still confirms native access.
        return $disclosable
            ? $this->view($row, $status)
            : $this->redacted($row, EvidenceReference::UNAVAILABLE);
    }

    /**
     * Stateless, read-only bulk preview of explicit (file ID, subject) pairs. It requires
     * evidence.link on the current workspace and native read access per file; nothing is
     * written and no name, path or byte is ever returned. Each entry is classified ok, missing
     * (the actor cannot resolve the ID, whatever the reason), ambiguous (the same file ID is
     * listed more than once, so no pairing is chosen) or unavailable (resolved but not
     * observable as one exact version). Matching is by explicit ID only, never by name.
     *
     * @param mixed $items list of {fileId, subjectType, subjectId}
     * @return array<string,mixed>
     */
    public function preview(int $spaceId, mixed $items): array {
        $role = $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        $uid = $this->access->uid();
        $list = $this->bulkItems($items, false);
        $counts = [];
        foreach ($list as $item) {
            $counts[$item['fileId']] = ($counts[$item['fileId']] ?? 0) + 1;
        }
        $entries = [];
        $summary = ['ok' => 0, 'missing' => 0, 'ambiguous' => 0, 'unavailable' => 0];
        foreach ($list as $index => $item) {
            $entry = ['index' => $index, 'fileId' => $item['fileId'],
                'subjectType' => $item['subjectType'], 'subjectId' => $item['subjectId'],
                'status' => 'ok', 'versionId' => null, 'sha256' => null, 'expectedRevision' => null];
            if ($counts[$item['fileId']] > 1) {
                $entry['status'] = 'ambiguous';
            } else {
                $node = $this->file($uid, $item['fileId']);
                if ($node === null) {
                    $entry['status'] = 'missing';
                } else {
                    // Read-only: no native version listing (it can write metadata); the
                    // provenance suffix is irrelevant to revisionMatches().
                    [$versionId, $sha256] = $this->observe($uid, $node, false, false);
                    $grant = $versionId === null ? null : $this->downloadGrant($node);
                    if ($versionId === null || $sha256 === null || $grant === null) {
                        $entry['status'] = 'unavailable';
                    } else {
                        $entry['versionId'] = $versionId;
                        $entry['sha256'] = $sha256;
                        $entry['expectedRevision'] = $versionId . ':' . $sha256;
                    }
                }
            }
            $summary[$entry['status']]++;
            $entries[] = $entry;
        }
        // The workspace grant is checked again after the storage work, and the file-level
        // download grant of every ok entry once more at the end; confirm() revalidates everything.
        $role = $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        foreach ($entries as $k => $entry) {
            if ($entry['status'] !== 'ok') {
                continue;
            }
            $node = $this->file($uid, $entry['fileId']);
            $status = $node === null ? 'missing' : ($this->downloadGrant($node) === null ? 'unavailable' : null);
            if ($status !== null) {
                $entries[$k]['status'] = $status;
                $entries[$k]['versionId'] = null;
                $entries[$k]['sha256'] = null;
                $entries[$k]['expectedRevision'] = null;
                $summary['ok']--;
                $summary[$status]++;
            }
        }
        return ['contractVersion' => EvidenceReference::CONTRACT_VERSION, 'spaceId' => $spaceId,
            'workspaceRevision' => $this->workspaceRevision($spaceId, $role),
            'summary' => $summary, 'entries' => $entries];
    }

    /**
     * Confirm exact accepted links of a previewed batch. Everything is revalidated before the
     * first write: the workspace revision (scope and role), native access to each file and the
     * expected version and hash; any stale or missing item refuses the whole batch with a typed
     * error and writes nothing. Each accepted pair then goes through link() itself.
     *
     * @param mixed $items list of {fileId, subjectType, subjectId, expectedRevision}
     * @return array<string,mixed>
     */
    public function confirm(int $spaceId, string $workspaceRevision, mixed $items, array $sourceOrigins = []): array {
        $role = $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        $uid = $this->access->uid();
        if (!hash_equals($this->workspaceRevision($spaceId, $role), $workspaceRevision)) {
            throw new DomainException('evidence_stale_workspace');
        }
        $list = $this->bulkItems($items, true);
        $seen = [];
        foreach ($list as $item) {
            if (isset($seen[$item['fileId']])) {
                throw new DomainException('evidence_ambiguous_selection');
            }
            $seen[$item['fileId']] = true;
        }
        foreach ($list as $item) {
            $node = $this->file($uid, $item['fileId']);
            if ($node === null) {
                throw new DomainException('file_not_found');
            }
            // Read-only observation (no native version listing, which can write metadata).
            [$versionId, $sha256] = $this->observe($uid, $node, false, false);
            // The live download grant is part of the all-or-nothing stage, as in preview():
            // a file whose grant was lost since the preview refuses the whole batch.
            if ($versionId !== null && $this->downloadGrant($node) === null) {
                throw new DomainException('file_not_found');
            }
            if ($versionId === null || $sha256 === null) {
                // Same mapping as link(): an unreadable object is a missing file, an
                // oversized one is reported as such; neither is a stale revision.
                throw new DomainException($this->overLimit ? 'evidence_too_large' : 'file_not_found');
            }
            if (!$this->revisionMatches($versionId, $sha256, (string)$item['expectedRevision'])) {
                throw new DomainException('evidence_stale_revision');
            }
        }
        // Scope is revalidated after the storage work: the role (and so the revision the caller
        // approved) must be unchanged before anything is written.
        $roleNow = $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        if (!hash_equals($this->workspaceRevision($spaceId, $roleNow), $workspaceRevision)) {
            throw new DomainException('evidence_stale_workspace');
        }
        // Two stages: everything above refuses the whole batch with nothing written. From here
        // each item commits on its own, so a failure after the first write is reported per item
        // ('refused') and earlier links remain; no compensation is attempted. A retry is
        // idempotent: an item already linked at the same subject, file, version and hash is
        // returned as linked without writing a second active reference.
        $results = [];
        $wrote = false;
        foreach ($list as $item) {
            $head = ['fileId' => $item['fileId'], 'subjectType' => $item['subjectType'],
                'subjectId' => $item['subjectId']];
            try {
                $origin = $sourceOrigins[$item['fileId']] ?? null;
                // An item with a source origin always goes through link(): the origin is bound or
                // checked atomically under the workspace lock, never by this unlocked shortcut.
                $existing = $origin !== null ? null : $this->activeOriginal($spaceId, $item['subjectType'],
                    $item['subjectId'], $item['fileId'], (string)$item['expectedRevision']);
                if ($existing !== null && $this->liveBaseChanged($uid, $item['fileId'], (string)$item['expectedRevision'])) {
                    // The file moved since approval: never report an old row as linked; link()
                    // observes the live file and refuses with evidence_stale_revision.
                    $existing = null;
                }
                if ($existing !== null) {
                    $evidence = $this->existingView($existing, $uid);
                    try {
                        // The workspace grant is re-checked after the storage work, as in link().
                        $this->access->requireFinancialCapability($spaceId, 'evidence.link');
                    } catch (\Throwable) {
                        $evidence = $this->redacted($existing, EvidenceReference::UNAVAILABLE);
                    }
                } else {
                    $this->linkInserted = false;
                    $evidence = $this->link($spaceId, $item['fileId'], $item['subjectType'],
                        $item['subjectId'], EvidenceReference::ORIGINAL, null, $item['expectedRevision'], $workspaceRevision,
                        $origin);
                    // The write signal comes from link(): a duplicate reused under the lock wrote nothing.
                    $wrote = $wrote || $this->linkInserted;
                }
                // Linked items carry only the reference; refused items carry only the error code,
                // so the published schema needs no null-only field.
                $results[] = $head + ['result' => 'linked', 'evidence' => $evidence];
            } catch (\Throwable $e) {
                // An overlapping confirmation may have committed this exact pair meanwhile: a fresh
                // committed read (outside any transaction) reports it as linked, never as refused.
                // A stale refusal is never recovered: the file or approved workspace changed.
                $stale = $e instanceof DomainException && in_array($e->getMessage(),
                    ['evidence_stale_revision', 'evidence_stale_workspace'], true);
                $conflict = $e instanceof DomainException && $e->getMessage() === 'evidence_origin_conflict';
                $committed = ($stale || $conflict) ? null
                    : $this->committedOriginal($spaceId, $item, $uid, $sourceOrigins[$item['fileId']] ?? null);
                if ($committed !== null) {
                    $results[] = $head + ['result' => 'linked', 'evidence' => $committed];
                } elseif (!$wrote) {
                    // A failure (typed or infrastructure) before the first insert keeps the batch
                    // all-or-nothing: nothing was written, so the whole batch fails.
                    throw $e;
                } elseif ($e instanceof DomainException) {
                    $results[] = $head + ['result' => 'refused', 'error' => $e->getMessage()];
                } else {
                    // An unexpected failure of one item must not hide the items already committed.
                    $results[] = $head + ['result' => 'refused', 'error' => 'evidence_link_failed'];
                }
            }
        }
        return ['contractVersion' => EvidenceReference::CONTRACT_VERSION, 'spaceId' => $spaceId,
            'results' => $results];
    }

    /**
     * Read-only live observation of explicit file IDs for the neutral attachment preview. It
     * requires evidence.link on the workspace and native read access per file, never lists
     * native versions (no metadata write) and returns no name, path or byte. A file the actor
     * cannot resolve, read or download is `missing`; an object beyond MAX_BYTES is `too_large`.
     *
     * @param list<int> $fileIds
     * @return array{workspaceRevision:string,files:array<int,array{status:string,size:?int,sha256:?string,expectedRevision:?string}>}
     */
    public function observeFiles(int $spaceId, array $fileIds): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        $uid = $this->access->uid();
        $files = [];
        foreach (array_values(array_unique($fileIds)) as $fileId) {
            $out = ['status' => 'missing', 'size' => null, 'sha256' => null, 'expectedRevision' => null];
            $node = $fileId < 1 ? null : $this->file($uid, $fileId);
            if ($node !== null) {
                [$versionId, $sha256] = $this->observe($uid, $node, false, false);
                if ($versionId === null || $sha256 === null) {
                    $out['status'] = $this->overLimit ? 'too_large' : 'missing';
                } elseif ($this->downloadGrant($node) !== null) {
                    $out = ['status' => 'ok', 'size' => (int)$node->getSize(), 'sha256' => $sha256,
                        'expectedRevision' => $versionId . ':' . $sha256];
                }
            }
            $files[$fileId] = $out;
        }
        // Earlier observations may have lost their native grant while later files were read.
        // Re-resolve only the explicitly requested non-missing files; never return their old
        // metadata if native access has gone away. No additional content reads are needed.
        foreach ($files as $fileId => $out) {
            if ($out['status'] !== 'missing' && !$this->disclosable($uid, (int)$fileId)) {
                $files[$fileId] = ['status' => 'missing', 'size' => null, 'sha256' => null,
                    'expectedRevision' => null];
            }
        }
        // The workspace grant is checked again after the storage work; the revision binds the role.
        $role = $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        return ['workspaceRevision' => $this->workspaceRevision($spaceId, $role), 'files' => $files];
    }

    /**
     * Reference of this workspace holding the source origin in any state (the unique key spans
     * revoked rows too), or null. Read under the workspace lock by link().
     *
     * @return array<string,mixed>|null
     */
    private function originHolder(int $spaceId, string $sourceOrigin): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_evidence')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_origin', $q->createNamedParameter($sourceOrigin)))
            ->setMaxResults(1);
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** True when the live file resolves and its base identity differs from the approved one. */
    private function liveBaseChanged(string $uid, int $fileId, string $expectedRevision): bool {
        $pos = strpos($expectedRevision, ':');
        if ($pos === false) {
            return true;
        }
        try {
            $node = $this->file($uid, $fileId, false);
            if ($node === null) {
                return false; // unresolvable: the existing view is redacted as unavailable
            }
            // The approved token carries the observation's content/generation tag; compare only
            // the metadata identity, as link() does under the lock.
            return !hash_equals(
                preg_replace('/-h[0-9a-f]{16}(-g[0-9a-f]{16})?$/D', '', $this->baseVersion(substr($expectedRevision, 0, $pos))) ?? '',
                $this->baseVersion($this->versionOf($uid, $node, false)));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Fresh committed lookup of the exact approved pair after a failed link(); null when absent
     * or when anything fails, so the original error is then reported unchanged.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>|null
     */
    private function committedOriginal(int $spaceId, array $item, string $uid, ?string $sourceOrigin = null): ?array {
        try {
            $existing = $this->activeOriginal($spaceId, $item['subjectType'], $item['subjectId'],
                $item['fileId'], (string)$item['expectedRevision']);
            if ($existing === null) {
                return null;
            }
            // With a requested source origin, only a reference bound to exactly that origin is linked.
            if ($sourceOrigin !== null && ($existing['source_origin'] ?? null) !== $sourceOrigin) {
                return null;
            }
            $evidence = $this->existingView($existing, $uid);
            try {
                $this->access->requireFinancialCapability($spaceId, 'evidence.link');
            } catch (\Throwable) {
                $evidence = $this->redacted($existing, EvidenceReference::UNAVAILABLE);
            }
            return $evidence;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The approved revision is the version identity without the provenance-only "-rN" suffix
     * plus the exact SHA-256; a changed content hash or base identity never matches.
     */
    private function revisionMatches(string $versionId, string $sha256, string $expected): bool {
        $pos = strpos($expected, ':');
        if ($pos === false) {
            return false;
        }
        return hash_equals($this->baseVersion(substr($expected, 0, $pos)), $this->baseVersion($versionId))
            && hash_equals(substr($expected, $pos + 1), $sha256);
    }

    /**
     * Active original already linked at exactly this subject, file, base version and hash.
     *
     * @return array<string,mixed>|null
     */
    private function activeOriginal(int $spaceId, string $subjectType, string $subjectId,
        int $fileId, string $expectedRevision): ?array {
        $pos = strpos($expectedRevision, ':');
        if ($pos === false) {
            return null;
        }
        $base = $this->baseVersion(substr($expectedRevision, 0, $pos));
        $sha = substr($expectedRevision, $pos + 1);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_evidence')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('subject_type', $q->createNamedParameter($subjectType)))
            ->andWhere($q->expr()->eq('subject_id', $q->createNamedParameter($subjectId)))
            ->andWhere($q->expr()->eq('file_id', $q->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('sha256', $q->createNamedParameter($sha)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter(EvidenceReference::ORIGINAL)))
            ->andWhere($q->expr()->eq('state', $q->createNamedParameter('active')))
            // The base-version filter is applied before the limit; the exact match is confirmed in PHP.
            ->andWhere($q->expr()->orX(
                $q->expr()->eq('version_id', $q->createNamedParameter($base)),
                $q->expr()->like('version_id', $q->createNamedParameter(
                    $this->db->escapeLikeParameter($base) . '-r%'))))
            ->orderBy('id', 'ASC')->setMaxResults(50);
        // Keyset windows are scanned until an exact match is found or the query is exhausted, so
        // case-variant rows can never hide the existing exact original (no duplicate on replay).
        while (true) {
            $window = $q->executeQuery()->fetchAllAssociative();
            foreach ($window as $row) {
                // Subject tokens are case-sensitive; a case-insensitive collation must not match a variant.
                if ((string)$row['subject_type'] !== $subjectType || (string)$row['subject_id'] !== $subjectId
                    || (string)$row['sha256'] !== $sha) {
                    continue;
                }
                if (hash_equals($base, $this->baseVersion((string)$row['version_id']))) {
                    return $row;
                }
            }
            if (count($window) < 50) {
                return null;
            }
            $q->andWhere($q->expr()->gt('id', $q->createNamedParameter((int)end($window)['id'], IQueryBuilder::PARAM_INT)));
        }
    }

    /**
     * View of an already committed reference, with the same disclosure rule as read().
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function existingView(array $row, string $uid): array {
        try {
            [$status, , $accessible, $state] = $this->resolve($row, $uid, null, null, false);
        } catch (\Throwable) {
            return $this->redacted($row, EvidenceReference::UNAVAILABLE);
        }
        $row['state'] = $state;
        // Same rule as listForSubject(): a live read and download grant is also required, since a
        // cached mount object can outlive a deleted share within one request.
        return $accessible && $state === 'active' && $this->disclosable($uid, (int)$row['file_id'])
            ? $this->view($row, $status)
            : $this->redacted($row, EvidenceReference::UNAVAILABLE);
    }

    /**
     * Read the active and revoked references of one subject (evidence.read). Each entry has the
     * same disclosure rule as read(): without native access to the file only the redacted core
     * is returned. Bounded to 50 references; never content.
     *
     * @return array<string,mixed>
     */
    public function listForSubject(int $spaceId, ?string $subjectType, ?string $subjectId,
        ?int $limit = null, ?int $beforeId = null): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.read');
        $uid = $this->access->uid();
        $this->assertSubjectPair($subjectType, $subjectId);
        if ($subjectType === null || $subjectId === null) {
            throw new DomainException('invalid_evidence_reference');
        }
        $limit ??= 50;
        if ($limit < 1 || $limit > 50 || ($beforeId !== null && $beforeId < 1)) {
            throw new DomainException('invalid_evidence_reference');
        }
        // A journal also lists the references made while it was a pending bank statement.
        $subjectIds = [$subjectId, ...$this->matchedStatementSubjects($spaceId, $subjectType, $subjectId)];
        // Newest first, keyset-paged: a later page never overlaps and a new reference is on page one.
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_evidence')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('subject_type', $q->createNamedParameter($subjectType)))
            ->andWhere($q->expr()->in('subject_id',
                $q->createNamedParameter($subjectIds, IQueryBuilder::PARAM_STR_ARRAY)));
        if ($beforeId !== null) {
            $q->andWhere($q->expr()->lt('id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
        }
        // Case-variant subjects (case-insensitive collations) are skipped strictly in PHP, so the
        // keyset windows are scanned until limit + 1 exact matches exist or the query is exhausted.
        $q->orderBy('id', 'DESC')->setMaxResults($limit + 1 + 50);
        $out = [];
        $first = null;
        $lastId = null;
        $hasMore = false;
        $exact = [];
        while (true) {
            $window = $q->executeQuery()->fetchAllAssociative();
            foreach ($window as $row) {
                if ((string)$row['subject_type'] === $subjectType
                    && in_array((string)$row['subject_id'], $subjectIds, true)) {
                    $exact[] = $row;
                    if (count($exact) > $limit) {
                        break 2;
                    }
                }
            }
            if (count($window) < $limit + 1 + 50) {
                break;
            }
            $q->andWhere($q->expr()->lt('id', $q->createNamedParameter((int)end($window)['id'], IQueryBuilder::PARAM_INT)));
        }
        $page = array_slice($exact, 0, $limit);
        // Current state of the page's references, read once just before disclosure: a reference
        // revoked after the page query is redacted.
        $current = [];
        if ($page !== []) {
            $s = $this->db->getQueryBuilder();
            $s->select('id', 'state')->from('lf_evidence')
                ->where($s->expr()->eq('space_id', $s->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($s->expr()->in('id', $s->createNamedParameter(
                    array_map(static fn(array $r): int => (int)$r['id'], $page), IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($s->executeQuery()->fetchAllAssociative() as $r) {
                $current[(int)$r['id']] = (string)$r['state'];
            }
        }
        foreach ($exact as $row) {
            if (count($out) >= $limit) {
                $hasMore = true;
                break;
            }
            $first ??= $row;
            $lastId = (int)$row['id'];
            $row['state'] = $current[(int)$row['id']] ?? 'revoked';
            // Same disclosure predicate as read(): the node resolves with the download rule and
            // a live effective download grant must exist (enumeration is safe, no row lock here).
            $out[] = $row['state'] === 'active' && $this->disclosable($uid, (int)$row['file_id'])
                ? $this->view($row, 'unverified')
                : $this->redacted($row, EvidenceReference::UNAVAILABLE);
        }
        // The grant is checked again after the storage work, as in read().
        $this->access->requireFinancialCapability($spaceId, 'evidence.read');
        if ($first !== null) {
            // One audit record per listing, not per row.
            $this->audit($spaceId, $first, 'evidence.read');
        }
        return ['contractVersion' => EvidenceReference::CONTRACT_VERSION, 'spaceId' => $spaceId,
            'evidence' => $out, 'hasMore' => $hasMore, 'nextCursor' => $hasMore ? $lastId : null];
    }

    /**
     * Statement subjects ("statement:<id>") of bank transactions matched to the journal subject
     * "journal:<id>" of this workspace; read-only, empty for any other subject.
     *
     * @return list<string>
     */
    private function matchedStatementSubjects(int $spaceId, string $subjectType, string $subjectId): array {
        if ($subjectType !== 'movement' || preg_match('/^journal:([1-9][0-9]{0,17})$/D', $subjectId, $m) !== 1) {
            return [];
        }
        $s = $this->db->getQueryBuilder();
        $s->select('id')->from('lfb_transactions')
            ->where($s->expr()->eq('space_id', $s->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($s->expr()->eq('matched_journal_id', $s->createNamedParameter((int)$m[1], IQueryBuilder::PARAM_INT)))
            ->setMaxResults(20);
        return array_map(static fn(array $r): string => 'statement:' . (int)$r['id'],
            $s->executeQuery()->fetchAllAssociative());
    }

    /**
     * Workspace scope token: it changes when the workspace or the actor's role in it changes,
     * so a confirmation prepared under another scope is refused. No persistence is involved.
     */
    /**
     * Metadata-only existence check used by read-only reports: which of the given
     * evidence IDs are ACTIVE references of this workspace. No file, path, hash or
     * version is read or returned; the caller authorizes its own capability first.
     * An unknown, revoked or foreign-workspace ID is simply absent (unavailable).
     *
     * @param list<string> $evidenceIds
     * @return array<string,true> active evidence ID => true
     */
    public function activeEvidenceIds(int $spaceId, array $evidenceIds): array {
        $active = [];
        foreach (array_chunk(array_values(array_unique($evidenceIds)), 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('evidence_id')->from('lf_evidence')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('state', $q->createNamedParameter('active')))
                ->andWhere($q->expr()->in('evidence_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchFirstColumn() as $id) {
                $active[(string)$id] = true;
            }
        }
        return $active;
    }

    private function workspaceRevision(int $spaceId, string $role): string {
        return 'w' . substr(hash('sha256', $spaceId . '|' . $role), 0, 24);
    }

    /**
     * @return list<array{fileId:int,subjectType:string,subjectId:string,expectedRevision:?string}>
     */
    private function bulkItems(mixed $items, bool $withRevision): array {
        if (!is_array($items) || $items === [] || count($items) > 50 || !array_is_list($items)) {
            throw new DomainException('invalid_evidence_reference');
        }
        $keys = ['fileId', 'subjectType', 'subjectId'];
        if ($withRevision) {
            $keys[] = 'expectedRevision';
        }
        $out = [];
        foreach ($items as $item) {
            // Exact integral JSON numbers (7.0, 7e0) are the same ID as 7; a float beyond 2^53
            // may already be rounded by the decoder, so it is never cast.
            if (is_array($item) && is_float($item['fileId'] ?? null)
                && is_finite($item['fileId']) && floor($item['fileId']) === $item['fileId']
                && abs($item['fileId']) <= 9007199254740992.0 && $item['fileId'] <= PHP_INT_MAX) {
                $item['fileId'] = (int)$item['fileId'];
            }
            if (!is_array($item) || array_diff(array_keys($item), $keys) !== []
                || !is_int($item['fileId'] ?? null) || $item['fileId'] < 1
                || !is_string($item['subjectType'] ?? null) || !is_string($item['subjectId'] ?? null)
                || preg_match(self::TOKEN, $item['subjectType']) !== 1
                || preg_match(self::TOKEN, $item['subjectId']) !== 1) {
                throw new DomainException('invalid_evidence_reference');
            }
            $revision = null;
            if ($withRevision) {
                $revision = $item['expectedRevision'] ?? null;
                if (!is_string($revision)
                    || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,95}:[0-9a-f]{64}$/D', $revision) !== 1) {
                    throw new DomainException('invalid_evidence_reference');
                }
            }
            $out[] = ['fileId' => $item['fileId'], 'subjectType' => $item['subjectType'],
                'subjectId' => $item['subjectId'], 'expectedRevision' => $revision];
        }
        return $out;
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
        // An invalid subject pair is a validation error whether or not the ID exists.
        $this->assertSubjectPair($subjectType, $subjectId);
        $row = $this->require($spaceId, $evidenceId);
        [$status, , $accessible] = $this->resolve($row, $uid, $subjectType, $subjectId, false);
        // The workspace grant is checked again after the storage work, so metadata is never
        // returned on the strength of two grants that were not valid at the same time.
        $this->access->requireFinancialCapability($spaceId, 'evidence.read');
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
        $authorize = fn() => $this->access->requireFinancialCapability($spaceId, 'evidence.read');
        $authorize();
        return $this->deliver($spaceId, $evidenceId, $subjectType, $subjectId, $this->access->uid(), $authorize);
    }

    /**
     * The original content of an active evidence reference for a portal account, read through the configured
     * technical identity (the portal account has no access to the folder). The caller has already checked the
     * portal grant and that the subject is a document of the granted contact; $authorize re-checks that grant
     * at every point where the member download re-checks the workspace capability. Share checks use the
     * technical identity (whose mounts are read); the audit actor stays the portal account. Only PortalService
     * calls this.
     *
     * @internal
     * @param callable():void $authorize
     * @return array{content:string,name:string}
     */
    public function downloadForPortal(int $spaceId, string $evidenceId, string $subjectType, string $subjectId,
        string $readerUid, callable $authorize): array {
        $authorize();
        // Only an active original of this very subject: any other id is 404 before any read or audit row, so a
        // portal account learns nothing about evidence of other documents.
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_evidence')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('evidence_id', $q->createNamedParameter($evidenceId)))
            ->andWhere($q->expr()->eq('subject_type', $q->createNamedParameter($subjectType)))
            ->andWhere($q->expr()->eq('subject_id', $q->createNamedParameter($subjectId)))
            ->andWhere($q->expr()->eq('state', $q->createNamedParameter('active')))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter(EvidenceReference::ORIGINAL)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException('evidence_not_found');
        }
        $previous = $this->portalReader;
        $this->portalReader = $readerUid;
        try {
            return $this->deliver($spaceId, $evidenceId, $subjectType, $subjectId, $readerUid, $authorize);
        } finally {
            $this->portalReader = $previous;
        }
    }

    /**
     * @param callable():void $authorize
     * @return array{content:string,name:string}
     */
    private function deliver(int $spaceId, string $evidenceId, ?string $subjectType, ?string $subjectId,
        string $uid, callable $authorize): array {
        // An incomplete or empty subject pair is a validation error (422, no audit event) for
        // every reference, before the lookup and before the kind decides anything.
        $this->assertSubjectPair($subjectType, $subjectId);
        $row = $this->require($spaceId, $evidenceId);
        // This route serves original content only; a derivative reference (its own file,
        // version and hash) is metadata-readable but never an original download.
        if ($row['kind'] !== EvidenceReference::ORIGINAL) {
            $this->audit($spaceId, $row, 'evidence.refused');
            throw new DomainException('evidence_unavailable');
        }
        [$status, $bytes] = $this->resolve($row, $uid, $subjectType, $subjectId, true);
        // (the third element, native file access, is only needed by read())
        // Workspace grant re-checked after the storage work, before any content is delivered.
        $authorize();
        if ($status !== EvidenceReference::AVAILABLE || $bytes === null
            || !hash_equals((string)$row['sha256'], EvidenceReference::hashBytes($bytes))) {
            $this->audit($spaceId, $row, 'evidence.refused');
            throw new DomainException('evidence_unavailable');
        }
        // Final live validation of the approved version, immediately before the transaction and
        // outside the row lock (it may reach remote storage, which must never make revoke() wait):
        // the live backend must match the cache entry and the stored version identity, the
        // generation marker (when bound) must match, and without a marker (for example Swift) a
        // fresh content read must still hash to the stored value.
        // This pre-lock check is the live validation point. Nextcloud offers no snapshot of an
        // open stream, and remote I/O must never run under the row lock, so the locked step below
        // only orders approval against revocation and re-checks the cached identity.
        $preNode = $this->file($uid, (int)$row['file_id']);
        $preGone = $preNode === null
            || $this->cacheStale($preNode)
            || $this->versionOf($uid, $preNode, false) !== (preg_replace(
                '/-h[0-9a-f]{16}(-g[0-9a-f]{16})?(-r\d+)?$/D', '', (string)$row['version_id']) ?? '');
        if (!$preGone && $preNode !== null) {
            if (preg_match('/-g([0-9a-f]{16})(-r\d+)?$/D', (string)$row['version_id'], $storedGeneration) === 1) {
                $liveGeneration = $this->objectGeneration($preNode);
                $preGone = !is_string($liveGeneration)
                    || substr(hash('sha256', $liveGeneration), 0, 16) !== $storedGeneration[1];
            } else {
                [$freshVersion, $freshHash, $freshBytes] = $this->observe($uid, $preNode, true, false);
                // The observed version must equal the stored one (only the optional revision
                // suffix is ignored): a generation marker that appeared meanwhile is a change.
                $preGone = !is_string($freshVersion) || !is_string($freshHash) || !is_string($freshBytes)
                    || (preg_replace('/-r\d+$/D', '', $freshVersion) ?? '')
                        !== (preg_replace('/-r\d+$/D', '', (string)$row['version_id']) ?? '')
                    || !hash_equals((string)$row['sha256'], $freshHash)
                    || !hash_equals($bytes, $freshBytes);
            }
        }
        if ($preGone) {
            $this->audit($spaceId, $row, 'evidence.refused');
            throw new DomainException('evidence_unavailable');
        }
        // Order the final active-state check and the success audit against revoke() in one
        // short transaction (no file or object-store I/O inside it). The guarded no-op update
        // takes the row lock, so a concurrent revoke either committed first (409 here) or waits
        // until this approval and its audit record are committed.
        // The enumerating native lookup (share maintenance may run in it) completes before the
        // row lock is taken; inside the lock only the side-effect-free lookup is used.
        $approvedNode = $this->file($uid, (int)$row['file_id']);
        if ($approvedNode === null) {
            $this->audit($spaceId, $row, 'evidence.refused');
            throw new DomainException('evidence_unavailable');
        }
        // Whether the approval relied on another effective share despite a restricted mounted
        // share: only then may the mounted attribute already be download=false under the lock.
        $approvedGrant = $this->downloadGrant($approvedNode);
        if ($approvedGrant === null) {
            // No live effective download grant (e.g. a stale share mount): fail closed.
            $this->audit($spaceId, $row, 'evidence.refused');
            throw new DomainException('evidence_unavailable');
        }
        $this->db->beginTransaction();
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->update('lf_evidence')
                ->set('state', $qb->createNamedParameter('active'))
                ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('evidence_id', $qb->createNamedParameter($evidenceId)))
                ->andWhere($qb->expr()->eq('state', $qb->createNamedParameter('active')));
            $qb->executeStatement();
            // The update may have waited for the row lock while the workspace grant ended:
            // re-check the capability now that the lock is held, before the success audit. A
            // refusal rolls the transaction back (no audit, no bytes released).
            $authorize();
            $current = $this->find($spaceId, $evidenceId);
            $revoked = $current === null || $current['state'] !== 'active';
            // Native file access is re-checked under the lock too (metadata-only lookup, no
            // content read): an unshare during the wait must not release the buffered bytes.
            // Only the filecache-based node resolution runs here; the live backend, version and
            // generation checks were completed just before the transaction (no object-store
            // request may hold the row lock and delay a concurrent revoke).
            $lockedNode = $this->file($uid, (int)$row['file_id'], false);
            // The buffered bytes were approved for the stored version: the node's own mtime/etag
            // identity (no storage request) must still equal it, so a replacement that happened
            // while the guarded update waited is refused. An unchanged readable file passes.
            // The download grant is re-checked side-effect-free too: a downloadable share turned
            // view-only during the wait must not release the buffered bytes.
            $fileGone = $lockedNode === null
                || !$this->grantHolds($lockedNode, $approvedGrant)
                || $this->versionOf($uid, $lockedNode, false) !== (preg_replace(
                    '/-h[0-9a-f]{16}(-g[0-9a-f]{16})?(-r\d+)?$/D', '', (string)$row['version_id']) ?? '');
            if (!$revoked && !$fileGone) {
                $this->audit($spaceId, $row, 'evidence.downloaded');
                $this->db->commit();
            } else {
                $this->db->rollBack();
            }
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        if ($revoked || $fileGone) {
            $this->audit($spaceId, $row, 'evidence.refused');
            throw new DomainException('evidence_unavailable');
        }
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
                // The update may have waited for the row lock; the grant is re-checked now and
                // a refusal rolls the state change and audit back.
                $this->access->requireFinancialCapability($spaceId, 'evidence.revoke');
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
        // A version from observe() proves the object, not the actor's share: the native node
        // is resolved again after the final backend probe in every case.
        $finalNode = $this->file($uid, (int)$row['file_id']);
        $accessible = $finalNode !== null && ($versionId !== null || $this->liveReadable($finalNode));
        if ($accessible && $versionId === null) {
            // The probe can outlast a native share: the actor's node is resolved again after it.
            $finalNode = $this->file($uid, (int)$row['file_id']);
            $accessible = $finalNode !== null;
        }
        // Revocation can commit while the file is observed: neither metadata nor bytes may
        // leave unless the same workspace-scoped row is still active after the observation.
        $current = $this->find((int)$row['space_id'], (string)$row['evidence_id']);
        if ($current === null || $current['state'] !== 'active') {
            return [EvidenceReference::UNAVAILABLE, null, false, (string)($current['state'] ?? 'revoked')];
        }
        // The file may have been replaced between observation and the final lookup: the status
        // then describes a version the final node no longer has, so it is never "available".
        if ($status === EvidenceReference::AVAILABLE && $finalNode !== null && $versionId !== null
            && $this->versionOf($uid, $finalNode, false) !== (preg_replace(
                '/-h[0-9a-f]{16}(-g[0-9a-f]{16})?(-r\d+)?$/D', '', $versionId) ?? '')) {
            return $this->settle($row, [EvidenceReference::UNAVAILABLE, null,
                $accessible && $this->file($uid, (int)$row['file_id']) !== null, 'active']);
        }
        // A generation-bound observation is also compared with the live generation at this
        // final point: the filecache can keep the same mtime and ETag while the object changed.
        if ($status === EvidenceReference::AVAILABLE && $finalNode !== null && $versionId !== null
            && preg_match('/-g([0-9a-f]{16})(-r\d+)?$/D', $versionId, $observedGeneration) === 1) {
            $liveGeneration = $this->objectGeneration($finalNode);
            if (!is_string($liveGeneration)
                || substr(hash('sha256', $liveGeneration), 0, 16) !== $observedGeneration[1]) {
                if (!is_string($liveGeneration)) {
                    // The probe could not confirm the object: access is re-established live and
                    // natively before any full view; otherwise the response is redacted.
                    // The native node is resolved again after the backend read: access that ended
                    // while the probe ran must not stay "accessible".
                    $accessible = $this->liveReadable($this->file($uid, (int)$row['file_id']))
                        && $this->file($uid, (int)$row['file_id']) !== null;
                } else {
                    $accessible = $accessible && $this->file($uid, (int)$row['file_id']) !== null;
                }
                // A revocation can commit during the probe: the state is refreshed before the
                // full view is chosen, so a revoked reference gets the redacted view.
                return $this->settle($row, [EvidenceReference::UNAVAILABLE, null, $accessible, 'active']);
            }
        }
        // Native access is the last step, after every backend probe: a share removed while the
        // probes ran releases neither the full view nor the bytes.
        $lastNode = $accessible ? $this->file($uid, (int)$row['file_id']) : null;
        if ($accessible && $lastNode === null) {
            return $this->settle($row, [EvidenceReference::UNAVAILABLE, null, false, 'active']);
        }
        // The node of the last lookup must still carry the stored base version: a native touch
        // can change the cached mtime after the earlier comparison.
        if ($status === EvidenceReference::AVAILABLE && $lastNode !== null && $versionId !== null
            && $this->versionOf($uid, $lastNode, false) !== (preg_replace(
                '/-h[0-9a-f]{16}(-g[0-9a-f]{16})?(-r\d+)?$/D', '', $versionId) ?? '')) {
            return $this->settle($row, [EvidenceReference::UNAVAILABLE, null, true, 'active']);
        }
        return $this->settle($row,
            [$status, $status === EvidenceReference::AVAILABLE ? $bytes : null, $accessible, 'active']);
    }

    /**
     * The one final workspace-scoped row read of resolve(): a revocation that committed during
     * the probes yields the redacted tuple with the committed state; otherwise the computed
     * result is returned unchanged. Never raises, so a committed link stays a response.
     *
     * @param array<string,mixed> $row
     * @param array{0:string,1:?string,2:bool,3:string} $result
     * @return array{0:string,1:?string,2:bool,3:string}
     */
    private function settle(array $row, array $result): array {
        $latest = $this->find((int)$row['space_id'], (string)$row['evidence_id']);
        if ($latest === null || $latest['state'] !== 'active') {
            return [EvidenceReference::UNAVAILABLE, null, false, (string)($latest['state'] ?? 'revoked')];
        }
        return $result;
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
    private function file(string $uid, int $fileId, bool $enumerateShares = true): ?File {
        $fallback = null;
        try {
            foreach ($this->root->getUserFolder($uid)->getById($fileId) as $node) {
                // Without share enumeration (used while a row lock is held) the lookup only
                // confirms the actor's own cached node; the download grant was decided by the
                // enumerating lookup just before the transaction. No share provider runs here.
                if ($node instanceof File && $node->isReadable()
                    && (!$enumerateShares || !$this->downloadDisabled($node))) {
                    if ($enumerateShares || !$this->mountDownloadDenied($node)) {
                        return $node;
                    }
                    // Lock-safe lookup: a mount that denies download is only a fallback, so the
                    // same eligible mount as the enumerating lookup is preferred when the file
                    // resolves through several mounts (in any order).
                    $fallback ??= $node;
                }
            }
            if ($fallback !== null) {
                return $fallback;
            }
        } catch (\Throwable) {
            // Fail closed and generic; never reveal why the node is unavailable.
        }
        return null;
    }

    /** Whether the actor holds a live native read and download grant for the file. */
    private function disclosable(string $uid, int $fileId): bool {
        $node = $this->file($uid, $fileId, true);
        return $node !== null && $this->liveReadable($node) && $this->downloadGrant($node) !== null;
    }

    /**
     * A share marked "not downloadable" (view only) must never release bytes: fopen() does not
     * enforce that attribute, only the WebDAV plugin does. Every content read resolves the node
     * through file(), so refusing here covers link, observe, read and download. Fails closed
     * when the share attributes cannot be determined.
     */
    private function downloadDisabled(File $node): bool {
        try {
            if (!$this->mountDownloadDenied($node)) {
                return false;
            }
            // The mounted (merged) share keeps an explicit download=false of a view-only direct
            // share even when the actor also holds another share of the same file that allows
            // download. Deny only when every effective share of the actor denies it.
            return !$this->anotherShareAllowsDownload($node);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Side-effect-free check of the mounted share's own download attribute (no share provider
     * enumeration, so it is safe while the evidence row lock is held). True when the mounted
     * share denies download or its attributes cannot be determined (fail closed).
     */
    private function mountDownloadDenied(File $node): bool {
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

    /**
     * Whether any other direct user, group, team or Talk share of this file for the acting user is
     * readable and does not carry an explicit download=false. Fails closed when the shares
     * cannot be determined.
     */
    private function anotherShareAllowsDownload(File $node): bool {
        return $this->allowingShareId($node) !== null;
    }

    /**
     * Identity of the download grant an approval relies on, recorded outside the row lock:
     * '' when the mounted share itself allows download, the full ID of another effective
     * share when the mount is view-only, null when nothing allows it.
     */
    private function downloadGrant(File $node): ?string {
        if ($this->mountDownloadDenied($node)) {
            return $this->allowingShareId($node);
        }
        // A downloadable mount object can outlive its deleted share inside this request, so the
        // effective share is recorded too (enumeration here, outside the row lock) and verified
        // by ID under the lock. '' remains only for storage that is not a share mount; a share
        // mount without a matched live, accepted, readable and downloadable share fails closed.
        return $this->isShareMount($node) ? $this->allowingShareId($node) : '';
    }

    private function isShareMount(File $node): bool {
        try {
            return $node->getStorage()->instanceOfStorage('OCA\\Files_Sharing\\SharedStorage');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Current effective download grant, safe under the row lock: no share enumeration. A
     * mount that allows download holds by itself; for a view-only mount only the specific
     * share recorded at approval is looked up by ID (a single read) and must still allow it.
     * It never depends on the approval-time result alone and fails closed.
     */
    /**
     * The account whose shares decide a download: the signed-in member, or the technical identity while a
     * portal download reads through it. The audit actor stays the signed-in account.
     */
    private function readerUid(): string {
        return $this->portalReader ?? $this->access->uid();
    }

    private function grantHolds(File $locked, ?string $grant): bool {
        // null: no effective grant was found at approval. '': only storage that is not a Files
        // Sharing mount, and only while the mount does not deny download.
        if ($grant === null) {
            return false;
        }
        if ($grant === '') {
            return !$this->isShareMount($locked) && !$this->mountDownloadDenied($locked);
        }
        try {
            $share = $this->container->get(\OCP\Share\IManager::class)
                ->getShareById($grant, $this->readerUid());
            if ($share->getStatus() !== \OCP\Share\IShare::STATUS_ACCEPTED
                || ($share->getPermissions() & \OCP\Constants::PERMISSION_READ) === 0
                || $share->getAttributes()?->getAttribute('permissions', 'download') === false) {
                return false;
            }
            return $this->shareCovers($share->getNodeId(), $locked);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether the recorded share's node is still the file or one of its current ancestors inside
     * the actor's mount. Parent lookups only; no share enumeration. Fails closed.
     */
    private function shareCovers(int|string $shareNodeId, File $file): bool {
        try {
            $mountPath = rtrim($file->getMountPoint()->getMountPoint(), '/');
            $current = $file;
            while (true) {
                if ((int)$current->getId() === (int)$shareNodeId) {
                    return true;
                }
                if (strlen(rtrim($current->getPath(), '/')) <= strlen($mountPath)) {
                    return false;
                }
                $current = $current->getParent();
            }
        } catch (\Throwable) {
            return false;
        }
    }

    private function allowingShareId(File $node): ?string {
        try {
            $uid = $this->readerUid();
            $manager = $this->container->get(\OCP\Share\IManager::class);
        } catch (\Throwable) {
            return null; // Cannot determine: fail closed.
        }
        // Every share type that can be mounted for the actor counts, including team (Circle)
        // and Talk shares: an effective grant of any of them permits the download.
        // Providers match the shared node ID exactly, so a grant on the shared folder that
        // contains the file is found by evaluating the file and each ancestor inside its mount.
        $candidates = [$node];
        try {
            $mountPath = rtrim($node->getMountPoint()->getMountPoint(), '/');
            $current = $node;
            while (strlen(rtrim($current->getPath(), '/')) > strlen($mountPath)) {
                $current = $current->getParent();
                $candidates[] = $current;
            }
        } catch (\Throwable) {
            // Only the file itself is evaluated; the result stays fail closed.
        }
        foreach ([\OCP\Share\IShare::TYPE_USER, \OCP\Share\IShare::TYPE_GROUP,
            \OCP\Share\IShare::TYPE_CIRCLE, \OCP\Share\IShare::TYPE_ROOM] as $type) {
            try {
                $shares = [];
                foreach ($candidates as $candidate) {
                    foreach ($manager->getSharedWith($uid, $type, $candidate, -1, 0) as $found) {
                        $shares[] = $found;
                    }
                }
                foreach ($shares as $share) {
                    // Every share is evaluated, the mounted one included: a merged mount can carry the
                    // ID of a share without attributes, and the explicit download=false check below
                    // already excludes a restricted share without skipping an allowing one.
                    // Pending or rejected shares are not mounted and grant nothing (fail closed).
                    if ($share->getStatus() !== \OCP\Share\IShare::STATUS_ACCEPTED) {
                        continue;
                    }
                    if (($share->getPermissions() & \OCP\Constants::PERMISSION_READ) !== 0
                        && $share->getAttributes()?->getAttribute('permissions', 'download') !== false) {
                        return $share->getFullId();
                    }
                }
            } catch (\Throwable) {
                // A provider that is unavailable grants nothing; the result stays fail closed.
            }
        }
        return null;
    }

    /** Native access confirmed against the storage backend, not only the filecache. */
    private function liveReadable(?File $node): bool {
        if ($node === null) {
            return false;
        }
        try {
            // An oversized live object is readable by definition and is never opened here (an
            // adapter may buffer it whole); the size limit answers later. Unknown size: fail closed.
            $over = $this->liveSizeOverLimit($node);
            if ($over === null) {
                // Stale cached size above the limit on an object store without size metadata: a
                // backend object that reads to EOF within the limit exists and is readable (the
                // cache is merely not current), unlike a missing one. Link and download stay closed.
                return $this->objectMeta($node) === null && $this->liveObjectExceedsLimit($node) === false;
            }
            if ($over) {
                // Oversized: size alone is not read access. On object storage the size already came
                // from the live object (never opened here, an adapter may buffer it whole); on other
                // storage one byte is read to prove the backend permits the read.
                if ($node->getStorage()->instanceOfStorage('OC\\Files\\ObjectStore\\ObjectStoreStorage')) {
                    return true;
                }
                $probe = $node->fopen('r');
                if (!is_resource($probe)) {
                    return false;
                }
                $one = fread($probe, 1);
                fclose($probe);
                return $one !== false;
            }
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
            // The stored object of an encrypted file is ciphertext (never zero bytes): emptiness
            // is decided on the authorized plaintext stream by the caller, here only existence.
            $requireEmpty = $requireEmpty && !$this->encrypted($node);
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
                        if (isset($meta['size'])) {
                            return !$requireEmpty || (int)$meta['size'] === 0;
                        }
                        // No size reported: the stored object itself is read below.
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
     * Bounded probe used only when the object store reports no size: true only when the stored
     * object itself yields more than MAX_BYTES bytes. Tri-state: true when it exceeds the limit,
     * false when it was read to EOF within the limit (it exists and is readable), null on a
     * missing object, an open or read failure, or a storage that is not an object store.
     */
    private function liveObjectExceedsLimit(File $node): ?bool {
        try {
            $storage = $node->getStorage();
            if (!$storage->instanceOfStorage('OC\\Files\\ObjectStore\\ObjectStoreStorage')) {
                return null;
            }
            $candidate = $storage;
            for ($depth = 0; $candidate !== null && $depth < 16; $depth++) {
                if (method_exists($candidate, 'getObjectStore') && method_exists($candidate, 'getURN')) {
                    $stream = $candidate->getObjectStore()->readObject($candidate->getURN((int)$node->getId()));
                    if (!is_resource($stream)) {
                        return null;
                    }
                    $total = 0;
                    $failed = false;
                    while ($total <= self::MAX_BYTES && !feof($stream)) {
                        $chunk = fread($stream, min(65536, self::MAX_BYTES + 1 - $total));
                        if ($chunk === false || $chunk === '') {
                            // A failed or stalled read is unknown; only a clean EOF is "within".
                            $failed = $chunk === false || !feof($stream);
                            break;
                        }
                        $total += strlen($chunk);
                    }
                    fclose($stream);
                    if ($total > self::MAX_BYTES) {
                        return true;
                    }
                    return $failed ? null : false;
                }
                $candidate = method_exists($candidate, 'getWrapperStorage') ? $candidate->getWrapperStorage() : null;
            }
        } catch (\Throwable) {
            // Unknown: never reported as too large.
        }
        return null;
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
                    // Native VersionId is folded into the generation when the adapter exposes it
                    // (Nextcloud's S3 adapter currently does not); without it, a same-bytes
                    // replacement with equal size, ETag and mtime is indistinguishable, which
                    // keeps the SHA-256 identity intact. Documented limit, not a hash regression.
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
        // The object size alone is not a generation marker: a same-size replacement keeps it.
        // Size joins the digest only next to a real marker below.
        $hasMarker = false;
        foreach (['etag', 'ETag', 'mtime', 'LastModified', 'VersionId', 'version'] as $key) {
            if (is_scalar($meta[$key] ?? null) || ($meta[$key] ?? null) instanceof \DateTimeInterface) {
                $hasMarker = true;
            }
        }
        if (!$hasMarker) {
            // Size-only metadata: no generation (the bounded content comparison applies);
            // metadata without any size either is a failed lookup.
            foreach (['size', 'Size', 'ContentLength'] as $key) {
                if (is_scalar($meta[$key] ?? null)) {
                    return null;
                }
            }
            return false;
        }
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
        // Encrypted objects are ciphertext: the empty check applies to the plaintext stream only.
        $requireEmpty = $requireEmpty && !$this->encrypted($node);
        $meta = $this->objectMeta($node);
        if ($meta === false) {
            return false;
        }
        // null: no metadata facility, or size-only metadata (no generation marker).
        $final = $this->generationOf($meta);
        if ($final === false) {
            return false;
        }
        if ($generation !== null) {
            if ($final !== $generation) {
                return false;
            }
            // The optional size is only checked when reported; an empty buffer without a
            // reported size is confirmed through the backend stream.
            if ($requireEmpty) {
                if (isset($meta['size'])) {
                    // Size and generation come from the same response: a single observation.
                    return (int)$meta['size'] === 0;
                }
                // No size reported: confirm EOF on the actual object stream between two
                // matching generation observations; a nonempty or unreadable stream or a
                // changed generation rejects the observation.
                if (!$this->emptyObjectConfirmed($node, true)) {
                    return false;
                }
                $after = $this->objectMeta($node);
                if ($after === false) {
                    return false;
                }
                return $this->generationOf($after) === $generation;
            }
            return true;
        }
        if ($final === null) {
            // No backend generation marker: a final bounded read must equal the buffer on every
            // storage (a same-length, same-mtime in-place write is otherwise invisible).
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
            return $this->emptyObjectConfirmed($node, $requireEmpty);
        }
        // A generation appeared that the first observation did not see.
        return false;
    }

    /** True only when the backend metadata reports a plaintext size above the limit. */
    private function metaSizeOverLimit(File $node): bool {
        if ($this->encrypted($node)) {
            return false; // object size is ciphertext, never compared with the plaintext limit
        }
        $meta = $this->objectMeta($node);
        return is_array($meta) && isset($meta['size']) && is_numeric($meta['size'])
            && (int)$meta['size'] > self::MAX_BYTES;
    }

    /**
     * Sets overLimit only when the live object is shown larger than the limit: by its metadata
     * size, or by a bounded read of the stored object when no size is reported. A missing
     * object, a failed lookup or a size within the limit leave it false (file_not_found).
     */
    private function classifyEmptyCachedLiveSize(File $node): void {
        if ($this->encrypted($node)) {
            return; // object size is ciphertext; the plaintext stream read decides overLimit
        }
        $meta = $this->objectMeta($node);
        $hasSize = is_array($meta) && isset($meta['size']) && is_numeric($meta['size']);
        if ($hasSize) {
            if ((int)$meta['size'] > self::MAX_BYTES) {
                $this->overLimit = true;
            }
        } elseif ($meta !== false && $this->liveObjectExceedsLimit($node) === true) {
            // No metadata size (for example Swift): a bounded read of the stored object.
            $this->overLimit = true;
        }
    }

    /**
     * The observation runs under a native shared lock on the node: renames and overwrites of
     * its path take exclusive locks, so the path cannot be rebound to another file while the
     * bytes are read twice and the identity is compared (the post-read comparisons stay as
     * defence in depth). A lock failure fails closed. The optional revision provenance is
     * looked up after the lock is released and only for an accepted observation, and it must
     * leave the base identity unchanged.
     *
     * @return array{0:?string,1:?string,2:?string} version, SHA-256 and optionally the bytes
     */
    private function observe(string $uid, File $node, bool $withBytes = false,
        bool $withRevision = true): array {
        $locked = false;
        try {
            $node->lock(\OCP\Lock\ILockingProvider::LOCK_SHARED);
            $locked = true;
            $result = $this->observeLocked($uid, $node, $withBytes);
        } catch (\Throwable) {
            $this->overLimit = false;
            return [null, null, null];
        } finally {
            if ($locked) {
                try {
                    $node->unlock(\OCP\Lock\ILockingProvider::LOCK_SHARED);
                } catch (\Throwable) {
                    // A lock that cannot be released is released by the provider's TTL.
                }
            }
        }
        if (!$withRevision || $result[0] === null) {
            return $result;
        }
        try {
            $revisioned = $this->versionOf($uid, $node, true);
            $suffix = preg_match('/-r\d+$/D', $revisioned, $m) === 1 ? $m[0] : '';
            $observedBase = preg_replace('/-h[0-9a-f]{16}(-g[0-9a-f]{16})?$/D', '', $result[0]) ?? '';
            if ($this->baseVersion($revisioned) !== $observedBase) {
                return [null, null, null];
            }
            // The revision listing used the cached node; a replacement after the lock was released
            // could make the new live entry look like the stored revision. The node is resolved
            // again (metadata only) and its own base identity must still equal the observed one,
            // otherwise the observation is discarded; an unchanged base keeps the suffix.
            $fresh = $this->file($uid, (int)$node->getId(), false);
            if ($fresh === null || $this->versionOf($uid, $fresh, false) !== $observedBase) {
                return [null, null, null];
            }
            $result[0] .= $suffix;
        } catch (\Throwable) {
            return [null, null, null];
        }
        return $result;
    }

    /** @return array{0:?string,1:?string,2:?string} version (without revision), SHA-256, bytes */
    private function observeLocked(string $uid, File $node, bool $withBytes = false): array {
        $withRevision = false;
        $this->overLimit = false;
        try {
            // The filecache must be current against the backend before the version
            // identity is trusted; otherwise bytes and version could disagree.
            if ($this->cacheStale($node)) {
                // Stale metadata never creates a link, but the live size decides the error: a
                // bounded stream read sets overLimit only when the live stream exceeds the limit
                // (evidence_too_large); anything else, including a missing object, stays not found.
                if ($this->metaSizeOverLimit($node)) {
                    // Live metadata already names the limit: the stream is never opened.
                    $this->overLimit = true;
                    return [null, null, null];
                }
                $this->readAll($node);
                if (!$this->overLimit && (int)$node->getSize() === 0) {
                    // A cached empty file is served from memory: classify the live object size.
                    $this->classifyEmptyCachedLiveSize($node);
                }
                return [null, null, null];
            }
            // Base identity only: the optional native revision lookup can write version metadata
            // (legacy backend), so it runs after the bounded read accepted the file.
            $versionId = $this->versionOf($uid, $node, false);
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
                // When the backend itself reports a plaintext size above the limit, that
                // metadata decides without opening the stream; unsupported, failed or
                // within-limit metadata keeps the bounded read (a missing object stays not found).
                if ($this->metaSizeOverLimit($node)) {
                    $this->overLimit = true;
                    return [null, null, null];
                }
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
                $this->classifyEmptyCachedLiveSize($node);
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
            // The probe may read the file again (fallback without a backend generation): a
            // version or location change during that last read must not leave the earlier
            // version available, so the identity is re-resolved and compared once more.
            $last = $this->file($uid, $node->getId());
            if ($last === null || $this->cacheStale($last)
                || $last->getStorage()->getId() !== $node->getStorage()->getId()
                || $last->getInternalPath() !== $node->getInternalPath()
                || $this->versionOf($uid, $last, false) !== $this->baseVersion($versionId)) {
                return [null, null, null];
            }
            // The filecache can still match after the backend object changed since the probe: a
            // store reporting a generation must show the same one for the last resolved node. A
            // missing, failed or different generation rejects the observation.
            if ($generation !== null && $this->generationOf($this->objectMeta($last)) !== $generation) {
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

    /**
     * Live plaintext size from the node's storage (no stream): true above MAX_BYTES, false within
     * it, null when the size cannot be determined (callers fail closed).
     */
    private function liveSizeOverLimit(File $node): ?bool {
        // On primary object storage filesize() answers from the filecache, which survives a deleted
        // object: the live object metadata decides there (a missing object fails closed and follows
        // the not-found path). An object store without a size, or an encrypted object (ciphertext
        // size), proceeds to the bounded stream read, as before.
        $meta = $this->objectMeta($node);
        if ($meta === false) {
            return null;
        }
        if (is_array($meta)) {
            if ($this->encrypted($node) || !isset($meta['size']) || !is_numeric($meta['size'])) {
                return false;
            }
            return (int)$meta['size'] > self::MAX_BYTES;
        }
        try {
            $size = $node->getStorage()->filesize($node->getInternalPath());
        } catch (\Throwable) {
            return null;
        }
        if ($size === false || !is_int($size) && !is_float($size) && !(is_string($size) && ctype_digit($size))) {
            return null;
        }
        if ($size > self::MAX_BYTES) {
            try {
                $objectStore = $node->getStorage()->instanceOfStorage('OC\\Files\\ObjectStore\\ObjectStoreStorage');
            } catch (\Throwable) {
                return null;
            }
            // Primary object storage without metadata support (for example Swift): the size came
            // from the filecache, which survives a deleted object. Oversized is reported only when
            // a bounded read of the stored object confirms it; otherwise the answer is unknown
            // (fail closed: file_not_found, and never a readable original).
            if ($objectStore) {
                if ($this->encrypted($node)) {
                    // The cached size of an encrypted object proves neither existence nor the
                    // plaintext size: the bounded plaintext stream read decides (a missing object
                    // fails to open and stays file_not_found; an oversized one trips the bound).
                    return false;
                }
                if ($this->liveObjectExceedsLimit($node) !== true) {
                    // Missing, unreadable or (cache stale) within the limit: unknown here, so
                    // observation, link and download fail closed. liveReadable() separately
                    // accepts a readable within-limit object so read() keeps its full view.
                    return null;
                }
            }
        }
        return $size > self::MAX_BYTES;
    }

    /** Complete, bounded read of the node's stream; null on any failure or a partial read. */
    private function readAll(File $node): ?string {
        // The live size is asked from the storage before any stream is opened, so an adapter that
        // buffers the whole object on open never transfers an oversized file. The cached size is
        // not trusted (it may be stale); an unknown size fails closed.
        $over = $this->liveSizeOverLimit($node);
        if ($over !== false) {
            $this->overLimit = $over === true;
            return null;
        }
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

    /**
     * Whether this file's own content is stored encrypted (fails closed to true). The cache
     * entry's encryption state decides, not the mere presence of the encryption wrapper: a
     * plaintext file on a wrapped storage still has an object size that describes its bytes.
     */
    private function encrypted(File $node): bool {
        try {
            return $node->isEncrypted();
        } catch (\Throwable) {
            return true;
        }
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
                // hasUpdated() is always false here. Timestamps of the cache and of the object
                // come from different clocks (a native copy keeps the source's cache times but
                // is a new object), so they are never compared. Changes during an observation
                // are rejected by observe() (generation, second read, final probe). A failed
                // lookup on a metadata-capable store fails closed; unsupported metadata (null,
                // for example Swift) is not stale and keeps the bounded content comparison;
                // a reported size must equal the cached size.
                $meta = $this->objectMeta($node);
                if ($meta === false) {
                    return true;
                }
                // With server-side encryption the object holds ciphertext while the cache size is
                // plaintext: the two never describe the same representation and are not compared
                // (the generation check and the plaintext reads still apply).
                if (is_array($meta) && isset($meta['size']) && is_numeric($meta['size']) && !$this->encrypted($node)) {
                    return (int)$meta['size'] !== (int)$node->getSize();
                }
                return false;
            }
            $live = $storage->filemtime($node->getInternalPath());
            // A missing backend file reports false, which must never pass as an epoch mtime;
            // a real integer 0 stays comparable.
            return $live === false || (int)$live !== $stored;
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
                    // Known limit: when a stored revision has the same timestamp as the live
                    // mtime, the legacy backend gives both one revision ID and this filter cannot
                    // tell them apart; the suffix is provenance only and the SHA-256 decides.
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
