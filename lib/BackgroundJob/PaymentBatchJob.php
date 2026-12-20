<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\BackgroundJob;

use OCA\LibreFinance\Domain\Banking\PaymentBatchExecutor;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Sends approved payment batches whose scheduled moment came and follows the
 * ones still executing. It only delegates to PaymentBatchExecutor::runDue(),
 * which takes a per-batch lease, so overlapping cron runs never send the same
 * batch. Asked every minute; the real precision is the system cron's interval
 * (often 5 minutes). Only counters and codes are logged.
 */
final class PaymentBatchJob extends TimedJob {
    public const INTERVAL = 60;

    public function __construct(
        ITimeFactory $time,
        private PaymentBatchExecutor $executor,
        private LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(self::INTERVAL);
        $this->setTimeSensitivity(IJob::TIME_SENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        try {
            $result = $this->executor->runDue();
        } catch (\Throwable) {
            $this->logger->warning('LibreFinance payment batch run failed', ['app' => 'librefinance']);
            return;
        }
        if ($result['batches'] > 0) {
            $this->logger->info('LibreFinance payment batches', ['app' => 'librefinance',
                'batches' => $result['batches'], 'sent' => $result['sent'], 'codes' => $result['codes']]);
        }
    }
}
