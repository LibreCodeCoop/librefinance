<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Command;

use OCA\LibreFinance\Service\FileLayoutService;
use OCA\LibreFinance\Service\ModuleService;
use OCA\LibreFinance\Service\PortalService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Show, set or clear the portal's technical file reader (app value portal_file_reader) and report, for every open
 * workspace that can have a portal, whether that account can read and create files in each configured root folder
 * (a workspace without invoicing has no portal and is only named). Setting refuses an account that does not exist
 * or is disabled, and changes nothing then; showing fails when the configured account is missing or disabled.
 */
final class PortalReader extends Command {
    public function __construct(private IAppConfig $appConfig, private IUserManager $users,
        private IRootFolder $root, private IDBConnection $db, private FileLayoutService $layouts,
        private ModuleService $modules) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('librefinance:portal:reader')
            ->setDescription('Show, set or clear the account that reads and writes portal files, and check its access')
            ->addArgument('uid', InputArgument::OPTIONAL, 'Enabled Nextcloud account to use as the portal file reader')
            ->addOption('clear', null, InputOption::VALUE_NONE, 'Remove the configured reader (the portal offers no files)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $uid = $input->getArgument('uid');
        $uid = is_string($uid) ? trim($uid) : null;
        $clear = (bool)$input->getOption('clear');
        if ($clear && $uid !== null) {
            $output->writeln('<error>Give an account or --clear, not both.</error>');
            return self::INVALID;
        }
        if ($clear) {
            $this->appConfig->deleteKey('librefinance', PortalService::FILE_READER_KEY);
            $output->writeln('Portal file reader cleared: the portal lists no file names and offers no download or upload.');
            return self::SUCCESS;
        }
        if ($uid !== null) {
            $user = $uid === '' ? null : $this->users->get($uid);
            if ($user === null) {
                $output->writeln('<error>Account not found: ' . OutputFormatter::escape($uid) . '</error>');
                return self::FAILURE;
            }
            if (!$user->isEnabled()) {
                $output->writeln('<error>Account is disabled: ' . OutputFormatter::escape($uid) . '</error>');
                return self::FAILURE;
            }
            $uid = $user->getUID();
            $this->appConfig->setValueString('librefinance', PortalService::FILE_READER_KEY, $uid);
            $output->writeln('Portal file reader set to ' . $uid . '.');
        } else {
            $uid = trim($this->appConfig->getValueString('librefinance', PortalService::FILE_READER_KEY, ''));
            if ($uid === '') {
                $output->writeln('Portal file reader: not set.');
                return self::SUCCESS;
            }
            $output->writeln('Portal file reader: ' . OutputFormatter::escape($uid));
            $user = $this->users->get($uid);
            if ($user === null) {
                $output->writeln('<error>The configured account does not exist: the portal offers no files.</error>');
                return self::FAILURE;
            }
            if (!$user->isEnabled()) {
                // The portal treats a disabled reader as no reader at all; the access report still helps.
                $output->writeln('<error>The configured account is disabled: the portal offers no files.</error>');
                $this->report($uid, $output);
                return self::FAILURE;
            }
        }
        $this->report($uid, $output);
        return self::SUCCESS;
    }

    /** One line per workspace and kind: the root folder in force and what the reader can do there. */
    private function report(string $uid, OutputInterface $output): void {
        try {
            $home = $this->root->getUserFolder($uid);
        } catch (\Throwable) {
            $home = null;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('s.id', 's.name')->from('lf_spaces', 's')
            ->leftJoin('s', 'lf_environment_spaces', 'es', 'es.space_id = s.id')
            ->where($q->expr()->eq('s.archived', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            // Workspaces bound to a SaaS environment have no portal.
            ->andWhere($q->expr()->isNull('es.space_id'))
            ->orderBy('s.id');
        $spaces = $q->executeQuery()->fetchAllAssociative();
        if ($spaces === []) {
            $output->writeln('No open workspace can have a portal.');
            return;
        }
        foreach ($spaces as $space) {
            $spaceId = (int)$space['id'];
            $heading = 'Workspace ' . $spaceId . ' "' . OutputFormatter::escape((string)$space['name']) . '":';
            if (!$this->modules->isEnabledInSpace($spaceId, 'librefinance_invoicing')) {
                // The portal shows nothing of a workspace without invoicing, whatever the reader can do.
                $output->writeln($heading . ' invoicing disabled, no portal');
                continue;
            }
            $output->writeln($heading);
            foreach (FileLayoutService::KINDS as $kind) {
                $rootId = $this->layouts->target($spaceId, $kind)['rootFileId'];
                $label = $kind;
                if ($rootId === null && $kind === 'portal_upload') {
                    // Sent files go to the receipts root when the kind has none of its own.
                    $rootId = $this->layouts->target($spaceId, 'receipt')['rootFileId'];
                    $label = $kind . ' (receipt root)';
                }
                if ($rootId === null) {
                    $output->writeln('  ' . $label . ': no root folder configured');
                    continue;
                }
                try {
                    $node = $home?->getFirstNodeById((int)$rootId);
                } catch (\Throwable) {
                    $node = null;
                }
                if (!$node instanceof Folder) {
                    $output->writeln('  ' . $label . ': root ' . (int)$rootId . ': not visible to the reader (read no, create no)');
                    continue;
                }
                $output->writeln('  ' . $label . ': root ' . (int)$rootId . ': read ' . ($node->isReadable() ? 'yes' : 'no')
                    . ', create ' . ($node->isCreatable() ? 'yes' : 'no'));
            }
        }
    }
}
