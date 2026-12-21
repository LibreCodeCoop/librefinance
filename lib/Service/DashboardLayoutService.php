<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserSession;

/**
 * Native, per-user, per-finance-space layout with a closed widget registry.
 *
 * Widget sets per profile: a manager of the workspace (workspace.configure) may save one widget set per
 * workspace role and one for portal accounts. A member's home uses, in order, their own saved layout, the
 * set of their role, the built-in defaults. Portal accounts see the portal set (or the portal defaults).
 * A set only arranges what each profile already may read: it never grants access to anything.
 */
final class DashboardLayoutService {
    private const APP = 'librefinance';
    private const IDS = ['summary', 'cashflow', 'bankAccounts', 'recentActivity', 'quickActions'];
    public const PORTAL_IDS = ['portalSummary', 'portalOpen', 'portalHistory', 'portalPayment'];
    public const ROLE_PROFILES = ['viewer', 'auditor', 'operator', 'manager', 'owner'];
    public const PROFILES = [...self::ROLE_PROFILES, 'portal'];

    public function __construct(private AccessService $access, private IConfig $config,
        private IUserSession $session, private IAppConfig $appConfig) {}

    /** @return list<array{id:string,width:int,visible:bool}> */
    public static function defaults(): array {
        return [
            ['id' => 'summary', 'width' => 2, 'visible' => true],
            ['id' => 'cashflow', 'width' => 1, 'visible' => true],
            ['id' => 'bankAccounts', 'width' => 1, 'visible' => true],
            ['id' => 'recentActivity', 'width' => 1, 'visible' => true],
            ['id' => 'quickActions', 'width' => 1, 'visible' => true],
        ];
    }

    /** @return list<array{id:string,width:int,visible:bool}> */
    public static function portalDefaults(): array {
        return [
            ['id' => 'portalSummary', 'width' => 2, 'visible' => true],
            ['id' => 'portalOpen', 'width' => 1, 'visible' => true],
            ['id' => 'portalHistory', 'width' => 1, 'visible' => true],
            ['id' => 'portalPayment', 'width' => 2, 'visible' => true],
        ];
    }

    /** @return array<string,mixed> */
    public function get(int $spaceId): array {
        $role = $this->access->requireFinancialCapability($spaceId, 'workspace.read');
        $value = $this->config->getUserValue($this->uid(), self::APP, self::key($spaceId), '');
        $own = $value === '' ? null : self::decode($value, self::IDS, self::defaults());
        return ['widgets' => $own ?? $this->profileSet($spaceId, $role) ?? self::defaults()];
    }

    /** @param list<mixed> $widgets
     *  @return array<string,mixed>
     */
    public function save(int $spaceId, array $widgets): array {
        $this->access->requireFinancialCapability($spaceId, 'dashboard.configure');
        self::validate($widgets, self::IDS);
        $this->config->setUserValue($this->uid(), self::APP, self::key($spaceId),
            json_encode($widgets, JSON_THROW_ON_ERROR));
        return ['widgets' => $widgets];
    }

    /** Drops the caller's own layout: the home falls back to the set of their role, else the defaults.
     *  @return array<string,mixed> */
    public function reset(int $spaceId): array {
        $role = $this->access->requireFinancialCapability($spaceId, 'dashboard.configure');
        $this->config->deleteUserValue($this->uid(), self::APP, self::key($spaceId));
        return ['widgets' => $this->profileSet($spaceId, $role) ?? self::defaults()];
    }

    /** @return array{profiles:list<array{profile:string,widgets:list<array{id:string,width:int,visible:bool}>,isDefault:bool}>} */
    public function profiles(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.configure');
        return $this->profileView($spaceId);
    }

