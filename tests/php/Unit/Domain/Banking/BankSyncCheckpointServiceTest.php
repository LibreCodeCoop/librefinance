<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\BankSyncCheckpointService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BankSyncCheckpointServiceTest extends TestCase {
    public static function rejectedWindows(): array {
        return [
            'incomplete window' => [100, 200, false, null, 'sync_window_incomplete'],
            'incomplete wins over invalid range' => [200, 100, false, null, 'sync_window_incomplete'],
            'end equals start' => [100, 100, true, null, 'sync_window_invalid'],
            'end before start' => [200, 100, true, null, 'sync_window_invalid'],
            'negative start' => [-1, 100, true, null, 'sync_window_invalid'],
            'backwards checkpoint' => [10, 150, true, 200, 'sync_checkpoint_backwards'],
            'overlap ending before stored end' => [150, 199, true, 200, 'sync_checkpoint_backwards'],
        ];
    }

    #[DataProvider('rejectedWindows')]
    public function testRejectedWindow(int $start, int $end, bool $complete, ?int $stored, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        BankSyncCheckpointService::validateWindow($start, $end, $complete, $stored);
    }

    public static function acceptedWindows(): array {
        return [
            'first window' => [0, 1, null],
            'adjacent half-open window' => [200, 300, 200],
            'overlap that moves forward' => [150, 250, 200],
            'replay of the same end' => [100, 200, 200],
        ];
    }

    #[DataProvider('acceptedWindows')]
    public function testAcceptedWindow(int $start, int $end, ?int $stored): void {
        BankSyncCheckpointService::validateWindow($start, $end, true, $stored);
        $this->addToAssertionCount(1);
    }

    public function testFenceAndExpiryRules(): void {
        $this->assertTrue(BankSyncCheckpointService::leaseValid('w1', 3, 1000, 'w1', 3, 999));
        $this->assertFalse(BankSyncCheckpointService::leaseValid('w1', 3, 1000, 'w1', 3, 1000), 'expiry is exclusive');
        $this->assertFalse(BankSyncCheckpointService::leaseValid('w1', 3, 1000, 'w1', 2, 10), 'stale fence');
        $this->assertFalse(BankSyncCheckpointService::leaseValid('w1', 3, 1000, 'w2', 3, 10), 'other holder');
        $this->assertFalse(BankSyncCheckpointService::leaseValid(null, 3, null, 'w1', 3, 10), 'released lease');
    }

    public function testTtlAndHolderBounds(): void {
        BankSyncCheckpointService::validateTtl(BankSyncCheckpointService::MIN_TTL);
        BankSyncCheckpointService::validateTtl(BankSyncCheckpointService::MAX_TTL);
        BankSyncCheckpointService::validateHolder(str_repeat('a', 64));
        foreach ([0, -5, BankSyncCheckpointService::MAX_TTL + 1] as $ttl) {
            try {
                BankSyncCheckpointService::validateTtl($ttl);
                $this->fail('ttl accepted: ' . $ttl);
            } catch (DomainException $e) {
                $this->assertSame('sync_ttl_invalid', $e->getMessage());
            }
        }
        foreach (['', 'with space', str_repeat('a', 65)] as $holder) {
            try {
                BankSyncCheckpointService::validateHolder($holder);
                $this->fail('holder accepted');
            } catch (DomainException $e) {
                $this->assertSame('sync_holder_invalid', $e->getMessage());
            }
        }
    }

    public function testANewConnectionCheckpointIsNotBoundByAPreviousConnectionEnd(): void {
        // The checkpoint is per connection: a recreated connection has no stored end, so its first
        // window may end before the revoked connection's end, while the same window is still
        // rejected as backwards for a connection that already advanced.
        BankSyncCheckpointService::validateWindow(100, 150, true, null);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('sync_checkpoint_backwards');
        BankSyncCheckpointService::validateWindow(100, 150, true, 200);
    }

    public function testAConflictCannotCompleteAWindow(): void {
        // A conflict is never a complete window, so the checkpoint cannot advance.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('sync_window_incomplete');
        BankSyncCheckpointService::validateWindow(100, 200, false, null);
    }

    public function testServiceActorCannotBeAUserUid(): void {
        $this->assertStringContainsString(':', BankSyncCheckpointService::SERVICE_ACTOR);
    }
}
