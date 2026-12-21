<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\BackgroundJob;

use OCA\LibreFinance\Domain\Invoicing\RecurringInvoiceTemplateService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Creates DRAFT invoices and bills for approved recurring templates whose issue
 * date has arrived. Bounded batches, a durable per-occurrence claim and the
 * unique (template, occurrence) key make repeated, overlapping or late runs
 * safe. It never issues, posts, allocates or pays.
 */
final class GenerateRecurringCommercialDocumentsJob extends TimedJob {
    private const BATCH = 50;
    private const MAX_BATCHES = 10;

    public function __construct(
        ITimeFactory $time,
        private RecurringInvoiceTemplateService $templates,
        private LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(900);
        $this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        // Empty date: every workspace runs on its own business date (BusinessClock).
        $today = '';
        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $result = $this->templates->generateDue($today, self::BATCH);
            if ($result['processed'] > 0) {
                $this->logger->info('LibreFinance commercial recurrence batch', ['app' => 'librefinance'] + $result);
            }
            if ($result['processed'] < self::BATCH) {
                return;
            }
        }
    }
}
