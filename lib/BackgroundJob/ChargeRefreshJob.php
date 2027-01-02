<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\BackgroundJob;

use OCA\LibreFinance\Domain\Banking\ChargeRefundService;
use OCA\LibreFinance\Domain\Banking\ChargeService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Safety net for bank charges: every 5 minutes asks the bank about up to
 * ChargeService::MAX_SCAN live charges (and paid ones not yet settled), resuming
 * from a durable cursor. A webhook hint usually gets there first; this catches
 * missed or never-sent notifications. Then looks for refunds and disputes of paid
 * charges, each one at most once a day. Does nothing when there is no charge.
 */
final class ChargeRefreshJob extends TimedJob {
    public const INTERVAL = 300;
    public const CURSOR_KEY = 'charge_scan_cursor';

    public function __construct(
        ITimeFactory $time,
        private ChargeService $charges,
        private ChargeRefundService $refunds,
        private IConfig $config,
        private LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(self::INTERVAL);
        $this->setTimeSensitivity(IJob::TIME_SENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $cursor = max(0, (int)$this->config->getAppValue('librefinance', self::CURSOR_KEY, '0'));
        try {
            $result = $this->charges->scan($cursor);
        } catch (\Throwable) {
            $this->logger->warning('LibreFinance charge scan failed', ['app' => 'librefinance']);
            return;
        }
        $this->config->setAppValue('librefinance', self::CURSOR_KEY, (string)$result['nextAfterId']);
        try {
            $this->refunds->checkDue();
        } catch (\Throwable) {
            $this->logger->warning('LibreFinance charge reversal check failed', ['app' => 'librefinance']);
        }
    }
}
