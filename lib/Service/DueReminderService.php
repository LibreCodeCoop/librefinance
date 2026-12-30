<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\AppInfo\Application;
use OCA\LibreFinance\Domain\Obligations\RecurrenceRule;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use Psr\Log\LoggerInterface;

/**
 * Native Nextcloud notifications about open payables and receivables: some
 * days before the due date, on the day, and once overdue. The titles of one
 * day share one notification, whose text is read from the books each time it
 * is shown, so it always has the current number and open amount.
 *
 * Every title is announced to a person at most once per phase and due date:
 * the unique row in lf_due_reminder_log is written before the notification,
 * so a job that runs again, late or in parallel never repeats one.
 */
class DueReminderService {
    private const LOG = 'lf_due_reminder_log';
    private const MODULE = 'librefinance_obligations';
    private const OPEN = ['open', 'partial'];
    public const OBJECT = 'due_reminder';
    /** People and workspaces per background run, and its time budget; the rest waits for the next run. */
    public const BATCH = 200;
    public const MAX_SECONDS = 20;
    /** No reminder before this hour of the workspace's day. */
    public const SEND_FROM_HOUR = 8;
    /** A title overdue for longer than this is no longer news. */
    public const OVERDUE_DAYS = 7;
    /** Above this many new titles in one day, the day is announced as a whole. */
    public const MAX_TITLES = 200;
    private const KEEP_LOG_DAYS = 90;
    private const DETAILS = 5;

    public function __construct(
        private DueReminderSettings $settings,
        private FinanceApi $finance,
        private BusinessClock $clock,
        private IDBConnection $db,
        private IUserManager $users,
        private IUserSession $session,
        private IManager $notifications,
        private LoggerInterface $logger,
    ) {}

    /** Background entry point. Returns the number of notifications sent. */
    public function run(int $limit = self::BATCH): int {
        $sent = 0;
        $started = hrtime(true);
        foreach ($this->settings->active($limit) as $reminder) {
            if ((hrtime(true) - $started) / 1e9 > self::MAX_SECONDS) {
                break;
            }
            $this->settings->markChecked($reminder['id']);
            try {
                $sent += $this->check($reminder['uid'], $reminder['spaceId'], $reminder['startOn']);
            } catch (\Throwable $e) {
                $this->logger->warning('LibreFinance due reminders failed',
                    ['app' => Application::APP_ID, 'exception' => $e]);
            }
        }
        return $sent;
    }

    /** Drop the person's pending reminders of a workspace, e.g. when turned off. */
    public function clear(string $uid, int $spaceId): void {
        foreach ($this->pendingDates($uid, $spaceId) as $date) {
            $this->dismiss($uid, $spaceId, $date);
        }
    }

