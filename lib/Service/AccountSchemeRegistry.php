<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use OCA\LibreFinance\Domain\Accounting\CustomAccountScheme;
use OCA\LibreFinance\PublicAPI\AccountSchemeInterface;
use OCA\LibreFinance\PublicAPI\RegisterAccountSchemesEvent;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Installed account code schemes: the built-in custom scheme plus those that
 * enabled apps register through RegisterAccountSchemesEvent.
 */
class AccountSchemeRegistry {
    private const ID_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/D';

    /** @var array<string, AccountSchemeInterface>|null */
    private ?array $cache = null;

    public function __construct(
        private IEventDispatcher $events,
        private IAppManager $apps,
        private CustomAccountScheme $custom,
    ) {}

    /** @return array<string, AccountSchemeInterface> keyed by scheme id, sorted by id */
    public function all(): array {
        if ($this->cache === null) {
            $event = new RegisterAccountSchemesEvent();
            $this->events->dispatchTyped($event);
            $this->cache = self::evaluate(
                [$this->custom, ...$event->schemes()],
                fn (string $appId): bool => $appId === 'librefinance' || $this->apps->isEnabledForUser($appId),
                $event->overflowed(),
            );
        }
        return $this->cache;
    }

    public function get(string $id): ?AccountSchemeInterface {
        return $this->all()[$id] ?? null;
    }

    /**
     * Pure classification. The built-in custom id is reserved. Duplicated ids
     * refuse every claimant; invalid ids
     * and schemes of disabled apps are dropped; an overflow keeps only the
     * built-in custom scheme.
     *
     * @param list<AccountSchemeInterface> $schemes
     * @param callable(string):bool $appEnabled
     * @return array<string, AccountSchemeInterface>
     */
    public static function evaluate(array $schemes, callable $appEnabled, bool $overflowed): array {
        $byId = [];
        $count = [];
        foreach ($schemes as $scheme) {
            $id = $scheme->id();
            if (preg_match(self::ID_PATTERN, $id) !== 1) {
                continue;
            }
            // The built-in id is reserved: another app cannot claim or shadow it.
            if ($id === CustomAccountScheme::ID && !($scheme instanceof CustomAccountScheme)) {
                continue;
            }
            $count[$id] = ($count[$id] ?? 0) + 1;
            $byId[$id] = $scheme;
        }
        $result = [];
        foreach ($byId as $id => $scheme) {
            if ($count[$id] !== 1 || ($overflowed && $id !== CustomAccountScheme::ID)) {
                continue;
            }
            if (!$appEnabled($scheme->appId())) {
                continue;
            }
            $result[$id] = $scheme;
        }
        ksort($result, SORT_STRING);
        return $result;
    }
}
