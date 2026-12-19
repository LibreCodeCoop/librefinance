<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\BackgroundJob;

use OCA\LibreFinance\Domain\Banking\PixLiveService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Reads the Pix API of every auto-sync connection whose provider speaks Pix and
 * records new received Pix as provisional information (PixLiveService). It runs
 * at each system cron pass (at most once a minute); for a one-minute delay the
 * system cron must run every minute, or `occ librefinance:bank:pix-poll` can be
 * scheduled. Session-free; only codes and counters are logged. It never posts,
 * matches journals or pays.
 */
final class PixLiveJob extends TimedJob {
    public function __construct(ITimeFactory $time, private PixLiveService $pix, private LoggerInterface $logger) {
        parent::__construct($time);
        $this->setInterval(60);
        $this->setTimeSensitivity(IJob::TIME_SENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        try {
            $result = $this->pix->pollAll();
        } catch (\Throwable) {
            $this->logger->warning('LibreFinance Pix poll failed', ['app' => 'librefinance']);
            return;
        }
        if ($result['created'] > 0 || $result['linked'] > 0 || $result['failed'] > 0) {
            $this->logger->info('LibreFinance Pix poll', ['app' => 'librefinance'] + $result);
        }
    }
}
