<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Service;

use DomainException;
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
    public const PORTAL_IDS = ['portalSummary', 'portalOpen', 'portalHistory'];
    public const ROLE_PROFILES = ['viewer', 'auditor', 'operator', 'manager', 'owner'];
    public const PROFILES = [...self::ROLE_PROFILES, 'portal'];

    public function __construct(private AccessService $access, private IConfig $config,
        private IUserSession $session) {}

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
        ];
    }

    /** @return array<string,mixed> */
    public function get(int $spaceId): array {
        $role = $this->access->requireFinancialCapability($spaceId, 'workspace.read');
        $value = $this->config->getUserValue($this->uid(), self::APP, self::key($spaceId), '');
        $own = $value === '' ? null : self::decode($value, self::IDS);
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
        $sets = $this->storedSets($spaceId);
        $sets[$profile] = $widgets;
        $this->config->setAppValue(self::APP, self::profileKey($spaceId), json_encode($sets, JSON_THROW_ON_ERROR));
        return $this->profileView($spaceId);
    }

    /** @return array{profiles:list<array{profile:string,widgets:list<array{id:string,width:int,visible:bool}>,isDefault:bool}>} */
    public function resetProfile(int $spaceId, string $profile): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.configure');
        self::requireProfile($profile);
        $sets = $this->storedSets($spaceId);
        unset($sets[$profile]);
        if ($sets === []) {
            $this->config->deleteAppValue(self::APP, self::profileKey($spaceId));
        } else {
            $this->config->setAppValue(self::APP, self::profileKey($spaceId), json_encode($sets, JSON_THROW_ON_ERROR));
        }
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
        $set = $this->storedSets($spaceId)[$profile] ?? null;
        if (!is_array($set)) {
            return null;
        }
        try {
            self::validate($set, $profile === 'portal' ? self::PORTAL_IDS : self::IDS);
            return $set;
        } catch (DomainException) {
            // A set saved under an older registry never breaks a home: it falls back to the defaults.
            return null;
        }
    }

    /** @return array<string,mixed> */
    private function storedSets(int $spaceId): array {
        $value = $this->config->getAppValue(self::APP, self::profileKey($spaceId), '');
        if ($value === '') {
            return [];
        }
        try {
            $sets = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($sets) ? array_intersect_key($sets, array_flip(self::PROFILES)) : [];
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

    private static function profileKey(int $spaceId): string {
        return 'dashboard_profiles_v1_' . $spaceId;
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) throw new DomainException('authentication_required');
        return $uid;
    }

    /**
     * @param list<string> $ids
     * @return ?list<array{id:string,width:int,visible:bool}>
     */
    private static function decode(string $value, array $ids): ?array {
        try {
            $decoded = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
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
