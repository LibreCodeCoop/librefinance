<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\BackgroundJob;

use OCA\LibreFinance\Domain\Mail\InvoiceMailService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Sends the reminders of workspaces whose rules a manager approved. Added to the job list with the first approval;
 * without an approved workspace it does nothing.
 */
final class SendRemindersJob extends TimedJob {
    public function __construct(ITimeFactory $time, private InvoiceMailService $mails) {
        parent::__construct($time);
        $this->setInterval(3600);
        $this->setTimeSensitivity(IJob::TIME_SENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $this->mails->sendDue();
    }
}
