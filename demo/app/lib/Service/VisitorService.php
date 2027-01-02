<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceDemo\Service;

use OC\User\Session;
use OCA\LibreFinanceDemo\AppInfo\Application;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use RuntimeException;
use Throwable;

/** Temporary accounts: one per visit, with a name nobody can guess. */
final class VisitorService {
    public const PREFIX = 'demo-';
    public const MAX_VISITORS = 50;
    public const LIFETIME = 7200;

    public function __construct(
        private IUserManager $users,
        private IUserSession $session,
        private IUserConfig $userConfig,
        private IAppConfig $config,
        private ITimeFactory $time,
        private SampleData $samples,
    ) {
    }

    /** The server opens only after the checks of the reset (see reset.sh). */
    public function isOpen(): bool {
        return $this->config->getAppValueBool('open');
    }

    public function isFull(): bool {
        return count($this->users->search(self::PREFIX, self::MAX_VISITORS)) >= self::MAX_VISITORS;
    }

    /** Creates the account with its example workspaces and signs the visitor in. */
    public function start(IRequest $request): void {
        // No public API signs in an account without a password form.
        if (!$this->session instanceof Session) {
            throw new RuntimeException('unsupported_session');
        }
        $uid = self::PREFIX . bin2hex(random_bytes(12));
        $user = $this->users->createUser($uid, bin2hex(random_bytes(32)));
        if (!$user instanceof IUser) {
            throw new RuntimeException('visitor_not_created');
        }
        try {
            $user->setDisplayName('Visitante');
            $user->setQuota('20 MB');
            $this->userConfig->setValueInt($uid, Application::APP_ID, 'created', $this->time->getTime());
            $this->session->setUser($user);
            $this->samples->create();
            $this->session->completeLogin($user, ['loginName' => $uid, 'password' => ''], true);
            $this->session->createSessionToken($request, $uid, $uid);
        } catch (Throwable $e) {
            $this->session->setUser(null);
            $user->delete();
            throw $e;
        }
    }

    /**
     * Deletes the accounts that ended. Their workspaces stay unreachable in the
     * database until the reset erases everything.
     */
    public function expire(): void {
        $limit = $this->time->getTime() - self::LIFETIME;
        foreach ($this->users->search(self::PREFIX) as $user) {
            if (str_starts_with($user->getUID(), self::PREFIX)
                && $this->userConfig->getValueInt($user->getUID(), Application::APP_ID, 'created') < $limit) {
                $user->delete();
            }
        }
    }
}
