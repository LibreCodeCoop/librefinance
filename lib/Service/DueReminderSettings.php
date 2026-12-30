<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * What each person chose about due date reminders, per workspace. Everything
 * is off until the person turns it on, and nobody sees another one's choice.
 *
 * @psalm-type DueReminderChoice = array{notifications:bool,kinds:'payable'|'receivable'|'both',daysBefore:int,showDetails:bool,calendarAlarms:bool}
 */
class DueReminderSettings {
    private const TABLE = 'lf_due_reminders';
    private const MODULE = 'librefinance_obligations';
    public const KINDS = ['payable', 'receivable', 'both'];
    public const MAX_DAYS_BEFORE = 30;
    public const DEFAULTS = ['notifications' => false, 'kinds' => 'both', 'daysBefore' => 3,
        'showDetails' => false, 'calendarAlarms' => false];

    public function __construct(
        private AccessService $access,
        private FinanceApi $finance,
        private BusinessClock $clock,
        private IDBConnection $db,
    ) {}

    /**
     * The workspaces the current person can open, with their choice.
     *
     * @return list<array{spaceId:int,name:string,notifications:bool,kinds:'payable'|'receivable'|'both',daysBefore:int,showDetails:bool,calendarAlarms:bool}>
     */
    public function all(): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('uid', $q->createNamedParameter($this->access->uid())));
        $rows = array_column($q->executeQuery()->fetchAllAssociative(), null, 'space_id');
        return array_map(static fn(array $space): array => ['spaceId' => (int)$space['id'], 'name' => (string)$space['name']]
            + self::choice($rows[(int)$space['id']] ?? null), $this->access->accessibleSpaces());
    }

    /**
     * Save the current person's choice for one workspace.
     *
     * @return array{notifications:bool,kinds:'payable'|'receivable'|'both',daysBefore:int,showDetails:bool,calendarAlarms:bool}
     */
    public function save(int $spaceId, bool $notifications, string $kinds, int $daysBefore, bool $showDetails,
        bool $calendarAlarms): array {
        $uid = $this->access->uid();
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.read');
        if (!in_array($kinds, self::KINDS, true)) {
            throw new DomainException('invalid_kind');
        }
        if ($daysBefore < 0 || $daysBefore > self::MAX_DAYS_BEFORE) {
            throw new DomainException('invalid_days_before');
        }
        $previous = $this->row($uid, $spaceId);
        if ($previous === null) {
            $now = $this->clock->timestamp();
            $q = $this->db->getQueryBuilder();
            try {
                $q->insert(self::TABLE)->values([
                    'uid' => $q->createNamedParameter($uid),
                    'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                    'kinds' => $q->createNamedParameter($kinds),
                    'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                    'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                ])->executeStatement();
            } catch (DbException $e) {
                // A concurrent request created it: the last choice wins below.
                if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    throw $e;
                }
            }
        }
        $q = $this->db->getQueryBuilder();
        $q->update(self::TABLE)
            ->set('notifications', $q->createNamedParameter((int)$notifications, IQueryBuilder::PARAM_INT))
            ->set('kinds', $q->createNamedParameter($kinds))
            ->set('days_before', $q->createNamedParameter($daysBefore, IQueryBuilder::PARAM_INT))
            ->set('show_details', $q->createNamedParameter((int)$showDetails, IQueryBuilder::PARAM_INT))
            ->set('calendar_alarms', $q->createNamedParameter((int)$calendarAlarms, IQueryBuilder::PARAM_INT))
            ->set('updated_at', $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if ($notifications && (int)($previous['notifications'] ?? 0) !== 1) {
            $q->set('start_on', $q->createNamedParameter($this->clock->today($spaceId)));
        }
        $q->executeStatement();
        return self::choice($this->row($uid, $spaceId));
    }

    /** @return array{notifications:bool,kinds:'payable'|'receivable'|'both',daysBefore:int,showDetails:bool,calendarAlarms:bool} */
    public function of(string $uid, int $spaceId): array {
        return self::choice($this->row($uid, $spaceId));
    }

    /**
     * Turned-on reminders, those checked longest ago first.
     *
     * @return list<array{id:int,uid:string,spaceId:int,startOn:string}>
     */
    public function active(int $limit): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'uid', 'space_id', 'start_on')->from(self::TABLE)
            ->where($q->expr()->eq('notifications', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
            ->orderBy('checked_at', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults($limit);
        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'uid' => (string)$r['uid'],
            'spaceId' => (int)$r['space_id'], 'startOn' => (string)$r['start_on']],
            $q->executeQuery()->fetchAllAssociative());
    }

    public function markChecked(int $id): void {
        $q = $this->db->getQueryBuilder();
        $q->update(self::TABLE)
            ->set('checked_at', $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    /** A re-created account with the same id must not inherit reminders. */
    public function forgetUser(string $uid): void {
        foreach ([self::TABLE, 'lf_due_reminder_log'] as $table) {
            $q = $this->db->getQueryBuilder();
            $q->delete($table)->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeStatement();
        }
    }

    /**
     * @param array<string,mixed>|null $row
     * @return array{notifications:bool,kinds:'payable'|'receivable'|'both',daysBefore:int,showDetails:bool,calendarAlarms:bool}
     */
    public static function choice(?array $row): array {
        if ($row === null) {
            return self::DEFAULTS;
        }
        return ['notifications' => (int)$row['notifications'] === 1,
            'kinds' => match ($row['kinds']) { 'payable' => 'payable', 'receivable' => 'receivable', default => 'both' },
            'daysBefore' => max(0, min(self::MAX_DAYS_BEFORE, (int)$row['days_before'])),
            'showDetails' => (int)$row['show_details'] === 1, 'calendarAlarms' => (int)$row['calendar_alarms'] === 1];
    }

    /**
     * Title kinds a choice covers.
     *
     * @return non-empty-list<'payable'|'receivable'>
     */
    public static function kindList(string $kinds): array {
        return match ($kinds) { 'payable' => ['payable'], 'receivable' => ['receivable'], default => ['payable', 'receivable'] };
    }

    /** @return array<string,mixed>|null */
    private function row(string $uid, int $spaceId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }
}