    /**
     * @param list<mixed> $widgets
     * @return array{profiles:list<array{profile:string,widgets:list<array{id:string,width:int,visible:bool}>,isDefault:bool}>}
     */
    public function saveProfile(int $spaceId, string $profile, array $widgets): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.configure');
        self::requireProfile($profile);
        self::validate($widgets, $profile === 'portal' ? self::PORTAL_IDS : self::IDS);
        // One lazy value per profile: saving one profile never rewrites another, and nothing is preloaded.
        $this->appConfig->setValueString(self::APP, self::profileKey($spaceId, $profile),
            json_encode($widgets, JSON_THROW_ON_ERROR), lazy: true);
        return $this->profileView($spaceId);
    }

    /** @return array{profiles:list<array{profile:string,widgets:list<array{id:string,width:int,visible:bool}>,isDefault:bool}>} */
    public function resetProfile(int $spaceId, string $profile): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.configure');
        self::requireProfile($profile);
        $this->appConfig->deleteKey(self::APP, self::profileKey($spaceId, $profile));
        return $this->profileView($spaceId);
    }

    /**
     * The portal widget set of a workspace, for a caller whose portal access was already checked.
     *
     * @return list<array{id:string,width:int,visible:bool}>
     */
    public function portalSet(int $spaceId): array {
        return $this->profileSet($spaceId, 'portal') ?? self::portalDefaults();
    }

    /** @return ?list<array{id:string,width:int,visible:bool}> */
    private function profileSet(int $spaceId, string $profile): ?array {
        if (!in_array($profile, self::PROFILES, true)) {
            return null;
        }
        $value = $this->appConfig->getValueString(self::APP, self::profileKey($spaceId, $profile), '', lazy: true);
        // A missing, corrupt or older-registry set never breaks a home: it falls back to the defaults.
        return $value === '' ? null : ($profile === 'portal' ? self::decode($value, self::PORTAL_IDS, self::portalDefaults())
            : self::decode($value, self::IDS, self::defaults()));
    }

    /** @return array{profiles:list<array{profile:string,widgets:list<array{id:string,width:int,visible:bool}>,isDefault:bool}>} */
    private function profileView(int $spaceId): array {
        $out = [];
        foreach (self::PROFILES as $profile) {
            $set = $this->profileSet($spaceId, $profile);
            $out[] = ['profile' => $profile, 'widgets' => $set ?? ($profile === 'portal'
                ? self::portalDefaults() : self::defaults()), 'isDefault' => $set === null];
        }
        return ['profiles' => $out];
    }

    private static function requireProfile(string $profile): void {
        if (!in_array($profile, self::PROFILES, true)) {
            throw new DomainException('invalid_dashboard_profile');
        }
    }

    private static function key(int $spaceId): string {
        return 'dashboard_layout_v1_' . $spaceId;
    }

    private static function profileKey(int $spaceId, string $profile): string {
        return 'dashboard_profile_v1_' . $spaceId . '_' . $profile;
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) throw new DomainException('authentication_required');
        return $uid;
    }

    /**
     * A stored set. One saved before a widget joined the registry gets that widget appended as the defaults
     * have it, so a new widget shows up without dropping the saved arrangement.
     *
     * @param list<string> $ids
     * @param list<array{id:string,width:int,visible:bool}> $defaults
     * @return ?list<array{id:string,width:int,visible:bool}>
     */
    private static function decode(string $value, array $ids, array $defaults): ?array {
        try {
            $decoded = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
            if (is_array($decoded) && array_is_list($decoded)) {
                $saved = array_map(static fn (mixed $item): mixed => is_array($item) ? ($item['id'] ?? null) : null, $decoded);
                foreach ($defaults as $widget) {
                    if (!in_array($widget['id'], $saved, true)) {
                        $decoded[] = $widget;
                    }
                }
            }
            self::validate($decoded, $ids);
            return $decoded;
        } catch (\Throwable) {
            // An incompatible persisted layout cannot cause a dashboard outage.
            return null;
        }
    }

    /** @param list<string> $ids */
    private static function validate(mixed $widgets, array $ids): void {
        if (!is_array($widgets) || !array_is_list($widgets) || count($widgets) !== count($ids)) {
            throw new DomainException('invalid_dashboard_layout');
        }
        $seen = [];
        $anyVisible = false;
        foreach ($widgets as $item) {
            if (!is_array($item) || count($item) !== 3
                || !isset($item['id'], $item['width'], $item['visible'])
                || !is_string($item['id']) || !in_array($item['id'], $ids, true)
                || isset($seen[$item['id']])
                || !is_int($item['width']) || !in_array($item['width'], [1,2], true)
                || !is_bool($item['visible'])) {
                throw new DomainException('invalid_dashboard_layout');
            }
            $seen[$item['id']] = true;
            $anyVisible = $anyVisible || $item['visible'];
        }
        if (!$anyVisible) throw new DomainException('invalid_dashboard_layout');
    }
}