    /**
     * What a notification says now, or null when it has nothing left to say:
     * reminders off, access lost, or no open title due that day.
     *
     * @return array{count:int,payable:int,receivable:int,when:'before'|'today'|'overdue',details:?array{space:string,items:list<array{label:string,amount:string}>}}|null
     */
    public function summary(string $uid, int $spaceId, string $dueOn): ?array {
        $choice = $this->settings->of($uid, $spaceId);
        $space = $choice['notifications'] ? $this->readableSpace($uid, $spaceId) : null;
        if ($space === null) {
            return null;
        }
        $kinds = DueReminderSettings::kindList($choice['kinds']);
        $q = $this->openTitles($spaceId, $kinds);
        $q->select('o.kind')->selectAlias($q->func()->count('o.id'), 'n')
            ->andWhere($q->expr()->eq('o.due_on', $q->createNamedParameter($dueOn)))->groupBy('o.kind');
        $counts = ['payable' => 0, 'receivable' => 0];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $counts[$row['kind'] === 'payable' ? 'payable' : 'receivable'] += (int)$row['n'];
        }
        $count = $counts['payable'] + $counts['receivable'];
        if ($count === 0) {
            return null;
        }
        $details = null;
        if ($choice['showDetails']) {
            $q = $this->openTitles($spaceId, $kinds);
            $q->select('o.description', 'o.reference', 'o.amount_minor', 'o.paid_minor', 'o.currency')
                ->andWhere($q->expr()->eq('o.due_on', $q->createNamedParameter($dueOn)))
                ->orderBy('o.id', 'ASC')->setMaxResults(self::DETAILS);
            $details = ['space' => $space, 'items' => array_map(static fn(array $r): array => [
                'label' => mb_substr(trim((string)$r['description']) !== '' ? (string)$r['description'] : (string)$r['reference'], 0, 80),
                'amount' => CalendarFeedService::money((int)$r['amount_minor'] - (int)$r['paid_minor'], (string)$r['currency']),
            ], $q->executeQuery()->fetchAllAssociative())];
        }
        return ['count' => $count] + $counts
            + ['when' => self::phase($dueOn, $this->clock->today($spaceId)), 'details' => $details];
    }

    /** @return 'before'|'today'|'overdue' */
    public static function phase(string $dueOn, string $today): string {
        return $dueOn > $today ? 'before' : ($dueOn === $today ? 'today' : 'overdue');
    }

    /**
     * Due dates to announce today, per phase; a phase without dates is left out.
     *
     * @return array<string,array{0:string,1:string}> phase => first and last due date
     */
    public static function windows(string $today, int $daysBefore, string $startOn): array {
        $windows = ['today' => [$today, $today]];
        if ($daysBefore > 0) {
            $windows['before'] = [RecurrenceRule::plusDays($today, 1), RecurrenceRule::plusDays($today, $daysBefore)];
        }
        // Only what became overdue after the person turned reminders on.
        $from = max($startOn, RecurrenceRule::minusDays($today, self::OVERDUE_DAYS));
        $yesterday = RecurrenceRule::minusDays($today, 1);
        if ($startOn !== '' && $from <= $yesterday) {
            $windows['overdue'] = [$from, $yesterday];
        }
        return $windows;
    }

    private function check(string $uid, int $spaceId, string $startOn): int {
        if ($this->readableSpace($uid, $spaceId) === null) {
            $this->clear($uid, $spaceId);
            return 0;
        }
        $choice = $this->settings->of($uid, $spaceId);
        $kinds = DueReminderSettings::kindList($choice['kinds']);
        $this->dismissSettled($uid, $spaceId, $kinds);
        if ((int)$this->clock->local($this->clock->timestamp(), $spaceId)->format('G') < self::SEND_FROM_HOUR) {
            return 0;
        }
        $today = $this->clock->today($spaceId);
        $this->forgetOld($uid, $spaceId, RecurrenceRule::minusDays($today, self::KEEP_LOG_DAYS));
        $sent = 0;
        foreach (self::windows($today, $choice['daysBefore'], $startOn) as $phase => [$from, $through]) {
            foreach ($this->unannounced($uid, $spaceId, $kinds, $phase, $from, $through) as $dueOn => $ids) {
                $sent += (int)$this->announce($uid, $spaceId, (string)$dueOn, $phase, $ids);
            }
        }
        return $sent;
    }

    /**
     * Titles not announced yet to the person in this phase, by due date.
     *
     * @param non-empty-list<string> $kinds
     * @return array<string,list<int>>
     */
    private function unannounced(string $uid, int $spaceId, array $kinds, string $phase, string $from, string $through): array {
        $q = $this->db->getQueryBuilder();
        $q->select('due_on')->from(self::LOG)
            ->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('phase', $q->createNamedParameter($phase)))
            ->andWhere($q->expr()->eq('obligation_id', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
        $whole = $q->executeQuery()->fetchFirstColumn();

        $q = $this->openTitles($spaceId, $kinds);
        $q->select('o.id', 'o.due_on')
            ->leftJoin('o', self::LOG, 'l', (string)$q->expr()->andX(
                $q->expr()->eq('l.obligation_id', 'o.id'), $q->expr()->eq('l.space_id', 'o.space_id'),
                $q->expr()->eq('l.due_on', 'o.due_on'), $q->expr()->eq('l.uid', $q->createNamedParameter($uid)),
                $q->expr()->eq('l.phase', $q->createNamedParameter($phase))))
            ->andWhere($q->expr()->isNull('l.id'))
            ->andWhere($q->expr()->gte('o.due_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('o.due_on', $q->createNamedParameter($through)))
            ->orderBy('o.due_on', 'ASC')->addOrderBy('o.id', 'ASC')->setMaxResults(10 * self::MAX_TITLES);
        if ($whole !== []) {
            $q->andWhere($q->expr()->notIn('o.due_on', $q->createNamedParameter($whole, IQueryBuilder::PARAM_STR_ARRAY)));
        }
        $dates = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $dates[(string)$row['due_on']][] = (int)$row['id'];
        }
        return $dates;
    }

    /** @param list<int> $ids */
    private function announce(string $uid, int $spaceId, string $dueOn, string $phase, array $ids): bool {
        $ids = count($ids) > self::MAX_TITLES ? [0] : $ids;
        if (!$this->claim($uid, $spaceId, $dueOn, $phase, $ids)) {
            return false;
        }
        try {
            // Paid, turned off or access lost since the titles were read.
            if ($this->summary($uid, $spaceId, $dueOn) === null) {
                return false;
            }
            // Replaces the day's earlier notification instead of adding another one.
            $this->notifications->markProcessed($this->notification($uid, $spaceId, $dueOn));
            $n = $this->notification($uid, $spaceId, $dueOn);
            $n->setSubject(self::OBJECT, ['spaceId' => $spaceId, 'dueOn' => $dueOn])
                ->setDateTime(\DateTime::createFromImmutable($this->clock->now()));
            // Push texts are rendered while notifying, with the person's own access.
            $this->asUser($uid, fn() => $this->notifications->notify($n));
            return true;
        } catch (\Throwable $e) {
            // Not sent: free the claim so the next run tries again.
            $q = $this->db->getQueryBuilder();
            $this->whereDay($q->delete(self::LOG), $uid, $spaceId, $dueOn)
                ->andWhere($q->expr()->eq('phase', $q->createNamedParameter($phase)))
                ->andWhere($q->expr()->in('obligation_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
            throw $e;
        }
    }

    /**
     * All or nothing: false when another run announced any of these titles first.
     *
     * @param list<int> $ids
     */
    private function claim(string $uid, int $spaceId, string $dueOn, string $phase, array $ids): bool {
        $this->db->beginTransaction();
        try {
            foreach ($ids as $id) {
                $q = $this->db->getQueryBuilder();
                $q->insert(self::LOG)->values([
                    'uid' => $q->createNamedParameter($uid),
                    'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                    'due_on' => $q->createNamedParameter($dueOn), 'phase' => $q->createNamedParameter($phase),
                    'obligation_id' => $q->createNamedParameter($id, IQueryBuilder::PARAM_INT),
                    'sent_at' => $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT),
                ])->executeStatement();
            }
            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Remove notifications of days without open titles left (paid, cancelled or moved).
     *
     * @param non-empty-list<string> $kinds
     */
    private function dismissSettled(string $uid, int $spaceId, array $kinds): void {
        $dates = $this->pendingDates($uid, $spaceId);
        if ($dates === []) {
            return;
        }
        $q = $this->openTitles($spaceId, $kinds);
        $q->selectDistinct('o.due_on')
            ->andWhere($q->expr()->in('o.due_on', $q->createNamedParameter($dates, IQueryBuilder::PARAM_STR_ARRAY)));
        foreach (array_diff($dates, $q->executeQuery()->fetchFirstColumn()) as $date) {
            $this->dismiss($uid, $spaceId, $date);
        }
    }

    private function dismiss(string $uid, int $spaceId, string $dueOn): void {
        $this->notifications->markProcessed($this->notification($uid, $spaceId, $dueOn));
        $q = $this->db->getQueryBuilder();
        $this->whereDay($q->update(self::LOG)->set('cleared', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)),
            $uid, $spaceId, $dueOn)->executeStatement();
    }

    /** @return list<string> due dates whose notification may still be shown */
    private function pendingDates(string $uid, int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->selectDistinct('due_on')->from(self::LOG)
            ->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('cleared', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
        return array_map('strval', $q->executeQuery()->fetchFirstColumn());
    }

    private function forgetOld(string $uid, int $spaceId, string $before): void {
        $q = $this->db->getQueryBuilder();
        $q->delete(self::LOG)
            ->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lt('due_on', $q->createNamedParameter($before)))->executeStatement();
    }

    private function whereDay(IQueryBuilder $q, string $uid, int $spaceId, string $dueOn): IQueryBuilder {
        return $q->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('due_on', $q->createNamedParameter($dueOn)));
    }

    /** @param non-empty-list<string> $kinds */
    private function openTitles(int $spaceId, array $kinds): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        return $q->from('lfob_obligations', 'o')
            ->where($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('o.kind', $q->createNamedParameter($kinds, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->in('o.status', $q->createNamedParameter(self::OPEN, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->gt('o.amount_minor', 'o.paid_minor'));
    }

    private function notification(string $uid, int $spaceId, string $dueOn): INotification {
        return $this->notifications->createNotification()->setApp(Application::APP_ID)->setUser($uid)
            ->setObject(self::OBJECT, $spaceId . '-' . $dueOn);
    }

    /** Name of the workspace when the person may read its titles now, else null. */
    private function readableSpace(string $uid, int $spaceId): ?string {
        return $this->asUser($uid, function () use ($spaceId): ?string {
            try {
                $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.read');
            } catch (DomainException) {
                return null;
            }
            $q = $this->db->getQueryBuilder();
            $q->select('name')->from('lf_spaces')
                ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            return (string)$q->executeQuery()->fetchOne();
        });
    }

    /**
     * Run $work with the access of $uid; null when the account is gone or disabled.
     *
     * @template T
     * @param callable():T $work
     * @return T|null
     */
    private function asUser(string $uid, callable $work): mixed {
        $previous = $this->session->getUser();
        if ($previous?->getUID() === $uid) {
            return $work();
        }
        $user = $this->users->get($uid);
        if ($user === null || !$user->isEnabled()) {
            return null;
        }
        $this->session->setUser($user);
        try {
            return $work();
        } finally {
            $this->session->setUser($previous);
        }
    }
}
