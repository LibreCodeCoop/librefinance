<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Evidence;

use DomainException;
use OCA\LibreFinance\Domain\Evidence\EvidenceReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EvidenceReferenceTest extends TestCase {
    private const BYTES = 'synthetic statement bytes';

    private function ref(array $over = []): EvidenceReference {
        $args = array_replace([
            'spaceId' => 1, 'evidenceId' => 'ev-1', 'subjectType' => 'statement',
            'subjectId' => 'st-1', 'fileId' => 42, 'versionId' => 'v1',
            'sha256' => EvidenceReference::hashBytes(self::BYTES),
        ], $over);
        return new EvidenceReference(...$args);
    }

    public function testExactHashAndMetadata(): void {
        $hash = hash('sha256', self::BYTES);
        $ref = $this->ref();
        $this->assertSame($hash, $ref->sha256);
        $this->assertTrue($ref->isOriginal());
        $data = $ref->toArray();
        $this->assertSame(1, $data['contractVersion']);
        $this->assertNull($data['derivativeId']);
        $this->assertArrayNotHasKey('content', $data);
    }

    public function testNeutralAttachmentValuesBuildAnExactOriginalReferenceAndNeverMatchAnotherHash(): void {
        // The neutral attachment layout values (bill subject, original role, lowercase SHA-256).
        $hash = hash('sha256', 'neutral attachment bytes');
        $ref = $this->ref(['subjectType' => 'bill', 'subjectId' => 'bill-dest-1', 'sha256' => $hash,
            'kind' => EvidenceReference::ORIGINAL]);
        $this->assertTrue($ref->isOriginal());
        $this->assertSame('available', $ref->status(1, 'bill', 'bill-dest-1', 42, 'v1', $hash));
        $this->assertSame('unavailable', $ref->status(1, 'bill', 'bill-dest-1', 42, 'v1', hash('sha256', 'other')));
        $this->assertSame('unavailable', $ref->status(2, 'bill', 'bill-dest-1', 42, 'v1', $hash));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_evidence_hash');
        $this->ref(['sha256' => strtoupper($hash)]);
    }

    public function testExactMatchIsAvailable(): void {
        $ref = $this->ref();
        $this->assertSame('available', $ref->status(1, 'statement', 'st-1', 42, 'v1', $ref->sha256));
        $ref->assertAvailable(1, 'statement', 'st-1', 42, 'v1', $ref->sha256);
    }

    public static function mismatches(): array {
        $h = hash('sha256', self::BYTES);
        $changed = hash('sha256', 'changed synthetic bytes');
        return [
            'cross workspace' => [2, 'statement', 'st-1', 42, 'v1', $h],
            'other subject type' => [1, 'import', 'st-1', 42, 'v1', $h],
            'other subject' => [1, 'statement', 'st-2', 42, 'v1', $h],
            'other file' => [1, 'statement', 'st-1', 43, 'v1', $h],
            'new version' => [1, 'statement', 'st-1', 42, 'v2', $h],
            'changed hash' => [1, 'statement', 'st-1', 42, 'v1', $changed],
            'deleted or revoked' => [1, 'statement', 'st-1', 42, null, null],
            'missing hash' => [1, 'statement', 'st-1', 42, 'v1', null],
            'uppercase hash' => [1, 'statement', 'st-1', 42, 'v1', strtoupper($h)],
        ];
    }

    #[DataProvider('mismatches')]
    public function testMismatchFailsClosed(int $space, string $type, string $subject,
        int $file, ?string $version, ?string $hash): void {
        $ref = $this->ref();
        $this->assertSame('unavailable', $ref->status($space, $type, $subject, $file, $version, $hash));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('evidence_unavailable');
        $ref->assertAvailable($space, $type, $subject, $file, $version, $hash);
    }

    public function testDerivativeIsDistinctAndIdentified(): void {
        $derivative = $this->ref(['kind' => 'derivative', 'derivativeId' => 'ocr-1']);
        $this->assertFalse($derivative->isOriginal());
        $this->assertSame('ocr-1', $derivative->toArray()['derivativeId']);
    }

    public static function invalid(): array {
        return [
            'zero space' => [['spaceId' => 0], 'invalid_evidence_reference'],
            'negative space' => [['spaceId' => -1], 'invalid_evidence_reference'],
            'zero file' => [['fileId' => 0], 'invalid_evidence_reference'],
            'empty evidence' => [['evidenceId' => ''], 'invalid_evidence_reference'],
            'empty subject' => [['subjectId' => ''], 'invalid_evidence_reference'],
            'path-like subject' => [['subjectId' => '../x'], 'invalid_evidence_reference'],
            'empty version' => [['versionId' => ''], 'invalid_evidence_reference'],
            'short hash' => [['sha256' => 'abc'], 'invalid_evidence_hash'],
            'uppercase hash' => [['sha256' => strtoupper(hash('sha256', 'x'))], 'invalid_evidence_hash'],
            'unknown kind' => [['kind' => 'copy'], 'invalid_evidence_kind'],
            'original with derivative id' => [['derivativeId' => 'd1'], 'invalid_evidence_kind'],
            'derivative without id' => [['kind' => 'derivative'], 'invalid_evidence_kind'],
            'derivative reuses evidence id' => [
                ['kind' => 'derivative', 'derivativeId' => 'ev-1'], 'invalid_evidence_kind'],
        ];
    }

    #[DataProvider('invalid')]
    public function testInvalidValuesRejected(array $over, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        $this->ref($over);
    }
}
