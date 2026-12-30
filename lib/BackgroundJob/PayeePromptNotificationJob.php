<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\BackgroundJob;

use OCA\LibreFinance\Service\PayeePromptService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Tells portal members whose workspace asks for their payment details, through a Nextcloud notification, so
 * that members who do not open LibreFinance learn about it too. Once per prompt cycle (PayeePromptService
 * keeps the cycle per account); every six hours, not time sensitive. Only counters are logged.
 */
final class PayeePromptNotificationJob extends TimedJob {
    public const INTERVAL = 21600;

    public function __construct(
        ITimeFactory $time,
        private PayeePromptService $prompts,
        private LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(self::INTERVAL);
        $this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        try {
            $result = $this->prompts->notifyDue();
        } catch (\Throwable) {
            $this->logger->warning('LibreFinance payment details notifications failed', ['app' => 'librefinance']);
            return;
        }
        if ($result['notified'] > 0 || $result['cleared'] > 0) {
            $this->logger->info('LibreFinance payment details notifications', ['app' => 'librefinance',
                'notified' => $result['notified'], 'cleared' => $result['cleared']]);
        }
    }
}
