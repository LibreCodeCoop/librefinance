<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Command;

use DomainException;
use OCA\LibreFinance\Service\StagedSnapshotService;
use OCP\IUserManager;
use OCP\IUserSession;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Read-only core audit access; no dependency on an installed source connector. */
final class MigrationHistory extends Command {
    public function __construct(private StagedSnapshotService $snapshots, private IUserManager $users,
        private IUserSession $session) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('librefinance:migration:history')
            ->setDescription('List or read retained original migration records for audit')
            ->addArgument('action', InputArgument::REQUIRED, 'list or read')
            ->addArgument('actor', InputArgument::REQUIRED, 'Enabled Nextcloud actor ID with audit.read')
            ->addArgument('space', InputArgument::REQUIRED, 'Authorized workspace ID')
            ->addOption('capture', null, InputOption::VALUE_REQUIRED, 'Retained capture ID')
            ->addOption('resource', null, InputOption::VALUE_REQUIRED, 'Captured collection')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Previous page nextAfter')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of records', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $previous = $this->session->getUser();
        try {
            $actor = $this->users->get((string)$input->getArgument('actor'));
            if ($actor === null || !$actor->isEnabled()) throw new DomainException('invalid_migration_actor');
            $space = self::integer($input->getArgument('space'), 1);
            $limit = self::integer($input->getOption('limit'), 1);
            $this->session->setUser($actor);
            $result = match ($input->getArgument('action')) {
                'list' => $this->snapshots->listRetained($space, (string)($input->getOption('after') ?? ''), $limit),
                'read' => $this->snapshots->readRetained($space, (string)$input->getOption('capture'),
                    (string)$input->getOption('resource'), self::integer($input->getOption('after') ?? '0', 0), $limit),
                default => throw new DomainException('invalid_migration_action'),
            };
            $output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        } catch (DomainException $e) {
            $code = $e->getMessage();
            $output->writeln(json_encode(['error' => preg_match('/^[a-z_]{1,64}$/D', $code) === 1
                ? $code : 'migration_history_failed'], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        } catch (\Throwable) {
            $output->writeln('{"error":"migration_history_failed"}', OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        } finally {
            $this->session->setUser($previous);
        }
    }

    private static function integer(mixed $value, int $min): int {
        if (!is_int($value) && (!is_string($value) || preg_match('/^(0|[1-9][0-9]*)$/D', $value) !== 1)) {
            throw new DomainException('invalid_capture_scope');
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min]]);
        if ($integer === false) throw new DomainException('invalid_capture_scope');
        return $integer;
    }
}
