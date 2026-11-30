<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Evidence;

use DomainException;

/**
 * Immutable typed evidence reference value (contract version 1).
 *
 * It binds an owning workspace and an explicit subject to one Nextcloud file ID,
 * an explicit immutable version identifier and the canonical SHA-256 of that
 * version. It is a pure value: it performs no file resolution, no file or
 * financial authorization and no persistence, and never carries bytes. A caller
 * must still authorize both the file and the workspace capability before use.
 * Identifiers alone never imply access.
 */
final readonly class EvidenceReference {
    public const CONTRACT_VERSION = 1;
    public const ORIGINAL = 'original';
    public const DERIVATIVE = 'derivative';

    public const AVAILABLE = 'available';
    public const UNAVAILABLE = 'unavailable';

    private const TOKEN = '/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$/D';

    public function __construct(
        public int $spaceId,
        public string $evidenceId,
        public string $subjectType,
        public string $subjectId,
        public int $fileId,
        public string $versionId,
        public string $sha256,
        public string $kind = self::ORIGINAL,
        public ?string $derivativeId = null,
    ) {
        if ($spaceId < 1 || $fileId < 1) {
            throw new DomainException('invalid_evidence_reference');
        }
        foreach ([$evidenceId, $subjectType, $subjectId, $versionId] as $token) {
            if (preg_match(self::TOKEN, $token) !== 1) {
                throw new DomainException('invalid_evidence_reference');
            }
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $sha256) !== 1) {
            throw new DomainException('invalid_evidence_hash');
        }
        if ($kind === self::ORIGINAL) {
            if ($derivativeId !== null) {
                throw new DomainException('invalid_evidence_kind');
            }
        } elseif ($kind === self::DERIVATIVE) {
            if ($derivativeId === null || preg_match(self::TOKEN, $derivativeId) !== 1
                || $derivativeId === $evidenceId) {
                throw new DomainException('invalid_evidence_kind');
            }
        } else {
            throw new DomainException('invalid_evidence_kind');
        }
    }

    public static function hashBytes(string $bytes): string {
        return hash('sha256', $bytes);
    }

    public function isOriginal(): bool {
        return $this->kind === self::ORIGINAL;
    }

    /**
     * Compare this historical reference with a separately obtained observation
     * of the file. A null observed version/hash means deleted, revoked or
     * otherwise unavailable. Anything not an exact match fails closed; the
     * historical reference is never reinterpreted as a newer version.
     *
     * @return string self::AVAILABLE or self::UNAVAILABLE
     */
    public function status(int $spaceId, string $subjectType, string $subjectId,
        int $fileId, ?string $versionId, ?string $sha256): string {
        if ($spaceId !== $this->spaceId
            || $subjectType !== $this->subjectType
            || $subjectId !== $this->subjectId
            || $fileId !== $this->fileId
            || $versionId === null || $sha256 === null
            || !hash_equals($this->versionId, $versionId)
            || !hash_equals($this->sha256, $sha256)) {
            return self::UNAVAILABLE;
        }
        return self::AVAILABLE;
    }

    /** @throws DomainException evidence_unavailable unless an exact match. */
    public function assertAvailable(int $spaceId, string $subjectType, string $subjectId,
        int $fileId, ?string $versionId, ?string $sha256): void {
        if ($this->status($spaceId, $subjectType, $subjectId, $fileId, $versionId, $sha256)
            !== self::AVAILABLE) {
            throw new DomainException('evidence_unavailable');
        }
    }

    /** Bounded metadata only; never bytes, paths or file names. */
    public function toArray(): array {
        return [
            'contractVersion' => self::CONTRACT_VERSION,
            'spaceId' => $this->spaceId,
            'evidenceId' => $this->evidenceId,
            'subjectType' => $this->subjectType,
            'subjectId' => $this->subjectId,
            'fileId' => $this->fileId,
            'versionId' => $this->versionId,
            'sha256' => $this->sha256,
            'kind' => $this->kind,
            'derivativeId' => $this->derivativeId,
        ];
    }
}
