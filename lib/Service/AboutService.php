<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserSession;
use OCP\ServerVersion;

/**
 * What the "About and help" page shows: the installed versions and the
 * organization's own support contact. No financial data is read here, and
 * nothing outside this server is contacted.
 */
class AboutService {
    private const SUPPORT_KEY = 'support_contact';
    private const LIMITS = ['name' => 120, 'url' => 500, 'email' => 254, 'phone' => 40, 'notes' => 500];

    public function __construct(
        private IAppManager $apps,
        private IUserSession $session,
        private IGroupManager $groups,
        private IAppConfig $appConfig,
        private IConfig $config,
        private ServerVersion $server,
        private BackupReportService $backups,
    ) {}

    /**
     * Server details that help an attacker (PHP, database) are only for administrators.
     *
     * @return array{version:string,nextcloudVersion:string,phpVersion:?string,database:?string,administrator:bool,extensions:list<array{id:string,name:string,version:string}>,support:?array{name:string,url:string,email:string,phone:string,notes:string},paidServices:bool}
     */
    public function about(): array {
        $user = $this->session->getUser() ?? throw new DomainException('authentication_required');
        $administrator = $this->groups->isAdmin($user->getUID());
        $extensions = [];
        foreach ($this->apps->getEnabledAppsForUser($user) as $id) {
            if (str_starts_with($id, Application::APP_ID . '_')) {
                $extensions[] = ['id' => $id, 'name' => (string)($this->apps->getAppInfo($id)['name'] ?? $id),
                    'version' => $this->apps->getAppVersion($id)];
            }
        }
        return ['version' => $this->apps->getAppVersion(Application::APP_ID),
            'nextcloudVersion' => $this->server->getVersionString(),
            'phpVersion' => $administrator ? PHP_VERSION : null,
            'database' => $administrator ? $this->config->getSystemValueString('dbtype', 'sqlite') : null,
            'administrator' => $administrator, 'extensions' => $extensions, 'support' => $this->support(),
            'paidServices' => $this->backups->paidServices()];
    }

    /** @return array{name:string,url:string,email:string,phone:string,notes:string}|null */
    public function support(): ?array {
        $stored = $this->appConfig->getValueArray(Application::APP_ID, self::SUPPORT_KEY);
        try {
            return self::normalize($stored);
        } catch (DomainException) {
            return null;
        }
    }

    /**
     * The caller must be an instance administrator (checked by the controller's middleware and here).
     *
     * @param array<string,mixed> $contact
     * @return array{name:string,url:string,email:string,phone:string,notes:string}|null
     */
    public function saveSupport(array $contact): ?array {
        $uid = $this->session->getUser()?->getUID() ?? throw new DomainException('authentication_required');
        if (!$this->groups->isAdmin($uid)) {
            throw new DomainException('permission_denied');
        }
        $contact = self::normalize($contact);
        $this->appConfig->setValueArray(Application::APP_ID, self::SUPPORT_KEY, $contact ?? []);
        return $contact;
    }

    /**
     * A valid contact, or null when every field is empty. The address must be a
     * web page (http or https), so it can never run a script when opened.
     *
     * @param array<string,mixed> $contact
     * @return array{name:string,url:string,email:string,phone:string,notes:string}|null
     */
    public static function normalize(array $contact): ?array {
        $out = [];
        foreach (self::LIMITS as $field => $limit) {
            $value = $contact[$field] ?? '';
            if (!is_string($value) || mb_strlen($value = trim($value)) > $limit
                || preg_match($field === 'notes' ? '/[\x00-\x09\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new DomainException('invalid_support_contact');
            }
            $out[$field] = $value;
        }
        if (implode('', $out) === '') {
            return null;
        }
        if ($out['name'] === '' || $out['url'] . $out['email'] . $out['phone'] . $out['notes'] === ''
            || ($out['url'] !== '' && (preg_match('#^https?://#i', $out['url']) !== 1
                || filter_var($out['url'], FILTER_VALIDATE_URL) === false))
            || ($out['email'] !== '' && filter_var($out['email'], FILTER_VALIDATE_EMAIL) === false)
            || ($out['phone'] !== '' && preg_match('/^[0-9+() .-]{3,}$/D', $out['phone']) !== 1)) {
            throw new DomainException('invalid_support_contact');
        }
        return $out;
    }
}
