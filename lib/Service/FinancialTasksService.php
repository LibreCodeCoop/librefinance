<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\AppInfo\Application;
use OCA\LibreFinance\Domain\Banking\PaymentBatchPolicy;
use OCA\LibreFinance\Domain\Banking\PaymentBatchService;
use OCA\LibreFinance\Domain\Obligations\RecurrenceRule;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * What needs the current person's attention in the workspaces they chose:
 * payment batches they may approve, overdue payables and receivables and those
 * due soon. Read-only. Access is checked again on every read, so a workspace
 * the person can no longer open disappears even while it stays in the choice.
 */
class FinancialTasksService {
    private const CONFIG_KEY = 'dashboard_tasks';
    private const OBLIGATIONS = 'librefinance_obligations';
    private const BANKING = 'librefinance_banking';
    public const MAX_SPACES = 20;
    public const DAYS_AHEAD = [0, 3, 7, 15, 30];
    public const DEFAULT_DAYS = 7;
    /** Submitted batches looked at per read, so a long queue stays cheap. */
    private const MAX_BATCHES = 20;

    public function __construct(
        private AccessService $access,
        private FinanceApi $finance,
        private PaymentBatchService $batches,
        private BusinessClock $clock,
        private IDBConnection $db,
        private IConfig $config,
    ) {}

    /** @return array{spaces:list<array{spaceId:int,name:string,enabled:bool}>,showAmounts:bool,daysAhead:int} */
    public function settings(): array {
        $stored = $this->stored($this->access->uid());
        return ['spaces' => array_map(static fn(array $s): array => ['spaceId' => (int)$s['id'],
                'name' => (string)$s['name'], 'enabled' => in_array((int)$s['id'], $stored['spaceIds'], true)],
            $this->access->accessibleSpaces()),
            'showAmounts' => $stored['showAmounts'], 'daysAhead' => $stored['daysAhead']];
    }

    /**
     * @param array<mixed> $spaceIds
     * @return array{spaces:list<array{spaceId:int,name:string,enabled:bool}>,showAmounts:bool,daysAhead:int}
     */
    public function save(array $spaceIds, bool $showAmounts, int $daysAhead): array {
        $uid = $this->access->uid();
        if (!in_array($daysAhead, self::DAYS_AHEAD, true)) {
            throw new DomainException('invalid_days_ahead');
        }
        if (!array_is_list($spaceIds) || count($spaceIds) > self::MAX_SPACES
            || array_filter($spaceIds, static fn(mixed $id): bool => !is_int($id) || $id < 1) !== []) {
            throw new DomainException('invalid_space_selection');
        }
        $ids = array_values(array_unique($spaceIds));
        foreach ($ids as $id) {
            $this->access->requireFinancialCapability($id, 'workspace.read');
        }
        $this->config->setUserValue($uid, Application::APP_ID, self::CONFIG_KEY, json_encode(
            ['spaceIds' => $ids, 'showAmounts' => $showAmounts, 'daysAhead' => $daysAhead], JSON_THROW_ON_ERROR));
        return $this->settings();
    }

    /** Whether the person chose at least one workspace. */
    public function configured(): bool {
        return $this->stored($this->access->uid())['spaceIds'] !== [];
    }

    /**
     * The tasks that matter most, at most $limit: approvals waiting for the
     * person take up to half of the list, then titles by due date.
     *
     * @return list<array{type:'approval'|'overdue'|'due',id:int,spaceId:int,spaceName:string,kind:string,label:string,reference:string,date:string,amount:?string}>
     */
    public function tasks(int $limit): array {
        $stored = $this->stored($this->access->uid());
        $spaces = [];
        if ($stored['spaceIds'] !== []) {
            foreach ($this->access->accessibleSpaces() as $space) {
                if (in_array((int)$space['id'], $stored['spaceIds'], true)) {
                    $spaces[(int)$space['id']] = (string)$space['name'];
                }
            }
        }
        if ($spaces === [] || $limit < 1) {
            return [];
        }
        $approvals = $this->approvals($spaces, $stored['showAmounts'], $limit);
        $titles = $this->titles($spaces, $stored['daysAhead'], $stored['showAmounts'], $limit);
        return self::prioritize($approvals, $titles, $limit);
    }

    /**
     * Approvals first, but never more than half of the list while titles wait.
     *
     * @template T
     * @param list<T> $approvals
     * @param list<T> $titles
     * @return list<T>
     */
    public static function prioritize(array $approvals, array $titles, int $limit): array {
        $approvals = array_slice($approvals, 0, max(intdiv($limit + 1, 2), $limit - count($titles)));
        return array_slice(array_merge($approvals, $titles), 0, $limit);
    }

