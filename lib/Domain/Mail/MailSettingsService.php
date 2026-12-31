<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Mail;

use DomainException;
use OCA\LibreFinance\BackgroundJob\SendRemindersJob;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\WriteService;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Templates and reminder rules of a workspace. Automatic reminders are off until somebody who may configure the
 * workspace approves the current version; saving any change turns them off again.
 */
final class MailSettingsService {
    private const DEFAULT_LIMIT = 3;

    public function __construct(
        private IDBConnection $db,
        private AccessService $access,
        private WriteService $writer,
        private BusinessClock $clock,
        private IJobList $jobs,
    ) {}

    /** @return array<string,mixed> */
    public function settings(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'invoice.read');
        return $this->read($spaceId);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function save(int $spaceId, array $input, int $expectedVersion): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.configure');
        $values = ['settings' => json_encode(self::normalize($input), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'updated_by' => $this->access->uid(), 'updated_at' => $this->clock->timestamp()];
        if ($expectedVersion === 0) {
            if ($this->db->insertIgnoreConflict('lfi_mail_settings', ['space_id' => $spaceId, 'version' => 1] + $values) !== 1) {
                throw new DomainException('mail_settings_changed');
            }
        } else {
            $q = $this->db->getQueryBuilder();
            $q->update('lfi_mail_settings');
            foreach ($values as $column => $value) {
                $q->set($column, $q->createNamedParameter($value));
            }
            $q->set('version', $q->createNamedParameter($expectedVersion + 1, IQueryBuilder::PARAM_INT))
                ->set('approved_version', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('version', $q->createNamedParameter($expectedVersion, IQueryBuilder::PARAM_INT)));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('mail_settings_changed');
            }
        }
        $this->audit($spaceId, 'mail_settings.updated');
        return $this->read($spaceId);
    }

    /** Approve exactly the version the manager saw, or turn automatic reminders off. @return array<string,mixed> */
    public function setReminders(int $spaceId, bool $enabled, int $expectedVersion): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.configure');
        $current = $this->read($spaceId);
        if ($enabled && $current['before'] === [] && $current['after'] === []) {
            throw new DomainException('reminder_days_required');
        }
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_mail_settings')
            ->set('approved_version', $q->createNamedParameter($enabled ? $expectedVersion : null, $enabled ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_NULL))
            ->set('approved_by', $q->createNamedParameter($this->access->uid()))
            ->set('approved_at', $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('version', $q->createNamedParameter($expectedVersion, IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() !== 1) {
            throw new DomainException('mail_settings_changed');
        }
        if ($enabled) {
            $this->jobs->add(SendRemindersJob::class);
        }
        $this->audit($spaceId, $enabled ? 'reminders.approved' : 'reminders.stopped');
        return $this->read($spaceId);
    }

    /** For a caller that has checked its own access. @return array<string,mixed> */
    public function read(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfi_mail_settings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            return self::normalize([]) + ['version' => 0, 'enabled' => false, 'approvedBy' => null, 'approvedAt' => null];
        }
        $enabled = $row['approved_version'] !== null && (int)$row['approved_version'] === (int)$row['version'];
        return self::normalize(json_decode((string)$row['settings'], true, 8, JSON_THROW_ON_ERROR)) + ['version' => (int)$row['version'],
            'enabled' => $enabled, 'approvedBy' => $enabled ? (string)$row['approved_by'] : null,
            'approvedAt' => $enabled ? (int)$row['approved_at'] : null];
    }

    /** Workspaces with approved reminders. @return list<int> */
    public function enabledSpaces(): array {
        $q = $this->db->getQueryBuilder();
        $q->select('space_id')->from('lfi_mail_settings')
            ->where($q->expr()->eq('approved_version', 'version'))->orderBy('space_id', 'ASC');
        return array_map('intval', array_column($q->executeQuery()->fetchAllAssociative(), 'space_id'));
    }

    /**
     * @param array<string,mixed> $input
     * @return array{before:list<int>,after:list<int>,limitPerContact:int,templates:array<string,array<string,array{subject:string,body:string}>>}
     */
    public static function normalize(array $input): array {
        $limit = $input['limitPerContact'] ?? self::DEFAULT_LIMIT;
        if (array_diff(array_keys($input), ['before', 'after', 'limitPerContact', 'templates']) !== []
            || !is_int($limit) || $limit < 1 || $limit > 20) {
            throw new DomainException('invalid_mail_settings');
        }
        return ['before' => ReminderRules::days($input['before'] ?? [3], 'before'), 'after' => ReminderRules::days($input['after'] ?? [1, 7], 'after'),
            'limitPerContact' => $limit, 'templates' => MailTemplates::normalize($input['templates'] ?? [])];
    }

    private function audit(int $spaceId, string $action): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => 'space', 'entity_id' => $spaceId, 'occurred_at' => $this->clock->timestamp()]);
    }
}
