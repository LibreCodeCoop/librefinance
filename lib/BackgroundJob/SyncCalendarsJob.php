<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\BackgroundJob;

use OCA\LibreFinance\Service\CalendarSyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Refreshes the copies of financial dates in people's calendars, oldest first,
 * so they follow the books. Only LibreFinance's own events are written.
 */
final class SyncCalendarsJob extends TimedJob {
    public function __construct(ITimeFactory $time, private CalendarSyncService $sync) {
        parent::__construct($time);
        $this->setInterval(900);
        $this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $this->sync->syncDue();
    }
}
