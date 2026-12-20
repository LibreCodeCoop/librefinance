<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Command;

use OCA\LibreFinance\Domain\Banking\ProviderDuplicateRepair;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lists (or, with --apply, folds) bank provider lines that duplicate a statement line
 * imported another way on the same account. Dry run by default; prints ids, dates and amounts only.
 */
final class BankFoldDuplicates extends Command {
    public function __construct(private ProviderDuplicateRepair $repair) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('librefinance:bank:fold-duplicates')
            ->setDescription('Fold bank provider lines that duplicate imported statement lines (dry run unless --apply)')
            ->addArgument('space', InputArgument::REQUIRED, 'Workspace id')
            ->addArgument('account', InputArgument::REQUIRED, 'Bank account id')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write the changes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $rawSpace = (string)$input->getArgument('space');
        $rawAccount = (string)$input->getArgument('account');
        if (preg_match('/\A[1-9][0-9]{0,9}\z/D', $rawSpace) !== 1 || preg_match('/\A[1-9][0-9]{0,9}\z/D', $rawAccount) !== 1) {
            $output->writeln('invalid space or account');
            return self::INVALID;
        }
        $space = (int)$rawSpace;
        $account = (int)$rawAccount;
        if ($space > 2147483647 || $account > 2147483647) {
            $output->writeln('invalid space or account');
            return self::INVALID;
        }
        $apply = (bool)$input->getOption('apply');
        $pairs = $this->repair->run($space, $account, $apply);
        foreach ($pairs as $p) {
            $output->writeln(sprintf('line=%d date=%s amount=%d adopts=%d', $p['line'], $p['date'], $p['amountMinor'], $p['adopts']));
        }
        $output->writeln(sprintf('%s %d', $apply ? 'folded' : 'would fold', count($pairs)));
        return self::SUCCESS;
    }
}
