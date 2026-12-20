<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Command;

use OCA\LibreFinance\Domain\Banking\PixLiveService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Same pass as the Pix timed job: reads the Pix API of every auto-sync connection that supports it and
 * records new received Pix as provisional. For a server whose system cron runs less often than every
 * minute, schedule this command every minute. Prints counters and failure codes only.
 */
final class PixPoll extends Command {
    public function __construct(private PixLiveService $pix) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('librefinance:bank:pix-poll')
            ->setDescription('Read received Pix of auto-sync bank connections now (provisional until the statement shows them)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $result = $this->pix->pollAll();
        $output->writeln(sprintf('connections=%d created=%d linked=%d failed=%d%s', $result['connections'],
            $result['created'], $result['linked'], $result['failed'],
            $result['codes'] === [] ? '' : ' codes=' . implode(',', $result['codes'])));
        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
