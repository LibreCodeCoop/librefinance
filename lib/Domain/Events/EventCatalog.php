<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Events;

use DomainException;
use OCA\LibreFinance\PublicAPI\Events\FinancialEvent;
use OCA\LibreFinance\PublicAPI\Events\ImportCompletedEvent;
use OCA\LibreFinance\PublicAPI\Events\InvoiceCancelledEvent;
use OCA\LibreFinance\PublicAPI\Events\InvoiceIssuedEvent;
use OCA\LibreFinance\PublicAPI\Events\ItemOverdueEvent;
use OCA\LibreFinance\PublicAPI\Events\PaymentRecordedEvent;
use OCA\LibreFinance\PublicAPI\Events\PaymentReversedEvent;

/** The published events, and which rows of the audit history they come from. */
final class EventCatalog {
    /** @var array<string,class-string<FinancialEvent>> */
    public const EVENTS = [
        'invoice.issued' => InvoiceIssuedEvent::class,
        'invoice.cancelled' => InvoiceCancelledEvent::class,
        'payment.recorded' => PaymentRecordedEvent::class,
        'payment.reversed' => PaymentReversedEvent::class,
        'item.overdue' => ItemOverdueEvent::class,
        'import.completed' => ImportCompletedEvent::class,
    ];

    /** Single records only: imports write other actions, so that they are never announced one by one. */
    private const ACTIONS = [
        'lfi_audit' => [
            'invoice.issued' => 'invoice.issued',
            'invoice.cancelled' => 'invoice.cancelled',
            'invoice.allocation_linked' => 'payment.recorded',
            'invoice.allocation_reversed' => 'payment.reversed',
            'invoice.allocation_unlinked' => 'payment.reversed',
        ],
        // The payment of an invoice also changes its payable or receivable: that row is not a second event.
        'lfob_audit' => [
            'obligation.settled' => 'payment.recorded',
            'obligation.journal_settlement' => 'payment.recorded',
        ],
    ];

    /** @return list<string> Audit actions of a table that have an event */
    public static function actions(string $table): array {
        return array_keys(self::ACTIONS[$table] ?? []);
    }

    public static function ofAction(string $table, string $action): ?string {
        return self::ACTIONS[$table][$action] ?? null;
    }

    /**
     * When each event was turned on. An event that stays on keeps its time.
     *
     * @param array<mixed> $wanted
     * @param array<string,int> $current
     * @return array<string,int>
     */
    public static function turnOn(array $wanted, array $current, int $now): array {
        $events = [];
        foreach ($wanted as $type) {
            if (!is_string($type) || !isset(self::EVENTS[$type])) {
                throw new DomainException('invalid_financial_event');
            }
            $events[$type] = $current[$type] ?? $now;
        }
        return $events;
    }
}
