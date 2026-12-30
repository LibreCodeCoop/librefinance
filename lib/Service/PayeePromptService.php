<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DateTimeZone;
use OCA\LibreFinance\AppInfo\Application;
use OCA\LibreFinance\Domain\Banking\PayeePrompt;
use OCA\LibreFinance\Domain\Saas\FinancialCapabilities;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Group\ISubAdmin;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;

/**
 * Asking portal members for their payment details (docs/PORTAL-PAYMENT-DETAILS.md). A workspace sets whether
 * (PayeePrompt::MODES) and how often; a member with a portal grant and no workspace access then gets a wizard
 * when opening LibreFinance, and a Nextcloud notification from the background job. "Not now" waits for the next
 * day (a user value). Whoever manages payees (payees.manage) changes the setting; payees.read reads it.
 * Nothing here moves money or changes a destination: sending and confirming go through PayeeDestinationService.
 */
class PayeePromptService {
    private const TABLE = 'lf_payee_prompts';
    public const POSTPONED_KEY = 'payee_prompt_postponed_until';
    public const NOTIFIED_KEY = 'payee_prompt_notified';
    /** '1' while an account holds a notification, so the job finds it again to withdraw it. */
    public const NOTIFIED_FLAG_KEY = 'payee_prompt_has_notification';
    public const NOTIFICATION_OBJECT = 'payee_prompt';

    public function __construct(private IDBConnection $db, private AccessService $access,
        private WriteService $writer, private PortalService $portal, private PayeeDestinationService $destinations,
        private IConfig $config, private IUserManager $users, private IGroupManager $groups,
        private ISubAdmin $subAdmins, private IManager $notifications, private LoggerInterface $logger) {}

    /** @return array{mode:string,intervalMonths:int,canManage:bool} */
    public function settings(int $spaceId): array {
        $role = $this->access->requireFinancialCapability($spaceId, 'payees.read');
        return $this->stored($spaceId) + ['canManage' => FinancialCapabilities::allows($role, 'payees.manage')];
    }

