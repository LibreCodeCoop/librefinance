<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Command;

use DomainException;
use OCA\LibreFinance\Domain\Banking\PaymentBatchService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Show or set the approval rule of payment batches of a workspace: the global
 * rule (no --connection) or a bank connection's override. The same validation
 * as the API applies (exempt users must be workspace members); the change is
 * attributed to "occ". Without --required the rules are only shown.
 */
final class PaymentApprovalRule extends Command {
    public function __construct(private PaymentBatchService $batches) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('librefinance:payments:approval-rule')
            ->setDescription('Show or set who must approve payment batches of a workspace')
            ->addArgument('spaceId', InputArgument::REQUIRED, 'Workspace identifier')
            ->addOption('connection', null, InputOption::VALUE_REQUIRED, 'Bank connection identifier (override); omit for the global rule', '0')
            ->addOption('required', null, InputOption::VALUE_REQUIRED, 'Approvers needed: 1 or 2')
            ->addOption('two-approvals-from', null, InputOption::VALUE_REQUIRED, 'Batches with at least this total (cents) need 2 approvers')
            ->addOption('preparer-may-approve', null, InputOption::VALUE_NONE, 'The preparer\'s own approval counts')
            ->addOption('exempt', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Member whose single approval approves a batch, also one they prepared (repeatable)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $spaceId = (int)$input->getArgument('spaceId');
        $connection = (string)$input->getOption('connection');
        if ($spaceId < 1 || !ctype_digit($connection)) {
            $output->writeln('<error>Invalid workspace or connection.</error>');
            return self::INVALID;
        }
        $required = $input->getOption('required');
        try {
            if ($required !== null) {
                $from = $input->getOption('two-approvals-from');
                if (!ctype_digit((string)$required) || ($from !== null && !ctype_digit((string)$from))) {
                    $output->writeln('<error>--required and --two-approvals-from take whole numbers.</error>');
                    return self::INVALID;
                }
                $this->batches->setRuleAsAdministrator($spaceId, (int)$connection, (int)$required,
                    $from === null ? null : (int)$from, (bool)$input->getOption('preparer-may-approve'),
                    array_values(array_map('strval', (array)$input->getOption('exempt'))), 'occ');
            }
            $rules = $this->batches->storedRules($spaceId);
        } catch (DomainException $e) {
            $output->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');
            return self::FAILURE;
        }
        $show = static function (string $label, ?array $rule) use ($output): void {
            if ($rule === null) {
                $output->writeln($label . ': not set');
                return;
            }
            $output->writeln(sprintf('%s: %d approver(s)%s%s; exempt: %s', $label, $rule['requiredApprovals'],
                $rule['twoApprovalsFromCents'] === null ? '' : ', 2 from ' . $rule['twoApprovalsFromCents'] . ' cents',
                $rule['preparerMayApprove'] ? ', preparer may approve' : ', not the preparer',
                $rule['exemptUserIds'] === [] ? 'none' : OutputFormatter::escape(implode(', ', $rule['exemptUserIds']))));
        };
        $show('Global rule', $rules['global']);
        foreach ($rules['connections'] as $rule) {
            $show('Connection ' . $rule['connectionId'], $rule);
        }
        return self::SUCCESS;
    }
}
