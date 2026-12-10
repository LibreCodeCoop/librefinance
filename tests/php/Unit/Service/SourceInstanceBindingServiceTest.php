<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Service\SourceInstanceBindingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/** Decision rules of the verified source-instance binding; synthetic, no I/O. */
final class SourceInstanceBindingServiceTest extends TestCase {
    private function service(): SourceInstanceBindingService {
        $service = (new ReflectionClass(SourceInstanceBindingService::class))->newInstanceWithoutConstructor();
        $property = new \ReflectionProperty(SourceInstanceBindingService::class, 'validator');
        $property->setValue($service, new BundleValidator());
        return $service;
    }

    /** @return array<string,mixed> */
    private static function row(string $instance = 'inst-1', int $revision = 1): array {
        return ['space_id' => 7, 'source_system' => 'generic', 'source_company_id' => 'co-1',
            'instance_id' => $instance, 'evidence_digest' => str_repeat('a', 64), 'revision' => $revision,
            'confirmed_by' => 'alice', 'confirmed_at' => 100, 'updated_at' => 100];
    }

    private function resolve(array $row, string $instance, int $expected): array {
        $method = new ReflectionMethod(SourceInstanceBindingService::class, 'resolveExisting');
        return $method->invoke($this->service(), $row, $instance, $expected);
    }

    public function testMatchingRepeatIsIdempotentAndWritesNothing(): void {
        $first = $this->resolve(self::row(), 'inst-1', 0);
        $again = $this->resolve(self::row(), 'inst-1', 1);
        self::assertSame($first, $again);
        self::assertSame('verified', $again['status']);
        self::assertSame(1, $again['revision']);
        self::assertFalse($again['created']);
        foreach (['journalCreated', 'paymentCreated', 'reconciliationCreated',
            'settlementCreated', 'recordsRewritten'] as $flag) {
            self::assertFalse($again[$flag], $flag);
        }
    }

    public function testDifferentInstanceOnBoundNamespaceIsAConflictNotAReplay(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('source_binding_conflict');
        $this->resolve(self::row(), 'inst-2', 0);
    }

    public function testConflictWinsOverStaleRevision(): void {
        $this->expectExceptionMessage('source_binding_conflict');
        $this->resolve(self::row(), 'inst-2', 9);
    }

    public function testStaleExpectedRevisionIsRefused(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('source_binding_stale');
        $this->resolve(self::row('inst-1', 3), 'inst-1', 2);
    }

    #[DataProvider('malformedEvidence')]
    public function testMissingOrMalformedEvidenceStaysUnknown(string $bundle): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_import_bundle');
        $this->service()->inspectEvidence($bundle);
    }

    /** @return array<string,array{string}> */
    public static function malformedEvidence(): array {
        return [
            'empty' => [''],
            'not json' => ['{'],
            'list' => ['[]'],
            'no manifest' => ['{"chunks":{}}'],
            'extra key' => ['{"manifest":"{}","extra":1}'],
            'self-asserted label without evidence' => ['{"manifest":"{\"source\":{\"instanceId\":\"x\"}}"}'],
        ];
    }
}
