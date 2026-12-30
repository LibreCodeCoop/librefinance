<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OCA\LibreFinance\Domain\Banking\PayeePrompt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PayeePromptTest extends TestCase {
    private const NOW = 1798500000; // 2026-12-29

    /** @return array<string,mixed> a stored destination row */
    private static function row(int $id, array $overrides = []): array {
        return array_merge([
            'id' => (string)$id, 'contact_id' => '3', 'method' => 'pix_key', 'key_type' => 'cpf',
            'pix_key' => '52998224725', 'is_preferred' => '0', 'source' => 'manual', 'confirmed_at' => null,
            'rejected_by' => null, 'preference_requested_at' => null, 'archived_at' => null,
            'user_confirmed_at' => null, 'user_confirmed_by' => null, 'created_at' => '1766100000',
        ], $overrides);
    }

    private static function preferred(int $id, array $overrides = []): array {
        return self::row($id, ['is_preferred' => '1'] + $overrides);
    }

    private static function pending(int $id, array $overrides = []): array {
        return self::row($id, ['source' => 'portal'] + $overrides);
    }

    public function testOffAsksNothingWhateverTheData(): void {
        foreach ([[], [self::preferred(1)], [self::pending(1)]] as $rows) {
            self::assertSame('none', PayeePrompt::decide('off', 0, $rows, self::NOW)['reason']);
        }
        self::assertSame('none', PayeePrompt::decide('unknown', 0, [], self::NOW)['reason']);
    }

    public function testMissingAsksAContactWithoutDestinations(): void {
        foreach (['missing', 'missing_and_confirm'] as $mode) {
            self::assertSame(['reason' => 'missing', 'destinationId' => null, 'confirmedAt' => null],
                PayeePrompt::decide($mode, 0, [], self::NOW));
        }
    }

    public function testArchivedRejectedAndUnpreferredDestinationsDoNotCount(): void {
        $rows = [
            self::preferred(1, ['archived_at' => '1766200000']),
            self::pending(2, ['rejected_by' => 'finance', 'archived_at' => '1766200000']),
            // Usable but not preferred (the preferred one was archived): payments have nothing to use.
            self::row(3),
        ];
        self::assertSame('missing', PayeePrompt::decide('missing', 0, $rows, self::NOW)['reason']);
    }

    public function testDetailsWaitingForTheFinanceTeamAreEnoughForMissing(): void {
        self::assertSame('none', PayeePrompt::decide('missing', 0, [self::pending(4)], self::NOW)['reason']);
        self::assertSame('none', PayeePrompt::decide('missing_and_confirm', 0, [self::pending(4)], self::NOW)['reason']);
    }

    public function testMissingModeNeverAsksToConfirm(): void {
        self::assertSame('none', PayeePrompt::decide('missing', 0, [self::preferred(5)], self::NOW)['reason']);
    }

    public function testConfirmModeAsksForThePreferredDestinationNeverConfirmedByTheMember(): void {
        $rows = [self::row(6, ['user_confirmed_at' => null]), self::preferred(7)];
        self::assertSame(['reason' => 'confirm', 'destinationId' => 7, 'confirmedAt' => null],
            PayeePrompt::decide('missing_and_confirm', 0, $rows, self::NOW));
    }

    public function testAConfirmedPortalDestinationIsUsable(): void {
        $row = self::preferred(8, ['source' => 'portal', 'confirmed_at' => '1766150000']);
        self::assertSame('confirm', PayeePrompt::decide('missing_and_confirm', 0, [$row], self::NOW)['reason']);
    }

    public function testOnceConfirmedWithoutIntervalIsNeverAskedAgain(): void {
        $row = self::preferred(9, ['user_confirmed_at' => '1500000000']);
        self::assertSame('none', PayeePrompt::decide('missing_and_confirm', 0, [$row], self::NOW)['reason']);
    }

    public function testTheIntervalExpiresInCalendarMonths(): void {
        $at = (new DateTimeImmutable('2026-06-29 12:00:00 UTC'))->getTimestamp();
        $row = self::preferred(10, ['user_confirmed_at' => (string)$at]);
        $justBefore = (new DateTimeImmutable('2026-12-29 11:59:59 UTC'))->getTimestamp();
        $atExpiry = (new DateTimeImmutable('2026-12-29 12:00:00 UTC'))->getTimestamp();
        self::assertSame('none', PayeePrompt::decide('missing_and_confirm', 6, [$row], $justBefore)['reason']);
        self::assertSame(['reason' => 'confirm', 'destinationId' => 10, 'confirmedAt' => $at],
            PayeePrompt::decide('missing_and_confirm', 6, [$row], $atExpiry));
        self::assertSame('none', PayeePrompt::decide('missing_and_confirm', 12, [$row], $atExpiry)['reason']);
    }

    public function testARequestedPreferenceWaitingForTheFinanceTeamStopsTheConfirmation(): void {
        $rows = [self::preferred(11), self::pending(12, ['preference_requested_at' => '1766300000'])];
        self::assertSame('none', PayeePrompt::decide('missing_and_confirm', 0, $rows, self::NOW)['reason']);
        // Details sent without asking to be paid with them leave the current ones to confirm.
        $rows = [self::preferred(11), self::pending(12)];
        self::assertSame('confirm', PayeePrompt::decide('missing_and_confirm', 0, $rows, self::NOW)['reason']);
    }

    public static function invalidProvider(): array {
        return [
            'unknown mode' => ['always', 0],
            'empty mode' => ['', 0],
            'negative interval' => ['missing_and_confirm', -1],
            'interval too long' => ['missing_and_confirm', 61],
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testValidateRefusesUnknownModesAndIntervals(string $mode, int $months): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_payee_prompt');
        PayeePrompt::validate($mode, $months);
    }

    public function testValidateAcceptsEveryModeAndTheIntervalBounds(): void {
        foreach (PayeePrompt::MODES as $mode) {
            foreach ([0, 60] as $months) {
                PayeePrompt::validate($mode, $months);
            }
        }
        self::assertSame(['off', 'missing', 'missing_and_confirm'], PayeePrompt::MODES);
    }

    public function testNotNowWaitsForTheNextDayInTheMembersTimeZone(): void {
        $now = (new DateTimeImmutable('2026-12-29 23:30:00', new DateTimeZone('America/Sao_Paulo')))->getTimestamp();
        self::assertSame((new DateTimeImmutable('2026-12-30 00:00:00', new DateTimeZone('America/Sao_Paulo')))->getTimestamp(),
            PayeePrompt::postponedUntil($now, new DateTimeZone('America/Sao_Paulo')));
        // 02:30 UTC is already the 30th in UTC: the next day there is the 31st.
        self::assertSame((new DateTimeImmutable('2026-12-31 00:00:00 UTC'))->getTimestamp(),
            PayeePrompt::postponedUntil($now, new DateTimeZone('UTC')));
    }

    public function testTheCycleChangesOnlyWithThePrompts(): void {
        $a = ['spaceId' => 1, 'contactId' => 2, 'reason' => 'missing', 'destinationId' => null, 'confirmedAt' => null];
        $b = ['spaceId' => 1, 'contactId' => 3, 'reason' => 'confirm', 'destinationId' => 9, 'confirmedAt' => null];
        self::assertSame('', PayeePrompt::cycle([]));
        self::assertSame(PayeePrompt::cycle([$a, $b]), PayeePrompt::cycle([$b, $a]));
        self::assertNotSame(PayeePrompt::cycle([$a]), PayeePrompt::cycle([$a, $b]));
        self::assertNotSame(PayeePrompt::cycle([$b]), PayeePrompt::cycle([['confirmedAt' => 1700000000] + $b]));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', PayeePrompt::cycle([$a]));
    }
}
