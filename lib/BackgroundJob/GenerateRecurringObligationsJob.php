<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\BackgroundJob;

use OCA\LibreFinance\Domain\Obligations\ObligationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Creates the standalone obligations of approved recurrence occurrences whose
 * issue date has arrived. Bounded batches, durable per-occurrence progress and
 * the unique occurrence key make repeated, overlapping or late runs safe. It
 * never settles, posts or instructs a bank.
 */
final class GenerateRecurringObligationsJob extends TimedJob {
    private const BATCH = 50;
    private const MAX_BATCHES = 10;

    public function __construct(
        ITimeFactory $time,
        private ObligationService $obligations,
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
            $result = $this->obligations->generateDue($today, self::BATCH);
            if ($result['processed'] > 0) {
                $this->logger->info('LibreFinance recurrence batch', ['app' => 'librefinance'] + $result);
            }
            // A short batch means nothing else is due; the next interval resumes the rest.
            if ($result['processed'] < self::BATCH) {
                return;
            }
        }
    }
}
