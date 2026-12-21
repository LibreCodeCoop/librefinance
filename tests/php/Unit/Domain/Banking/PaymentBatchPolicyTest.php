<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\PaymentBatchPolicy as Policy;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException as E;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentBatchPolicyTest extends TestCase {
    /** 2026-12-19 12:00 UTC = 09:00 in Brasília. */
    private const NOW = 1797681600;

    /** @return iterable<string,array{0:string,1:string,2:bool}> */
    public static function transitions(): iterable {
        foreach ([
            [Policy::DRAFT, Policy::PENDING_APPROVAL, true],
            [Policy::DRAFT, Policy::APPROVED, false],
            [Policy::DRAFT, Policy::EXECUTING, false],
            [Policy::PENDING_APPROVAL, Policy::APPROVED, true],
            [Policy::PENDING_APPROVAL, Policy::DRAFT, true],
            [Policy::PENDING_APPROVAL, Policy::EXECUTING, false],
            [Policy::APPROVED, Policy::EXECUTING, true],
            [Policy::APPROVED, Policy::DRAFT, true],
            [Policy::APPROVED, Policy::PENDING_APPROVAL, true],
            [Policy::APPROVED, Policy::CANCELLED, true],
            [Policy::EXECUTING, Policy::DRAFT, false],
            [Policy::EXECUTING, Policy::APPROVED, false],
            [Policy::EXECUTING, Policy::COMPLETED, true],
            [Policy::COMPLETED, Policy::CANCELLED, false],
            [Policy::CANCELLED, Policy::DRAFT, false],
            [Policy::COMPLETED_WITH_FAILURES, Policy::EXECUTING, false],
        ] as [$from, $to, $allowed]) {
            yield "$from->$to" => [$from, $to, $allowed];
        }
    }

    #[DataProvider('transitions')]
    public function testStateMachine(string $from, string $to, bool $allowed): void {
        $this->assertSame($allowed, Policy::canTransition($from, $to));
    }

    public function testForbiddenTransitionIsAStateConflict(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('payment_batch_state_conflict');
        Policy::requireTransition(Policy::EXECUTING, Policy::DRAFT);
    }

    public function testFinalStatusWaitsForEveryItem(): void {
        $this->assertNull(Policy::finalStatus(['paid', 'processing']));
        $this->assertNull(Policy::finalStatus(['paid', 'unknown']));
        $this->assertNull(Policy::finalStatus(['pending']));
        $this->assertSame(Policy::COMPLETED, Policy::finalStatus(['paid', 'paid']));
        $this->assertSame(Policy::COMPLETED_WITH_FAILURES, Policy::finalStatus(['paid', 'failed']));
        $this->assertSame(Policy::COMPLETED_WITH_FAILURES, Policy::finalStatus(['paid', 'cancelled']));
        $this->assertSame(Policy::COMPLETED_WITH_FAILURES, Policy::finalStatus(['failed', 'cancelled']));
        $this->assertSame(Policy::CANCELLED, Policy::finalStatus(['cancelled', 'cancelled']));
    }

    public function testDefaultRuleIsOneApproverWhoIsNotThePreparer(): void {
        $rule = Policy::effectiveRule(null, null);
        $this->assertSame('default', $rule['scope']);
        $this->assertSame(1, Policy::requiredApprovals($rule, 1));
        $this->assertFalse(Policy::mayApprove($rule, 'alice', 'alice', []));
        $this->assertTrue(Policy::mayApprove($rule, 'bob', 'alice', []));
        $this->assertFalse(Policy::isSatisfied($rule, 'alice', ['alice'], 100));
        $this->assertTrue(Policy::isSatisfied($rule, 'alice', ['bob'], 100));
    }

    public function testConnectionRuleOverridesTheGlobalRule(): void {
        $global = self::rule(2);
        $connection = self::rule(1, null, true);
        $this->assertSame('global', Policy::effectiveRule($global, null)['scope']);
        $this->assertSame(2, Policy::effectiveRule($global, null)['requiredApprovals']);
        $effective = Policy::effectiveRule($global, $connection);
        $this->assertSame('connection', $effective['scope']);
        $this->assertSame(1, $effective['requiredApprovals']);
        $this->assertTrue($effective['preparerMayApprove']);
        $this->assertSame('connection', Policy::effectiveRule(null, $connection)['scope']);
    }

    public function testTwoApproversFromTheThresholdOn(): void {
        $rule = Policy::effectiveRule(self::rule(1, 100_000), null);
        $this->assertSame(1, Policy::requiredApprovals($rule, 99_999));
        $this->assertSame(2, Policy::requiredApprovals($rule, 100_000));
        $this->assertFalse(Policy::isSatisfied($rule, 'alice', ['bob'], 100_000));
        $this->assertTrue(Policy::isSatisfied($rule, 'alice', ['bob', 'carol'], 100_000));
        $this->assertTrue(Policy::isSatisfied($rule, 'alice', ['bob'], 99_999));
    }

    public function testTheSameApproverNeverCountsTwice(): void {
        $rule = Policy::effectiveRule(self::rule(2), null);
        $this->assertFalse(Policy::mayApprove($rule, 'bob', 'alice', ['bob']));
        $this->assertFalse(Policy::isSatisfied($rule, 'alice', ['bob', 'bob'], 1));
    }

    public function testPreparerCountsOnlyWhenTheRuleAllows(): void {
        $strict = Policy::effectiveRule(self::rule(2), null);
        $this->assertFalse(Policy::isSatisfied($strict, 'alice', ['alice', 'bob'], 1));
        $relaxed = Policy::effectiveRule(self::rule(2, null, true), null);
        $this->assertTrue(Policy::mayApprove($relaxed, 'alice', 'alice', []));
        $this->assertTrue(Policy::isSatisfied($relaxed, 'alice', ['alice', 'bob'], 1));
    }

    public function testAnExemptUserApprovesAloneEvenWhatTheyPrepared(): void {
        $rule = Policy::effectiveRule(self::rule(2, 1, false, ['dana']), null);
        $this->assertTrue(Policy::mayApprove($rule, 'dana', 'dana', []));
        $this->assertTrue(Policy::isSatisfied($rule, 'dana', ['dana'], 9_000_000));
        $this->assertTrue(Policy::isSatisfied($rule, 'alice', ['dana'], 9_000_000));
        $this->assertFalse(Policy::mayApprove($rule, 'alice', 'alice', []));
        // The exemption of the global rule does not apply under a connection's own rule.
        $connection = Policy::effectiveRule(self::rule(2, 1, false, ['dana']), self::rule(1));
        $this->assertFalse(Policy::isSatisfied($connection, 'dana', ['dana'], 1));
    }

    public function testRuleValidation(): void {
        $rule = Policy::validRule(1, null, false, ['bob', 'alice', 'bob']);
        $this->assertSame(['alice', 'bob'], $rule['exemptUserIds']);
        foreach ([[0, null, []], [3, null, []], [1, 0, []], [1, null, ['']], [1, null, [5]], [1, null, ["a\nb"]]] as [$required, $from, $exempt]) {
            try {
                Policy::validRule($required, $from, false, $exempt);
                $this->fail('accepted an invalid rule');
            } catch (DomainException $e) {
                $this->assertSame('payment_rule_invalid', $e->getMessage());
            }
        }
    }

    public function testContentHashCoversEveryApprovedFieldAndNotItemOrder(): void {
        $items = [self::item(1, 'LFPA', 1000), self::item(0, 'LFPB', 2500)];
        $hash = Policy::contentHash(7, 3, self::NOW, false, $items);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        $this->assertSame($hash, Policy::contentHash(7, 3, self::NOW, false, array_reverse($items)));
        $changes = [
            'connection' => Policy::contentHash(8, 3, self::NOW, false, $items),
            'account' => Policy::contentHash(7, 4, self::NOW, false, $items),
            'schedule' => Policy::contentHash(7, 3, self::NOW + 60, false, $items),
            'bank scheduling' => Policy::contentHash(7, 3, self::NOW, true, $items),
            'amount' => Policy::contentHash(7, 3, self::NOW, false, [self::item(1, 'LFPA', 1001), $items[1]]),
            'request key' => Policy::contentHash(7, 3, self::NOW, false, [self::item(1, 'LFPC', 1000), $items[1]]),
            'destination' => Policy::contentHash(7, 3, self::NOW, false,
                [['destination' => str_replace('a@example.org', 'b@example.org', $items[0]['destination'])] + $items[0], $items[1]]),
            'payable' => Policy::contentHash(7, 3, self::NOW, false, [['obligation_id' => 9] + $items[0], $items[1]]),
            'order' => Policy::contentHash(7, 3, self::NOW, false, [['position' => 5] + $items[0], $items[1]]),
        ];
        foreach ($changes as $what => $changed) {
            $this->assertNotSame($hash, $changed, $what);
        }
    }

    private static function bank(): \DateTimeZone {
        return new \DateTimeZone('America/Sao_Paulo');
    }

    public function testBankDateFollowsTheBankCalendar(): void {
        // 23:30 UTC is the next day for a bank east of UTC.
        $this->assertSame('2026-12-20', Policy::bankDate(self::NOW + 41400, new \DateTimeZone('Europe/Berlin')));
        $this->assertSame('2026-12-19', Policy::bankDate(self::NOW + 41400, new \DateTimeZone('UTC')));
    }

    public function testSendModeKeepsTimeOfDayUnlessTheBankMayScheduleALaterDay(): void {
        $all = ['pix_key', 'bank_scheduling'];
        $this->assertSame('now', Policy::sendMode(self::NOW, self::NOW, false, [], self::bank()));
        $this->assertSame('now', Policy::sendMode(self::NOW - 1, self::NOW, true, $all, self::bank()));
        $this->assertSame('wait', Policy::sendMode(self::NOW + 86400, self::NOW, false, $all, self::bank()));
        $this->assertSame('wait', Policy::sendMode(self::NOW + 86400, self::NOW, true, ['pix_key'], self::bank()));
        $this->assertSame('bank', Policy::sendMode(self::NOW + 86400, self::NOW, true, $all, self::bank()));
        // Later the same day in Brasília: only LibreFinance can keep the time.
        $this->assertSame('wait', Policy::sendMode(self::NOW + 3600 * 10, self::NOW, true, $all, self::bank()));
        // 23:30 UTC is still 20:30 the same day in Brasília.
        $this->assertSame('2026-12-19', Policy::bankDate(self::NOW + 41400, self::bank()));
        $this->assertSame('2026-12-20', Policy::bankDate(self::NOW + 54000, self::bank()));
    }

    /** @return iterable<string,array{0:string,1:string}> */
    public static function sendFailures(): iterable {
        yield 'not sent' => [E::PAYMENT_NOT_SENT, 'retry'];
        yield 'rate limited' => [E::PAYMENT_RATE_LIMITED, 'stop'];
        yield 'access rejected' => [E::PAYMENT_ACCESS_REJECTED, 'stop'];
        yield 'rejected' => [E::PAYMENT_REJECTED, 'failed'];
        yield 'key not found' => [E::PIX_KEY_NOT_FOUND, 'failed'];
        yield 'unsupported' => [E::PAYMENT_CAPABILITY_UNSUPPORTED, 'failed'];
        yield 'unknown' => [E::PAYMENT_UNKNOWN, 'unknown'];
        yield 'read failure from a send' => [E::PAYMENT_PROVIDER_UNAVAILABLE, 'unknown'];
    }

    #[DataProvider('sendFailures')]
    public function testSendFailureNeverRetriesAnUnknownOutcome(string $code, string $action): void {
        $this->assertSame($action, Policy::sendFailure($code));
    }

    /** @return array<string,mixed> */
    private static function rule(int $required, ?int $from = null, bool $preparer = false, array $exempt = []): array {
        return ['requiredApprovals' => $required, 'twoApprovalsFromCents' => $from, 'preparerMayApprove' => $preparer,
            'exemptUserIds' => $exempt];
    }

    /** @return array<string,mixed> */
    private static function item(int $position, string $key, int $amount): array {
        return ['position' => $position, 'request_key' => $key,
            'destination' => json_encode(['method' => 'pix_key', 'keyType' => 'email', 'key' => 'a@example.org']),
            'amount_cents' => $amount, 'description' => 'Produção', 'payee_tax_id' => null, 'contact_id' => 4,
            'obligation_id' => null, 'invoice_id' => null, 'counter_account_id' => null];
    }
}
