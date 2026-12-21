<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\RecurringInvoiceTemplateService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecurringInvoiceTemplateServiceTest extends TestCase {
    /** @return array<string,mixed> */
    private static function spec(array $override = []): array {
        return $override + ['kind' => 'invoice', 'contactId' => 1, 'country' => 'BR', 'region' => null,
            'lines' => [['description' => 'Fee', 'quantity' => 1, 'unitPriceMinor' => 1000]],
            'startOn' => '2027-01-31', 'count' => 4, 'stepMonths' => 1, 'endOfMonth' => 'clamp', 'dueDays' => 10];
    }

    /** @return list<string> */
    private static function issueDates(array $spec): array {
        return array_map(static fn(array $s): string => $s['issueOn'],
            RecurringInvoiceTemplateService::schedule(RecurringInvoiceTemplateService::normalize($spec)));
    }

    public function testFirstOccurrenceIsTheStartDateAndMonthEndClampsWithoutDrift(): void {
        self::assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], self::issueDates(self::spec()));
    }

    public function testLeapYearClampUsesTheTwentyNinth(): void {
        self::assertSame(['2028-01-31', '2028-02-29', '2028-03-31'],
            self::issueDates(self::spec(['startOn' => '2028-01-31', 'count' => 3])));
        self::assertSame(['2024-02-29', '2025-02-28', '2026-02-28', '2027-02-28', '2028-02-29'],
            self::issueDates(self::spec(['startOn' => '2024-02-29', 'count' => 5, 'stepMonths' => 12])));
    }

    public function testRejectModeRefusesAMissingDayBeforeAnyPreview(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('recurrence_day_unavailable');
        RecurringInvoiceTemplateService::normalize(self::spec(['endOfMonth' => 'reject']));
    }

    public function testSingleOccurrenceNeedsNoRecurrenceStep(): void {
        self::assertSame(['2027-01-31'], self::issueDates(self::spec(['count' => 1])));
    }

    public function testDueDateIsIssueDatePlusDueDays(): void {
        $schedule = RecurringInvoiceTemplateService::schedule(
            RecurringInvoiceTemplateService::normalize(self::spec(['startOn' => '2028-02-20', 'count' => 1, 'dueDays' => 10])));
        self::assertSame('2028-03-01', $schedule[0]['dueOn']);
    }

    public function testScheduleIsDeterministicSoRetriesKeepTheSameOccurrenceIdentity(): void {
        self::assertSame(self::issueDates(self::spec()), self::issueDates(self::spec()));
    }

    public function testANormalizedSpecificationNormalizesToTheSameRule(): void {
        $spec = RecurringInvoiceTemplateService::normalize(self::spec(['count' => 0, 'frequency' => 'weekly',
            'limitBy' => 'until', 'untilOn' => '2027-02-14', 'leadDays' => 2, 'autoIssue' => true]));
        $again = RecurringInvoiceTemplateService::normalize($spec);
        self::assertSame($spec['rule']->describe(), $again['rule']->describe());
        self::assertTrue($again['autoIssue']);
        self::assertSame(['2027-01-31', '2027-02-07', '2027-02-14'], array_column(
            RecurringInvoiceTemplateService::schedule($again), 'issueOn'));
        self::assertSame('2027-01-29', RecurringInvoiceTemplateService::schedule($again)[0]['generateOn']);
    }

    #[DataProvider('invalid')]
    public function testInvalidInputIsRejectedWithAStableCode(array $override, string $code): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($code);
        RecurringInvoiceTemplateService::normalize(self::spec($override));
    }

    public static function invalid(): array {
        return [
            'kind' => [['kind' => 'refund'], 'invalid_invoice_kind'],
            'count zero' => [['count' => 0], 'invalid_recurrence'],
            'count above cap' => [['count' => 25], 'invalid_recurrence'],
            'step' => [['stepMonths' => 13], 'invalid_recurrence'],
            'month end rule' => [['endOfMonth' => 'skip'], 'invalid_recurrence'],
            'date' => [['startOn' => '2027-02-30'], 'invalid_date'],
            'due days' => [['dueDays' => 366], 'invalid_invoice_period'],
            'prefix' => [['numberPrefix' => 'a b'], 'invalid_invoice_number'],
        ];
    }
}
