<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\ProviderStatementIngestionService;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Batch-shape and actor rules run before any dependency is touched, so the
 * service is built without its (final) collaborators. Database behavior,
 * replay, concurrency and atomicity are covered by the installed integration
 * suite tests/integration/domains/banking-provider-staging.php.
 */
final class ProviderStatementIngestionServiceTest extends TestCase {
    private function service(): ProviderStatementIngestionService {
        return (new ReflectionClass(ProviderStatementIngestionService::class))->newInstanceWithoutConstructor();
    }

    private static function entry(string $id = 'EXT-1'): BankStatementEntry {
        return new BankStatementEntry($id, '2026-06-06', 100, 'Synthetic');
    }

    public function testServiceActorIsReservedAndNotAValidNextcloudUserId(): void {
        self::assertSame('librefinance:bank-provider', ProviderStatementIngestionService::SERVICE_ACTOR);
        // A Nextcloud user id may only use letters, digits and _.@- so a colon can never be a user.
        self::assertStringContainsString(':', ProviderStatementIngestionService::SERVICE_ACTOR);
        self::assertLessThanOrEqual(64, strlen(ProviderStatementIngestionService::SERVICE_ACTOR));
    }

    public function testEntryExposesNoActorField(): void {
        self::assertSame(['externalId', 'date', 'amountMinor', 'description'],
            array_keys(get_object_vars(self::entry())));
    }

    /** @return array<string,array{0:string,1:array,2:string}> */
    public static function invalidBatches(): array {
        $big = [];
        for ($i = 0; $i <= ProviderStatementIngestionService::MAX_ENTRIES; ++$i) {
            $big[] = self::entry('E' . $i);
        }
        return [
            'empty batch' => ['batch-1', [], 'invalid_import_batch'],
            'oversized batch' => ['batch-1', $big, 'invalid_import_batch'],
            'blank key' => ['', [self::entry()], 'invalid_import_batch'],
            'key with space' => ['bad key', [self::entry()], 'invalid_import_batch'],
            'key with trailing newline' => ["batch\n", [self::entry()], 'invalid_import_batch'],
            'key too long' => [str_repeat('a', 129), [self::entry()], 'invalid_import_batch'],
            'not a list' => ['batch-1', ['x' => self::entry()], 'invalid_import_batch'],
            'duplicate entry' => ['batch-1', [self::entry(), self::entry()], 'invalid_import_transaction'],
            'foreign entry shape' => ['batch-1', [['externalId' => 'E', 'actor' => 'admin']], 'invalid_import_transaction'],
        ];
    }

    #[DataProvider('invalidBatches')]
    public function testInvalidBatchIsRejectedBeforeAnyDependency(string $key, array $entries, string $code): void {
        try {
            $this->service()->accept(1, 1, $key, $entries, 'BRL');
            self::fail('expected a DomainException');
        } catch (DomainException $e) {
            self::assertSame($code, $e->getMessage());
        }
    }
}
