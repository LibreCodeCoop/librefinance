<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\BackgroundJob;

use OCA\LibreFinance\Service\DueReminderService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Sends the due date reminders people turned on and removes those already
 * settled. Bounded per run, so many workspaces never hold up other jobs.
 */
final class DueRemindersJob extends TimedJob {
    public function __construct(ITimeFactory $time, private DueReminderService $reminders) {
        parent::__construct($time);
        $this->setInterval(900);
        // Not left for the nightly maintenance window: a reminder has its day.
        $this->setTimeSensitivity(IJob::TIME_SENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $this->reminders->run();
    }
}
