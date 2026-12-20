<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult;

/**
 * Pure rules of payment batches (lotes de pagamento): the batch and item state
 * machines, the approval rule resolution and the content hash that approvals
 * are bound to. No database, session or provider here.
 *
 * Batch: draft -> pending_approval -> approved -> executing -> completed |
 * completed_with_failures | cancelled. Any change of a pending or approved
 * batch takes it back to draft; approvals belong to one submission and one
 * content hash, so they never carry over.
 *
 * Item: pending -> sent (recorded BEFORE the bank call) -> processing |
 * awaiting_bank_signature | paid | failed | cancelled. `unknown` means the send
 * may have reached the bank: it is only resolved by asking the bank
 * (paymentStatus), never by sending again blindly.
 */
final class PaymentBatchPolicy {
    public const DRAFT = 'draft';
    public const PENDING_APPROVAL = 'pending_approval';
    public const APPROVED = 'approved';
    public const EXECUTING = 'executing';
    public const COMPLETED = 'completed';
    public const COMPLETED_WITH_FAILURES = 'completed_with_failures';
    public const CANCELLED = 'cancelled';
    public const BATCH_STATUSES = [self::DRAFT, self::PENDING_APPROVAL, self::APPROVED, self::EXECUTING,
        self::COMPLETED, self::COMPLETED_WITH_FAILURES, self::CANCELLED];
    /** States whose content may still change (back to draft); nothing was sent yet. */
    public const EDITABLE = [self::DRAFT, self::PENDING_APPROVAL, self::APPROVED];

    public const ITEM_PENDING = 'pending';
    public const ITEM_UNKNOWN = 'unknown';
    public const ITEM_STATUSES = [self::ITEM_PENDING, OutboundPaymentResult::SENT, OutboundPaymentResult::PROCESSING,
        OutboundPaymentResult::AWAITING_BANK_SIGNATURE, OutboundPaymentResult::PAID, OutboundPaymentResult::FAILED,
        OutboundPaymentResult::CANCELLED, self::ITEM_UNKNOWN];
    /** Item states that are only resolved by asking the bank. */
    public const ITEM_POLLED = [OutboundPaymentResult::SENT, OutboundPaymentResult::PROCESSING,
        OutboundPaymentResult::AWAITING_BANK_SIGNATURE, self::ITEM_UNKNOWN];
    public const ITEM_FINAL = [OutboundPaymentResult::PAID, OutboundPaymentResult::FAILED, OutboundPaymentResult::CANCELLED];

    public const MAX_ITEMS = 1000;
    /** Settlement dates and bank scheduling dates are calendar days here. */
    public const BANK_TIMEZONE = 'America/Sao_Paulo';
    /** A send that never reached the bank is retried with the same key at most this many times. */
    public const MAX_ATTEMPTS = 10;

    /** @var array<string,list<string>> */
    private const TRANSITIONS = [
        self::DRAFT => [self::PENDING_APPROVAL, self::CANCELLED],
        self::PENDING_APPROVAL => [self::DRAFT, self::APPROVED, self::CANCELLED],
        // Back to pending_approval when an approver lost the right to approve before execution.
        self::APPROVED => [self::DRAFT, self::PENDING_APPROVAL, self::EXECUTING, self::CANCELLED],
        self::EXECUTING => [self::COMPLETED, self::COMPLETED_WITH_FAILURES, self::CANCELLED],
        self::COMPLETED => [],
        self::COMPLETED_WITH_FAILURES => [],
        self::CANCELLED => [],
    ];