    /** @return array{mode:string,intervalMonths:int,canManage:bool} */
    public function setSettings(int $spaceId, string $mode, int $intervalMonths): array {
        $this->access->requireFinancialCapability($spaceId, 'payees.manage');
        PayeePrompt::validate($mode, $intervalMonths);
        $uid = $this->access->uid();
        $this->db->beginTransaction();
        try {
            $current = $this->stored($spaceId);
            if ($current !== ['mode' => $mode, 'intervalMonths' => $intervalMonths]) {
                $now = time();
                // One row per workspace (unique space_id): a concurrent first save inserts it once.
                $this->db->insertIgnoreConflict(self::TABLE, ['space_id' => $spaceId, 'mode' => PayeePrompt::MODE_OFF,
                    'interval_months' => 0, 'updated_by' => $uid, 'updated_at' => $now]);
                $this->writer->update(self::TABLE, ['mode' => $mode, 'interval_months' => $intervalMonths,
                    'updated_by' => $uid, 'updated_at' => $now], ['space_id' => $spaceId]);
                $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $uid,
                    'action' => 'space.payee_prompt_changed', 'entity' => 'space', 'entity_id' => $spaceId,
                    'occurred_at' => $now]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->settings($spaceId);
    }

    /**
     * PORTAL: whether the caller is asked for payment details now, and for which granted contacts. A workspace
     * member never is (they do not see the portal), nor an account without a grant. When nothing is asked any
     * more, the notification goes away.
     *
     * @return array{show:bool,reason:string,postponedUntil:?int,prompts:list<array{spaceId:int,spaceName:string,contactId:int,contactName:string,reason:string,destinationId:?int}>}
     */
    public function prompt(): array {
        $uid = $this->access->uid();
        $none = ['show' => false, 'reason' => PayeePrompt::REASON_NONE, 'postponedUntil' => null, 'prompts' => []];
        if ($this->access->accessibleSpaces() !== []) {
            return $none;
        }
        $prompts = $this->promptsOf($uid, time());
        if ($prompts === []) {
            $this->forgetNotification($uid);
            return $none;
        }
        $until = $this->postponedUntil($uid);
        if ($until !== null) {
            return ['postponedUntil' => $until] + $none;
        }
        return ['show' => true, 'reason' => $prompts[0]['reason'], 'postponedUntil' => null,
            'prompts' => array_map(static fn (array $p): array => array_diff_key($p, ['confirmedAt' => true]), $prompts)];
    }

    /**
     * PORTAL: "Agora não" — the wizard waits for the start of the next day in the caller's time zone.
     * @return array{postponedUntil:int}
     */
    public function postpone(): array {
        $uid = $this->access->uid();
        $zone = $this->zone($uid);
        $until = PayeePrompt::postponedUntil(time(), $zone);
        $this->config->setUserValue($uid, Application::APP_ID, self::POSTPONED_KEY, (string)$until);
        return ['postponedUntil' => $until];
    }

    /**
     * BACKGROUND: notify, once per prompt cycle, the portal accounts that would see the wizard; withdraw the
     * notification of those asked nothing any more. Accounts with workspace access, disabled accounts and
     * accounts that chose "not now" today are skipped. Never throws.
     *
     * @return array{notified:int,cleared:int}
     */
    public function notifyDue(): array {
        $notified = 0;
        $cleared = 0;
        $now = time();
        foreach ($this->promptedAccounts() as $uid) {
            try {
                $user = $this->users->get($uid);
                if ($user === null || !$user->isEnabled()) {
                    continue;
                }
                $prompts = $this->hasWorkspaceAccess($uid) ? [] : $this->promptsOf($uid, $now);
                if ($prompts === []) {
                    if ($this->forgetNotification($uid)) {
                        ++$cleared;
                    }
                    continue;
                }
                $cycle = PayeePrompt::cycle($prompts);
                if ($this->postponedUntil($uid) !== null
                    || $this->config->getUserValue($uid, Application::APP_ID, self::NOTIFIED_KEY, '') === $cycle) {
                    continue;
                }
                if (!$this->withdraw($uid)) {
                    continue;
                }
                $n = $this->notifications->createNotification();
                $n->setApp(Application::APP_ID)->setUser($uid)
                    ->setObject(self::NOTIFICATION_OBJECT, 'payment-details')
                    ->setSubject($prompts[0]['reason'] === PayeePrompt::REASON_MISSING ? 'payee_prompt_missing'
                        : 'payee_prompt_confirm', ['count' => count($prompts)])
                    ->setDateTime(new \DateTime('@' . $now));
                $this->notifications->notify($n);
                $this->config->setUserValue($uid, Application::APP_ID, self::NOTIFIED_KEY, $cycle);
                $this->config->setUserValue($uid, Application::APP_ID, self::NOTIFIED_FLAG_KEY, '1');
                ++$notified;
            } catch (\Throwable $e) {
                $this->logger->warning('LibreFinance payment details notification failed',
                    ['app' => Application::APP_ID, 'exception' => $e]);
            }
        }
        return ['notified' => $notified, 'cleared' => $cleared];
    }

    /**
     * What each granted contact of an account is asked, workspace settings first (no query for workspaces
     * that ask nothing).
     *
     * @return list<array{spaceId:int,spaceName:string,contactId:int,contactName:string,reason:string,destinationId:?int,confirmedAt:?int}>
     */
    private function promptsOf(string $uid, int $now): array {
        $bySpace = [];
        foreach ($this->portal->grantsOf($uid) as $grant) {
            $bySpace[$grant['spaceId']][] = $grant;
        }
        $out = [];
        foreach ($bySpace as $spaceId => $grants) {
            $setting = $this->stored($spaceId);
            if ($setting['mode'] === PayeePrompt::MODE_OFF) {
                continue;
            }
            $rows = $this->destinations->activeRowsByContact($spaceId, array_column($grants, 'contactId'));
            foreach ($grants as $grant) {
                $decision = PayeePrompt::decide($setting['mode'], $setting['intervalMonths'],
                    $rows[$grant['contactId']] ?? [], $now);
                if ($decision['reason'] !== PayeePrompt::REASON_NONE) {
                    $out[] = $grant + $decision;
                }
            }
        }
        // Missing details first: they are what keeps a member from being paid.
        usort($out, static fn (array $a, array $b): int => [$a['reason'] !== PayeePrompt::REASON_MISSING]
            <=> [$b['reason'] !== PayeePrompt::REASON_MISSING]);
        return $out;
    }

    /** @return array{mode:string,intervalMonths:int} */
    private function stored(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('mode', 'interval_months')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false || !in_array((string)$row['mode'], PayeePrompt::MODES, true)) {
            return ['mode' => PayeePrompt::MODE_OFF, 'intervalMonths' => 0];
        }
        return ['mode' => (string)$row['mode'], 'intervalMonths' => (int)$row['interval_months']];
    }

