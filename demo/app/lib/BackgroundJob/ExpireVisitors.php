<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceDemo\BackgroundJob;

use OCA\LibreFinanceDemo\Service\VisitorService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

final class ExpireVisitors extends TimedJob {
    public function __construct(ITimeFactory $time, private VisitorService $visitors) {
        parent::__construct($time);
        $this->setInterval(300);
    }

    protected function run($argument): void {
        $this->visitors->expire();
    }
}
