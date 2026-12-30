<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\SetupCheck;

use OCA\LibreFinance\Service\BackupReportService;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Warns administrators in the Nextcloud overview when no recent successful
 * backup or restore test was reported. Reads two stored values, contacts nothing.
 */
final class BackupReports implements ISetupCheck {
    public function __construct(private BackupReportService $reports, private IL10N $l10n) {}

    public function getCategory(): string {
        return 'system';
    }

    public function getName(): string {
        return $this->l10n->t('LibreFinance backup reports');
    }

    public function run(): SetupResult {
        $problems = [];
        $failed = false;
        foreach ($this->reports->status()['kinds'] as $kind) {
            $backup = $kind['kind'] === BackupReportService::BACKUP;
            $failed = $failed || $kind['state'] === BackupReportService::FAILED;
            $problems[] = match ($kind['state']) {
                'missing' => $backup ? $this->l10n->t('No backup was reported yet.')
                    : $this->l10n->t('No restore test was reported yet.'),
                'failed' => $backup ? $this->l10n->t('The last reported backup failed.')
                    : $this->l10n->t('The last reported restore test failed.'),
                'partial' => $backup ? $this->l10n->t('The last reported backup is incomplete.')
                    : $this->l10n->t('The last reported restore test is incomplete.'),
                'old' => $backup ? $this->l10n->t('The last reported backup is old.')
                    : $this->l10n->t('The last reported restore test is old.'),
                default => '',
            };
        }
        $problems = implode(' ', array_filter($problems));
        if ($problems === '') {
            return SetupResult::success($this->l10n->t('A recent backup and a recent restore test were reported. LibreFinance does not check them.'));
        }
        $text = $problems . ' ' . $this->l10n->t('Financial data may not be recoverable. See the LibreFinance backup guide.');
        $guide = 'https://github.com/LibreCodeCoop/librefinance/blob/main/docs/BACKUP.md';
        return $failed ? SetupResult::error($text, $guide) : SetupResult::warning($text, $guide);
    }
}
