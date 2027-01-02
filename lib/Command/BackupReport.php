<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Command;

use DomainException;
use OCA\LibreFinance\Service\BackupReportService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * How a backup tool tells LibreFinance what happened (docs/BACKUP.md): one
 * command at the end of the backup script. It stores the kind, the result, the
 * time and the name of the tool, and nothing else.
 */
final class BackupReport extends Command {
    public function __construct(private BackupReportService $reports) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('librefinance:backup:report')
            ->setDescription('Report the result of a backup or of a restore test made by an external tool')
            ->addArgument('kind', InputArgument::REQUIRED, implode(' or ', BackupReportService::KINDS))
            ->addArgument('result', InputArgument::REQUIRED, implode(', ', BackupReportService::RESULTS))
            ->addOption('tool', null, InputOption::VALUE_REQUIRED, 'Name and version of the tool, without paths or addresses')
            ->addOption('at', null, InputOption::VALUE_REQUIRED, 'When it finished, as a Unix timestamp (default: now)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $at = $input->getOption('at');
        try {
            if ($at !== null && preg_match('/^[0-9]{1,12}$/D', (string)$at) !== 1) {
                throw new DomainException('invalid_backup_report_time');
            }
            $report = $this->reports->report((string)$input->getArgument('kind'), (string)$input->getArgument('result'),
                (string)$input->getOption('tool'), $at === null ? null : (int)$at);
        } catch (DomainException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return self::FAILURE;
        }
        $output->writeln(sprintf('%s: %s at %s', $input->getArgument('kind'), $report['result'], gmdate('Y-m-d\TH:i:s\Z', $report['at'])));
        return self::SUCCESS;
    }
}
