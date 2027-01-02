<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Events;

use DomainException;
use OCA\LibreFinance\Domain\Events\EventCatalog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EventCatalog::class)]
final class EventCatalogTest extends TestCase {
    public function testPaymentsAreAnnouncedOnceAndImportsNeverOneByOne(): void {
        self::assertSame('payment.recorded', EventCatalog::ofAction('lfi_audit', 'invoice.allocation_linked'));
        self::assertNull(EventCatalog::ofAction('lfob_audit', 'obligation.invoice_allocation'));
        foreach (['invoice.historical_invoice_imported', 'invoice.historical_bill_imported', 'invoice.historical_payments_recorded'] as $action) {
            self::assertNull(EventCatalog::ofAction('lfi_audit', $action));
        }
        foreach (['lfi_audit', 'lfob_audit'] as $table) {
            foreach (EventCatalog::actions($table) as $action) {
                self::assertArrayHasKey((string)EventCatalog::ofAction($table, $action), EventCatalog::EVENTS);
            }
        }
    }

    public function testAnEventThatStaysOnKeepsItsStart(): void {
        self::assertSame(['invoice.issued' => 100, 'item.overdue' => 500],
            EventCatalog::turnOn(['invoice.issued', 'item.overdue'], ['invoice.issued' => 100, 'payment.recorded' => 100], 500));
        self::assertSame([], EventCatalog::turnOn([], ['invoice.issued' => 100], 500));
    }

    public function testUnknownEventIsRefused(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_financial_event');
        EventCatalog::turnOn(['invoice.deleted'], [], 1);
    }
}
