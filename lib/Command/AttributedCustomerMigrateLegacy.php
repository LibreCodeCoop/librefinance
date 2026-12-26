<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Command;

use OCA\LibreFinance\Service\LegacyAttributedCustomerMigration;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Moves the legacy customer tax id and sector custom fields of bills, sales invoices and movements to
 * the native attributed customer. Dry run unless --apply; prints counts, ids, numbers and the legacy
 * value only.
 */
final class AttributedCustomerMigrateLegacy extends Command {
    public function __construct(private LegacyAttributedCustomerMigration $migration) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('librefinance:attributed-customer:migrate-legacy')
            ->setDescription('Move the legacy customer tax id and sector custom fields to the attributed customer (dry run unless --apply)')
            ->addArgument('spaceId', InputArgument::REQUIRED, 'Workspace id')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write the changes, in one transaction')
            ->addOption('delete-fields', null, InputOption::VALUE_NONE,
                'With --apply, delete the two legacy field definitions and their values when nothing is left unresolved')
            ->addOption('force', null, InputOption::VALUE_NONE,
                'With --delete-fields, delete them even when rows are left unresolved or in conflict');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $raw = (string)$input->getArgument('spaceId');
        if (preg_match('/\A[1-9][0-9]{0,9}\z/D', $raw) !== 1 || (int)$raw > 2147483647) {
            $output->writeln('invalid space');
            return self::INVALID;
        }
        $apply = (bool)$input->getOption('apply');
        $delete = (bool)$input->getOption('delete-fields');
        if ($delete && !$apply) {
            $output->writeln('--delete-fields needs --apply');
            return self::INVALID;
        }
        $result = $this->migration->run((int)$raw, $apply, $delete, (bool)$input->getOption('force'));
        $output->writeln($apply ? 'applied' : 'dry run (nothing written; use --apply)');
        foreach ($result['counts'] as $kind => $c) {
            $output->writeln(sprintf('%s: %s=%d already=%d own_contact=%d unresolved=%d conflicts=%d', $kind,
                $apply ? 'migrated' : 'to_migrate', $c['migrated'], $c['already'], $c['own_contact'], $c['unresolved'],
                $c['conflicts']));
        }
        foreach ($result['unresolved'] as $row) {
            $output->writeln(sprintf('unresolved kind=%s id=%d number=%s value=%s reason=%s', $row['kind'], $row['id'],
                $row['number'], $row['value'], $row['reason']));
        }
        foreach ($result['conflicts'] as $row) {
            $output->writeln(sprintf('conflict kind=%s id=%d number=%s value=%s current=%s resolved=%d', $row['kind'],
                $row['id'], $row['number'], $row['value'], $row['current'] === null ? '-' : (string)$row['current'],
                $row['resolved']));
        }
        if ($delete) {
            $output->writeln($result['fieldsDeleted'] ? 'legacy fields deleted'
                : 'legacy fields kept' . ($result['fieldsKept'] !== null ? ' (' . $result['fieldsKept'] . ')' : ''));
        }
        return self::SUCCESS;
    }
}
