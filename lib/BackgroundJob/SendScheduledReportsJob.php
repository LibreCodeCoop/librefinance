<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\BackgroundJob;

use OCA\LibreFinance\Service\ReportScheduleService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Delivers the scheduled reports whose period has ended. */
final class SendScheduledReportsJob extends TimedJob {
    public function __construct(ITimeFactory $time, private ReportScheduleService $schedules) {
        parent::__construct($time);
        $this->setInterval(900);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $this->schedules->runDue();
    }
}