    public static function canTransition(string $from, string $to): bool {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function requireTransition(string $from, string $to): void {
        if (!self::canTransition($from, $to)) {
            throw new DomainException('payment_batch_state_conflict');
        }
    }

    /**
     * Final batch state once every item is final: all paid = completed; nothing
     * paid and every item cancelled = cancelled; otherwise completed_with_failures.
     * Null while an item is not final.
     * @param list<string> $itemStatuses
     */
    public static function finalStatus(array $itemStatuses): ?string {
        foreach ($itemStatuses as $status) {
            if (!in_array($status, self::ITEM_FINAL, true)) {
                return null;
            }
        }
        $counts = array_count_values($itemStatuses);
        $paid = $counts[OutboundPaymentResult::PAID] ?? 0;
        if ($paid === count($itemStatuses)) {
            return self::COMPLETED;
        }
        if ($paid === 0 && ($counts[OutboundPaymentResult::CANCELLED] ?? 0) === count($itemStatuses)) {
            return self::CANCELLED;
        }
        return self::COMPLETED_WITH_FAILURES;
    }

    /**
     * The rule that applies to a batch: the bank connection's override when it
     * exists, else the workspace's global rule, else the default (one approver
     * who is not the preparer).
     * @param array<string,mixed>|null $global
     * @param array<string,mixed>|null $connection
     * @return array{requiredApprovals:int,twoApprovalsFromCents:?int,preparerMayApprove:bool,exemptUserIds:list<string>,scope:string}
     */
    public static function effectiveRule(?array $global, ?array $connection): array {
        $rule = $connection ?? $global;
        if ($rule === null) {
            return ['requiredApprovals' => 1, 'twoApprovalsFromCents' => null, 'preparerMayApprove' => false,
                'exemptUserIds' => [], 'scope' => 'default'];
        }
        return ['requiredApprovals' => (int)$rule['requiredApprovals'],
            'twoApprovalsFromCents' => $rule['twoApprovalsFromCents'] === null ? null : (int)$rule['twoApprovalsFromCents'],
            'preparerMayApprove' => (bool)$rule['preparerMayApprove'],
            'exemptUserIds' => array_values(array_map('strval', $rule['exemptUserIds'])),
            'scope' => $connection !== null ? 'connection' : 'global'];
    }

    /**
     * Validated rule values.
     * @param list<mixed> $exemptUserIds
     * @return array{requiredApprovals:int,twoApprovalsFromCents:?int,preparerMayApprove:bool,exemptUserIds:list<string>}
     */
    public static function validRule(int $requiredApprovals, ?int $twoApprovalsFromCents, bool $preparerMayApprove,
        array $exemptUserIds): array {
        if (!in_array($requiredApprovals, [1, 2], true)
            || ($twoApprovalsFromCents !== null && ($twoApprovalsFromCents < 1 || $twoApprovalsFromCents > 9_000_000_000_000))
            || count($exemptUserIds) > 50) {
            throw new DomainException('payment_rule_invalid');
        }
        $ids = [];
        foreach ($exemptUserIds as $uid) {
            if (!is_string($uid) || $uid === '' || strlen($uid) > 64 || preg_match('/[\x00-\x1F\x7F]/', $uid)) {
                throw new DomainException('payment_rule_invalid');
            }
            $ids[$uid] = true;
        }
        $ids = array_keys($ids);
        sort($ids, SORT_STRING);
        return ['requiredApprovals' => $requiredApprovals, 'twoApprovalsFromCents' => $twoApprovalsFromCents,
            'preparerMayApprove' => $preparerMayApprove, 'exemptUserIds' => array_map('strval', $ids)];
    }

    /** Approvals a batch of this total needs under the rule (1 or 2). */
    public static function requiredApprovals(array $rule, int $totalCents): int {
        $required = (int)$rule['requiredApprovals'];
        if ($rule['twoApprovalsFromCents'] !== null && $totalCents >= (int)$rule['twoApprovalsFromCents']) {
            $required = 2;
        }
        return max(1, min(2, $required));
    }

    public static function isExempt(array $rule, string $uid): bool {
        return in_array($uid, $rule['exemptUserIds'], true);
    }

    /**
     * Whether $uid may add an approval: never twice, and the preparer only when
     * the rule lets the preparer approve or the preparer is exempt.
     * @param list<string> $approvers users who already approved this submission
     */
    public static function mayApprove(array $rule, string $uid, string $preparedBy, array $approvers): bool {
        if (in_array($uid, $approvers, true)) {
            return false;
        }
        return $uid !== $preparedBy || $rule['preparerMayApprove'] || self::isExempt($rule, $uid);
    }

    /**
     * Whether the approvals satisfy the rule: an exempt approver approves alone;
     * otherwise as many distinct approvers as required, the preparer counting
     * only when the rule lets the preparer approve.
     * @param list<string> $approvers
     */
    public static function isSatisfied(array $rule, string $preparedBy, array $approvers, int $totalCents): bool {
        $counted = [];
        foreach (array_unique($approvers) as $uid) {
            if (self::isExempt($rule, $uid)) {
                return true;
            }
            if ($uid !== $preparedBy || $rule['preparerMayApprove']) {
                $counted[] = $uid;
            }
        }
        return count($counted) >= self::requiredApprovals($rule, $totalCents);
    }

    /**
     * SHA-256 over everything an approval approves: the source account and
     * connection, when (and whether the bank may schedule it), and each item's
     * request key, destination, amount, description, payee and payable link,
     * in item order. Any change gives another hash.
     * @param list<array<string,mixed>> $items rows of lf_payment_batch_items
     */
    public static function contentHash(int $connectionId, int $bankAccountId, int $scheduledAt, bool $bankScheduling,
        array $items): string {
        usort($items, static fn (array $a, array $b): int => (int)$a['position'] <=> (int)$b['position']);
        $canonical = ['connectionId' => $connectionId, 'bankAccountId' => $bankAccountId,
            'scheduledAt' => $scheduledAt, 'bankScheduling' => $bankScheduling, 'items' => []];
        foreach ($items as $item) {
            $canonical['items'][] = [
                'position' => (int)$item['position'],
                'requestKey' => (string)$item['request_key'],
                'destination' => json_decode((string)$item['destination'], true, 4, JSON_THROW_ON_ERROR),
                'amountCents' => (int)$item['amount_cents'],
                'description' => (string)($item['description'] ?? ''),
                'payeeTaxId' => $item['payee_tax_id'] === null ? null : (string)$item['payee_tax_id'],
                'contactId' => $item['contact_id'] === null ? null : (int)$item['contact_id'],
                'obligationId' => $item['obligation_id'] === null ? null : (int)$item['obligation_id'],
                'invoiceId' => $item['invoice_id'] === null ? null : (int)$item['invoice_id'],
                'counterAccountId' => $item['counter_account_id'] === null ? null : (int)$item['counter_account_id'],
            ];
        }
        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * When an approved batch may be sent:
     *  - now: its scheduled moment has come (LibreFinance-held scheduling, the default);
     *  - bank: the preparer allowed bank scheduling, the provider offers it and
     *    the scheduled moment falls on a LATER calendar day in the bank's
     *    timezone: the items go now with that date (bank scheduling is by date,
     *    the time of day is not kept);
     *  - wait: otherwise.
     * @param list<string> $capabilities
     * @return 'now'|'bank'|'wait'
     */
    public static function sendMode(int $scheduledAt, int $now, bool $bankScheduling, array $capabilities): string {
        if ($scheduledAt <= $now) {
            return 'now';
        }
        if (!$bankScheduling || !in_array(OutboundPayment::CAPABILITY_BANK_SCHEDULING, $capabilities, true)) {
            return 'wait';
        }
        return self::bankDate($scheduledAt) > self::bankDate($now) ? 'bank' : 'wait';
    }

    /** Calendar date (Y-m-d) of a moment in the bank's timezone. */
    public static function bankDate(int $timestamp): string {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone(self::BANK_TIMEZONE))->format('Y-m-d');
    }

    /**
     * What a failed send means for the item:
     *  - retry: nothing reached the bank; back to pending, same request key;
     *  - stop: the bank asked to slow down or refused access; back to pending
     *    and no further item is sent in this run;
     *  - failed: the bank refused it; nothing moved;
     *  - unknown: it may have reached the bank; only paymentStatus() resolves it.
     * @return 'retry'|'stop'|'failed'|'unknown'
     */
    public static function sendFailure(string $code): string {
        return match ($code) {
            OutboundPaymentException::PAYMENT_NOT_SENT => 'retry',
            OutboundPaymentException::PAYMENT_RATE_LIMITED, OutboundPaymentException::PAYMENT_ACCESS_REJECTED => 'stop',
            OutboundPaymentException::PAYMENT_REJECTED, OutboundPaymentException::PIX_KEY_NOT_FOUND,
            OutboundPaymentException::PAYMENT_CAPABILITY_UNSUPPORTED => 'failed',
            default => 'unknown',
        };
    }
}