    /**
     * Accounts holding a grant in a workspace that asks for payment details, and accounts still holding a
     * notification (their workspace stopped asking or their grant was revoked: it is withdrawn).
     * @return list<string>
     */
    private function promptedAccounts(): array {
        $q = $this->db->getQueryBuilder();
        $q->selectDistinct('g.uid')->from('lf_portal_grants', 'g')
            ->innerJoin('g', self::TABLE, 'p', 'p.space_id = g.space_id')
            ->where($q->expr()->neq('p.mode', $q->createNamedParameter(PayeePrompt::MODE_OFF)))
            ->orderBy('g.uid');
        $uids = array_map('strval', $q->executeQuery()->fetchFirstColumn());
        foreach ($this->config->getUsersForUserValue(Application::APP_ID, self::NOTIFIED_FLAG_KEY, '1') as $uid) {
            $uids[] = (string)$uid;
        }
        return array_values(array_unique($uids));
    }

    /**
     * Whether an account may see workspaces instead of the portal. Without a session the exact listing
     * (AccessService::accessibleSpaces) cannot be computed, so this errs on the side of not notifying:
     * direct or group membership of an open workspace, an accepted external invitation that has not expired,
     * and instance administrators and group subadmins (who may reach governed workspaces) all count.
     */
    private function hasWorkspaceAccess(string $uid): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('m.space_id')->from('lf_members', 'm')
            ->innerJoin('m', 'lf_spaces', 's', 's.id = m.space_id')
            ->where($q->expr()->eq('m.uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('s.archived', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            ->setMaxResults(1);
        if ($q->executeQuery()->fetchOne() !== false) {
            return true;
        }
        $x = $this->db->getQueryBuilder();
        $x->select('x.space_id')->from('lf_saas_external_grants', 'x')
            ->innerJoin('x', 'lf_spaces', 's', 's.id = x.space_id')
            ->where($x->expr()->eq('x.recipient_uid', $x->createNamedParameter($uid)))
            ->andWhere($x->expr()->eq('x.status', $x->createNamedParameter('accepted')))
            ->andWhere($x->expr()->gt('x.expires_at', $x->createNamedParameter(time(), IQueryBuilder::PARAM_INT)))
            ->andWhere($x->expr()->eq('s.archived', $x->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            ->setMaxResults(1);
        if ($x->executeQuery()->fetchOne() !== false) {
            return true;
        }
        $user = $this->users->get($uid);
        if ($user === null || $this->groups->isAdmin($uid) || $this->subAdmins->isSubAdmin($user)) {
            return true;
        }
        $gids = $this->groups->getUserGroupIds($user);
        if ($gids === []) {
            return false;
        }
        $g = $this->db->getQueryBuilder();
        $g->select('g.space_id')->from('lf_group_grants', 'g')
            ->innerJoin('g', 'lf_spaces', 's', 's.id = g.space_id')
            ->where($g->expr()->in('g.group_gid', $g->createNamedParameter($gids, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($g->expr()->eq('s.archived', $g->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            ->setMaxResults(1);
        return $g->executeQuery()->fetchOne() !== false;
    }

    private function postponedUntil(string $uid): ?int {
        $until = (int)$this->config->getUserValue($uid, Application::APP_ID, self::POSTPONED_KEY, '0');
        return $until > time() ? $until : null;
    }

    private function zone(string $uid): DateTimeZone {
        foreach ([$this->config->getUserValue($uid, 'core', 'timezone', ''),
            (string)$this->config->getSystemValue('default_timezone', 'UTC')] as $name) {
            try {
                if ($name !== '') {
                    return new DateTimeZone($name);
                }
            } catch (\Throwable) {
            }
        }
        return new DateTimeZone('UTC');
    }

    /**
     * Withdraw the notification of a finished cycle; true when there was one and it is gone. The markers stay
     * when the withdrawal fails, so a later run tries again.
     */
    private function forgetNotification(string $uid): bool {
        if ($this->config->getUserValue($uid, Application::APP_ID, self::NOTIFIED_KEY, '') === ''
            && $this->config->getUserValue($uid, Application::APP_ID, self::NOTIFIED_FLAG_KEY, '') === '') {
            return false;
        }
        if (!$this->withdraw($uid)) {
            return false;
        }
        $this->config->deleteUserValue($uid, Application::APP_ID, self::NOTIFIED_KEY);
        $this->config->deleteUserValue($uid, Application::APP_ID, self::NOTIFIED_FLAG_KEY);
        return true;
    }

    private function withdraw(string $uid): bool {
        try {
            $n = $this->notifications->createNotification();
            $n->setApp(Application::APP_ID)->setUser($uid)->setObject(self::NOTIFICATION_OBJECT, 'payment-details');
            $this->notifications->markProcessed($n);
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('LibreFinance payment details notification cleanup failed',
                ['app' => Application::APP_ID, 'exception' => $e]);
            return false;
        }
    }
}
