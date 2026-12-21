<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use OCA\LibreFinance\PublicAPI\FiscalDocumentSourceInterface;
use OCA\LibreFinance\PublicAPI\RegisterFiscalDocumentSourcesEvent;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Fiscal document sources that enabled apps register through
 * RegisterFiscalDocumentSourcesEvent. Core ships none.
 */
class FiscalDocumentSourceRegistry {
    private const ID_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/D';

    /** @var array<string, FiscalDocumentSourceInterface>|null */
    private ?array $cache = null;

    public function __construct(
        private IEventDispatcher $events,
        private IAppManager $apps,
    ) {}

    /** @return array<string, FiscalDocumentSourceInterface> keyed by source id, sorted by id */
    public function all(): array {
        if ($this->cache === null) {
            $event = new RegisterFiscalDocumentSourcesEvent();
            $this->events->dispatchTyped($event);
            $this->cache = self::evaluate(
                $event->sources(),
                fn (string $appId): bool => $this->apps->isEnabledForUser($appId),
                $event->overflowed(),
            );
        }
        return $this->cache;
    }

    public function get(string $id): ?FiscalDocumentSourceInterface {
        return $this->all()[$id] ?? null;
    }

    /**
     * Pure classification: duplicated ids refuse every claimant; invalid ids
     * and sources of disabled apps are dropped; an overflow drops all.
     *
     * @param list<FiscalDocumentSourceInterface> $sources
     * @param callable(string):bool $appEnabled
     * @return array<string, FiscalDocumentSourceInterface>
     */
    public static function evaluate(array $sources, callable $appEnabled, bool $overflowed): array {
        if ($overflowed) {
            return [];
        }
        $byId = [];
        $count = [];
        foreach ($sources as $source) {
            $id = $source->id();
            if (preg_match(self::ID_PATTERN, $id) !== 1) {
                continue;
            }
            $count[$id] = ($count[$id] ?? 0) + 1;
            $byId[$id] = $source;
        }
        $result = [];
        foreach ($byId as $id => $source) {
            if ($count[$id] === 1 && $appEnabled($source->appId())) {
                $result[$id] = $source;
            }
        }
        ksort($result, SORT_STRING);
        return $result;
    }
}
