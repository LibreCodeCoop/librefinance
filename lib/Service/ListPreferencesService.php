<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\IConfig;
use OCP\IUserSession;

/**
 * Each user's own choices for the list tables: visible columns and their
 * order, the sort, and the applied filters of each workspace (the list's
 * query string). Kept in the Nextcloud per-user app config, so they follow
 * the account to any browser. They only arrange what the user already reads:
 * every list request is still authorized on its own.
 */
final class ListPreferencesService {
    private const APP = 'librefinance';
    private const KEY = 'list_preferences';
    public const LISTS = ['activity', 'invoices', 'contacts'];
    private const MAX_COLUMNS = 40;
    private const MAX_SPACES = 20;
    private const MAX_FILTERS_LENGTH = 2000;
    private const NAME = '/^[a-zA-Z][a-zA-Z0-9_]{0,39}$/D';

    public function __construct(private AccessService $access, private IConfig $config,
        private IUserSession $session) {}

    /**
     * The caller's preferences of every list. A missing or corrupt value is
     * an empty set: a list then shows its defaults.
     *
     * @return array{lists:array<string,array{columns:list<array{key:string,visible:bool}>,sortKey:string,sortDirection:string,filters:array<string,string>}>}
     */
    public function all(): array {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            return ['lists' => []];
        }
        return ['lists' => $this->stored($uid)];
    }

    /**
     * Replaces one list's columns and sort, and its filters in one workspace.
     *
     * @param list<mixed> $columns
     * @return array{lists:array<string,array{columns:list<array{key:string,visible:bool}>,sortKey:string,sortDirection:string,filters:array<string,string>}>}
     */
    public function save(string $list, array $columns, string $sortKey, string $sortDirection,
        int $spaceId, string $filters): array {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            throw new DomainException('authentication_required');
        }
        if (!in_array($list, self::LISTS, true)) {
            throw new DomainException('invalid_list');
        }
        $columns = self::columns($columns);
        if (($sortKey !== '' && !preg_match(self::NAME, $sortKey))
            || !in_array($sortDirection, ['asc', 'desc'], true)) {
            throw new DomainException('invalid_list_sort');
        }
        if ($spaceId < 0 || strlen($filters) > self::MAX_FILTERS_LENGTH
            || preg_match('/[\x00-\x1f\x7f]/', $filters)) {
            throw new DomainException('invalid_list_filters');
        }
        if ($spaceId > 0) {
            $this->access->requireFinancialCapability($spaceId, 'workspace.read');
        }
        $lists = $this->stored($uid);
        $spaces = $lists[$list]['filters'] ?? [];
        if ($spaceId > 0) {
            // The workspace saved last goes to the end; the oldest leave first.
            unset($spaces[(string)$spaceId]);
            if ($filters !== '') {
                $spaces[(string)$spaceId] = $filters;
            }
            $spaces = array_slice($spaces, -self::MAX_SPACES, null, true);
        }
        $lists[$list] = ['columns' => $columns, 'sortKey' => $sortKey, 'sortDirection' => $sortDirection,
            'filters' => $spaces];
        $this->config->setUserValue($uid, self::APP, self::KEY, json_encode($lists, JSON_THROW_ON_ERROR));
        return ['lists' => $lists];
    }

    /** @return array<string,array{columns:list<array{key:string,visible:bool}>,sortKey:string,sortDirection:string,filters:array<string,string>}> */
    private function stored(string $uid): array {
        $value = $this->config->getUserValue($uid, self::APP, self::KEY, '');
        $decoded = $value === '' ? null : json_decode($value, true);
        $lists = [];
        foreach (is_array($decoded) ? $decoded : [] as $list => $entry) {
            if (!in_array($list, self::LISTS, true) || !is_array($entry)) {
                continue;
            }
            try {
                $columns = self::columns(is_array($entry['columns'] ?? null) ? $entry['columns'] : []);
            } catch (DomainException) {
                $columns = [];
            }
            $sortKey = is_string($entry['sortKey'] ?? null) && preg_match(self::NAME, $entry['sortKey'])
                ? $entry['sortKey'] : '';
            $filters = [];
            foreach (is_array($entry['filters'] ?? null) ? $entry['filters'] : [] as $space => $query) {
                if (preg_match('/^[1-9][0-9]{0,17}$/D', (string)$space) && is_string($query)
                    && strlen($query) <= self::MAX_FILTERS_LENGTH) {
                    $filters[(string)$space] = $query;
                }
            }
            $lists[$list] = ['columns' => $columns, 'sortKey' => $sortKey,
                'sortDirection' => ($entry['sortDirection'] ?? '') === 'desc' ? 'desc' : 'asc',
                'filters' => $filters];
        }
        return $lists;
    }

    /**
     * @param array<mixed> $columns
     * @return list<array{key:string,visible:bool}>
     */
    private static function columns(array $columns): array {
        if (count($columns) > self::MAX_COLUMNS || !array_is_list($columns)) {
            throw new DomainException('invalid_list_columns');
        }
        $out = [];
        foreach ($columns as $column) {
            if (!is_array($column) || !is_string($column['key'] ?? null) || !preg_match(self::NAME, $column['key'])
                || !is_bool($column['visible'] ?? null) || isset($out[$column['key']])) {
                throw new DomainException('invalid_list_columns');
            }
            $out[$column['key']] = ['key' => $column['key'], 'visible' => $column['visible']];
        }
        return array_values($out);
    }
}