    /**
     * @param array<int,string> $spaces
     * @return list<array{type:'approval'|'overdue'|'due',id:int,spaceId:int,spaceName:string,kind:string,label:string,reference:string,date:string,amount:?string}>
     */
    private function approvals(array $spaces, bool $showAmounts, int $limit): array {
        $allowed = $this->allowed(array_keys($spaces), self::BANKING, 'payments.approve');
        if ($allowed === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        // A batch has the currency of its bank connection.
        $q->select('b.*', 'c.currency')->from('lf_payment_batches', 'b')
            ->leftJoin('b', 'lfb_connections', 'c', 'c.id = b.connection_id AND c.space_id = b.space_id')
            ->where($q->expr()->in('b.space_id', $q->createNamedParameter($allowed, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->eq('b.status', $q->createNamedParameter(PaymentBatchPolicy::PENDING_APPROVAL)))
            ->orderBy('b.scheduled_at', 'ASC')->addOrderBy('b.id', 'ASC')->setMaxResults(self::MAX_BATCHES);
        $uid = $this->access->uid();
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $batch) {
            $spaceId = (int)$batch['space_id'];
            $rule = $this->batches->effectiveRule($spaceId, (int)$batch['connection_id']);
            if (!PaymentBatchPolicy::mayApprove($rule, $uid, (string)$batch['prepared_by'],
                $this->batches->approvers($batch))) {
                continue;
            }
            $out[] = ['type' => 'approval', 'id' => (int)$batch['id'], 'spaceId' => $spaceId,
                'spaceName' => $spaces[$spaceId], 'kind' => 'payable', 'label' => (string)$batch['description'],
                'reference' => '', 'date' => $this->clock->dateOf((int)$batch['scheduled_at'], $spaceId),
                'amount' => $showAmounts
                    ? CalendarFeedService::money((int)$batch['total_cents'], (string)($batch['currency'] ?? '')) : null];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * @param array<int,string> $spaces
     * @return list<array{type:'approval'|'overdue'|'due',id:int,spaceId:int,spaceName:string,kind:string,label:string,reference:string,date:string,amount:?string}>
     */
    private function titles(array $spaces, int $daysAhead, bool $showAmounts, int $limit): array {
        $allowed = $this->allowed(array_keys($spaces), self::OBLIGATIONS, 'obligations.read');
        if ($allowed === []) {
            return [];
        }
        // Every workspace counts days in its own calendar.
        $today = [];
        $through = [];
        foreach ($allowed as $id) {
            $today[$id] = $this->clock->today($id);
            $through[$id] = RecurrenceRule::plusDays($today[$id], $daysAhead);
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'space_id', 'kind', 'reference', 'description', 'amount_minor', 'paid_minor', 'currency', 'due_on')
            ->from('lfob_obligations')
            ->where($q->expr()->in('space_id', $q->createNamedParameter($allowed, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(['open', 'partial'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->gt('amount_minor', 'paid_minor'))
            ->andWhere($q->expr()->lte('due_on', $q->createNamedParameter(max($through))))
            ->orderBy('due_on', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults($limit);
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $spaceId = (int)$row['space_id'];
            $date = (string)$row['due_on'];
            if ($date > $through[$spaceId]) {
                continue;
            }
            $out[] = ['type' => $date < $today[$spaceId] ? 'overdue' : 'due', 'id' => (int)$row['id'],
                'spaceId' => $spaceId, 'spaceName' => $spaces[$spaceId],
                'kind' => $row['kind'] === 'payable' ? 'payable' : 'receivable', 'label' => (string)$row['description'],
                'reference' => (string)$row['reference'], 'date' => $date,
                'amount' => $showAmounts ? CalendarFeedService::money(
                    (int)$row['amount_minor'] - (int)$row['paid_minor'], (string)$row['currency']) : null];
        }
        return $out;
    }

    /**
     * Workspaces where the person may do $capability now, with the module on.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function allowed(array $ids, string $module, string $capability): array {
        return array_values(array_filter($ids, function (int $id) use ($module, $capability): bool {
            try {
                $this->finance->requireModuleCapability($id, $module, $capability);
                return true;
            } catch (DomainException) {
                return false;
            }
        }));
    }

    /** @return array{spaceIds:list<int>,showAmounts:bool,daysAhead:int} */
    private function stored(string $uid): array {
        return self::decode($this->config->getUserValue($uid, Application::APP_ID, self::CONFIG_KEY, ''));
    }

    /**
     * A stored choice; anything missing or invalid falls back to the private
     * default: no workspace and no amounts.
     *
     * @return array{spaceIds:list<int>,showAmounts:bool,daysAhead:int}
     */
    public static function decode(string $json): array {
        $value = json_decode($json, true);
        $value = is_array($value) ? $value : [];
        $ids = is_array($value['spaceIds'] ?? null) ? $value['spaceIds'] : [];
        return [
            'spaceIds' => array_slice(array_values(array_filter($ids, static fn(mixed $id): bool => is_int($id) && $id > 0)),
                0, self::MAX_SPACES),
            'showAmounts' => ($value['showAmounts'] ?? false) === true,
            'daysAhead' => in_array($value['daysAhead'] ?? null, self::DAYS_AHEAD, true)
                ? $value['daysAhead'] : self::DEFAULT_DAYS,
        ];
    }
}
