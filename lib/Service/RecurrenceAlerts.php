<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use OCA\LibreFinance\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;

/**
 * Tells people, through native Nextcloud notifications, that a recurring
 * entry needs attention. One notification per occurrence and subject: a job
 * that runs again does not repeat it. Notifying never fails the caller.
 */
class RecurrenceAlerts {
    public function __construct(
        private IManager $notifications,
        private IUserManager $users,
        private IDBConnection $db,
        private ITimeFactory $time,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param 'recurrence_blocked'|'recurrence_issue_failed'|'recurrence_extend_failed' $subject
     * @param 'obligation'|'document' $source
     * @param list<string> $uids people responsible for the template; the workspace owner is added
     */
    public function notify(string $subject, string $source, int $spaceId, int $templateId, int $occurrenceId,
        string $date, string $reason, string $description, array $uids): void {
        try {
            $uids[] = $this->spaceOwner($spaceId);
            $objectId = sprintf('%s-%d-%d', $source, $templateId, $occurrenceId);
            foreach (array_unique(array_filter($uids)) as $uid) {
                $user = $this->users->get($uid);
                if ($user === null || !$user->isEnabled()) {
                    continue;
                }
                $n = $this->notifications->createNotification();
                $n->setApp(Application::APP_ID)->setUser($uid)
                    ->setObject('recurrence', $objectId)
                    ->setSubject($subject, ['source' => $source, 'spaceId' => $spaceId, 'templateId' => $templateId,
                        'occurrenceId' => $occurrenceId, 'date' => $date, 'reason' => $reason,
                        'description' => mb_substr($description, 0, 120)]);
                $probe = $this->notifications->createNotification();
                $probe->setApp(Application::APP_ID)->setUser($uid)->setObject('recurrence', $objectId);
                if ($this->notifications->getCount($probe) > 0) {
                    continue;
                }
                $n->setDateTime($this->time->getDateTime());
                $this->notifications->notify($n);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('LibreFinance recurrence notification failed',
                ['app' => Application::APP_ID, 'exception' => $e]);
        }
    }

    /** Remove the notifications of an occurrence that no longer needs attention. */
    public function clear(string $source, int $templateId, int $occurrenceId): void {
        try {
            $n = $this->notifications->createNotification();
            $n->setApp(Application::APP_ID)->setObject('recurrence', sprintf('%s-%d-%d', $source, $templateId, $occurrenceId));
            $this->notifications->markProcessed($n);
        } catch (\Throwable $e) {
            $this->logger->debug('LibreFinance recurrence notification cleanup failed',
                ['app' => Application::APP_ID, 'exception' => $e]);
        }
    }

    private function spaceOwner(int $spaceId): string {
        $q = $this->db->getQueryBuilder();
        $q->select('owner_uid')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $uid = $q->executeQuery()->fetchOne();
        return $uid === false ? '' : (string)$uid;
    }
}
