<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\BackgroundJob;

use OCA\LibreFinance\Domain\Banking\BankSynchronizationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Scheduled catch-up of bank statement staging. It only delegates to
 * BankSynchronizationService::catchUp(), which calls the existing run() (fenced
 * lease, durable checkpoint, pending evidence) as the reserved service actor:
 * no user session, no impersonation and no credential. Only explicitly opted-in
 * connections (auto_sync) are scanned, in a bounded, deterministic id-ascending
 * keyset order across workspaces; the cursor is durable (app value) and wraps,
 * so every eligible connection is eventually reached. Per execution at most
 * CATCHUP_CONNECTIONS connections and CATCHUP_WINDOWS windows each are
 * processed. A caught-up connection also re-reads its recent window (previous and
 * current UTC day, see BankSynchronizationService::refreshRecent()) so new bank
 * movements usually appear within one interval (more connections than one pass
 * handles, or a delayed system cron, add passes). Only codes and counters are logged. It
 * never posts, matches or pays.
 */
final class BankSynchronizationJob extends TimedJob {
    public const INTERVAL = BankSynchronizationService::SCHEDULE_INTERVAL;
    /** Optional administrator override (app value, seconds); see BankSynchronizationService::scheduleInterval(). */
    public const INTERVAL_KEY = 'bank_sync_interval';
    public const CURSOR_KEY = 'bank_sync_scan_cursor';

    public function __construct(
        ITimeFactory $time,
        private BankSynchronizationService $synchronization,
        private IConfig $config,
        private LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(BankSynchronizationService::scheduleInterval($this->config->getAppValue('librefinance', self::INTERVAL_KEY, '')));
        $this->setTimeSensitivity(IJob::TIME_SENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $cursor = max(0, (int)$this->config->getAppValue('librefinance', self::CURSOR_KEY, '0'));
        try {
            $result = $this->synchronization->catchUp($cursor);
        } catch (\Throwable) {
            $this->logger->warning('LibreFinance bank sync scan failed', ['app' => 'librefinance']);
            return;
        }
        $this->config->setAppValue('librefinance', self::CURSOR_KEY, (string)$result['nextAfterId']);
        if ($result['connections'] > 0) {
            $this->logger->info('LibreFinance bank sync batch', ['app' => 'librefinance',
                'connections' => $result['connections'], 'windows' => $result['windows'],
                'created' => $result['created'], 'failed' => $result['failed'],
                'skipped' => $result['skipped'], 'codes' => array_values(array_unique($result['codes']))]);
        }
    }
}
