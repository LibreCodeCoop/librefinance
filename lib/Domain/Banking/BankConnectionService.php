<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCA\LibreFinance\Service\GovernanceService;
use OCA\LibreFinance\Service\SaasPolicyRuntimeGate;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserSession;

/**
 * Generic lifecycle of a workspace/account/provider scoped bank connection.
 *
 * Only a validated secret REFERENCE is stored. This slice never calls a bank,
 * never schedules a synchronization and never resolves a credential.
 *
 * FUTURE WORKER BOUNDARY (docs/MODULES.md): a scheduled worker runs as its own
 * dedicated service actor, never as a user, and obtains work only through
 * executionContext(). A connection that is paused, revoked, whose app is
 * disabled or whose account no longer matches yields NO context. The provider
 * transport resolves the secret from the reference in a server-side vault; no
 * credential ever reaches an HTTP response or the browser.
 */
class BankConnectionService {
    private const MODULE = 'librefinance_banking';
    private const PAGE = 50;
    private const EVENT_PAGE = 100;

    public function __construct(
        private FinanceApi $finance,
        private IDBConnection $db,
        private IUserSession $session,
        private BankProviderRegistry $providers,
        private AccountReferenceGuard $accountGuard,
        private SaasPolicyRuntimeGate $policies,
        private GovernanceService $governance,
        private ?IJobList $jobs = null,
        private ?IGroupManager $groups = null,
    ) {}

    /**
     * Session-free workspace lifecycle gate for the scheduled path, mirroring
     * AccessService::requireRole(): the workspace must exist and not be
     * archived and, when bound to a SaaS environment, the instance must enable
     * environments and managed mode, the binding must be confirmed and the
     * environment and its group must be active.
     */
    private function spaceLifecycleActive(int $spaceId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('archived')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $space = $q->executeQuery()->fetchAssociative();
        if ($space === false || (bool)$space['archived']) {
            return false;
        }
        // Same flag the manual gate reads (ModuleService::enabledInSpace): a
        // workspace that turned the banking module off stops scheduled work
        // too; no row means enabled. Re-enabling resumes from the checkpoint.
        $q = $this->db->getQueryBuilder();
        $q->select('enabled')->from('lf_module_flags')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('module_id', $q->createNamedParameter(self::MODULE)));
        $flag = $q->executeQuery()->fetchAssociative();
        if ($flag !== false && !(bool)$flag['enabled']) {
            return false;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('es.review_state', 'e.status AS environment_status', 'g.state AS group_state', 'g.group_gid')
            ->from('lf_environment_spaces', 'es')
            ->leftJoin('es', 'lf_environments', 'e', 'e.id = es.environment_id')
            ->leftJoin('es', 'lf_environment_groups', 'g', 'g.environment_id = es.environment_id')
            ->where($q->expr()->eq('es.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $scope = $q->executeQuery()->fetchAssociative();
        if ($scope === false) {
            // No SaaS binding: a legacy governance-bound workspace stays
            // eligible only while governance is on and its group still exists
            // (the manual path refuses callers once the group is gone). There
            // is deliberately no instance-admin override for unattended work.
            // An unbound workspace (empty gid) is eligible only while managed
            // mode is off, as the manual gate refuses it once governance is on.
            $q = $this->db->getQueryBuilder();
            $q->select('governance_gid')->from('lf_spaces')
                ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            $gid = $q->executeQuery()->fetchOne();
            if ($gid === false || $gid === null || $gid === '') {
                return !$this->governance->enabled();
            }
            return $this->governance->enabled()
                && $this->groups !== null
                && $this->groups->groupExists((string)$gid);
        }
        return $this->policies->instance('environments.enabled')['effectiveValue'] === true
            && ($scope['review_state'] ?? null) === 'confirmed'
            && $this->governance->enabled()
            && (string)($scope['environment_status'] ?? '') === 'active'
            && (string)($scope['group_state'] ?? '') === 'active'
            // A group deleted while the app was disabled keeps group_state
            // 'active'; the manual gate refuses it, so fail closed here too.
            && (string)($scope['group_gid'] ?? '') !== ''
            && $this->groups !== null
            && $this->groups->groupExists((string)$scope['group_gid']);
    }

    /** @return array<string,mixed> */
    public function list(int $spaceId, int $afterId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_connections')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(self::PAGE + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        $names = $rows === [] ? [] : $this->providers->names();
        $connections = array_map(fn(array $row): array => $this->present($row, $names), $rows);
        return ['connections' => $connections,
            'nextAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    /**
     * Connection plus one bounded page of its audit events (oldest first). Send
     * nextEventAfterId as afterEventId until it is null to read every event.
     *
     * @return array<string,mixed>
     */
    public function get(int $spaceId, int $connectionId, int $afterEventId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        if ($afterEventId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $row = $this->find($spaceId, $connectionId);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_connection_events')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterEventId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(self::EVENT_PAGE + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::EVENT_PAGE;
        $rows = array_slice($rows, 0, self::EVENT_PAGE);
        $events = [];
        foreach ($rows as $event) {
            $events[] = ['id' => (int)$event['id'], 'connectionId' => (int)$event['connection_id'],
                'action' => (string)$event['action'],
                'fromStatus' => $event['from_status'] === null ? null : (string)$event['from_status'],
                'toStatus' => (string)$event['to_status'], 'version' => (int)$event['version'],
                'actorUid' => (string)$event['actor_uid'], 'occurredAt' => (int)$event['occurred_at']];
        }
        return ['connection' => $this->present($row), 'events' => $events,
            'nextEventAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    /** @return array<string,mixed> */
    public function create(int $spaceId, int $bankAccountId, string $providerId, string $currency,
        string $credentialReference, ?string $providerAccountRef = null): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.manage');
        $uid = $this->uid();
        if ($providerAccountRef !== null
            && !preg_match(BankConnectionContext::PROVIDER_ACCOUNT_REF_PATTERN, $providerAccountRef)) {
            // Shape check precedes every lookup; the rejected value is deliberately not echoed.
            throw new DomainException('invalid_provider_account_ref');
        }
        $provider = $this->providers->provider($providerId);
        if ($provider === null || !$this->providers->isEnabledForCurrentUser($provider->appId())) {
            throw new DomainException('bank_provider_unavailable');
        }
        $account = $this->account($spaceId, $bankAccountId);
        if ($account['currency'] !== $currency) {
            throw new DomainException('connection_currency_mismatch');
        }
        try {
            // The reference must be exactly the one derived for THIS workspace,
            // account and provider: a foreign or raw-credential value is rejected.
            new BankConnectionContext($spaceId, $bankAccountId, $providerId, $currency, $credentialReference);
        } catch (InvalidArgumentException) {
            throw new DomainException('invalid_credential_reference');
        }
        $now = time();
        $key = self::activeKey($spaceId, $bankAccountId, $providerId);
        $this->db->beginTransaction();
        try {
            // Serializes with account deactivation and rejects an inactive account.
            if ($this->accountGuard->reserve($spaceId, $bankAccountId, true) !== $currency) {
                throw new DomainException('connection_currency_mismatch');
            }
            $live = $this->db->getQueryBuilder();
            $live->select('id')->from('lfb_connections')
                ->where($live->expr()->eq('active_key', $live->createNamedParameter($key)));
            if ($live->executeQuery()->fetchOne() !== false) {
                throw new DomainException('connection_duplicate_active');
            }
            $q = $this->db->getQueryBuilder();
            $q->insert('lfb_connections')->values([
                'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'bank_account_id' => $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT),
                'provider_id' => $q->createNamedParameter($providerId),
                'app_id' => $q->createNamedParameter($provider->appId()),
                'currency' => $q->createNamedParameter($currency),
                'credential_reference' => $q->createNamedParameter($credentialReference),
                'provider_account_ref' => $providerAccountRef === null
                    ? $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
                    : $q->createNamedParameter($providerAccountRef),
                'status' => $q->createNamedParameter('active'),
                'active_key' => $q->createNamedParameter($key),
                'version' => $q->createNamedParameter(1, IQueryBuilder::PARAM_INT),
                'created_by' => $q->createNamedParameter($uid),
                'updated_by' => $q->createNamedParameter($uid),
                'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            ]);
            try {
                $q->executeStatement();
            } catch (DbException $e) {
                // A concurrent creator won the unique live-binding key.
                if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    throw new DomainException('connection_duplicate_active', previous: $e);
                }
                throw $e;
            }
            $id = (int)$this->db->lastInsertId('*PREFIX*lfb_connections');
            $this->event($spaceId, $id, 'created', null, 'active', 1, $uid, $now);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->present($this->find($spaceId, $id));
    }

    /** @return array<string,mixed> */
    public function pause(int $spaceId, int $connectionId, int $expectedVersion): array {
        return $this->transition($spaceId, $connectionId, $expectedVersion, 'paused', ['active']);
    }

    /** @return array<string,mixed> */
    public function resume(int $spaceId, int $connectionId, int $expectedVersion): array {
        return $this->transition($spaceId, $connectionId, $expectedVersion, 'active', ['paused']);
    }

    /** @return array<string,mixed> */
    public function revoke(int $spaceId, int $connectionId, int $expectedVersion): array {
        return $this->transition($spaceId, $connectionId, $expectedVersion, 'revoked', ['active', 'paused']);
    }

    /**
     * Opt-in policy of the scheduled catch-up (default disabled). Reuses the
     * optimistic version and the audit event trail; the status never changes.
     *
     * @return array<string,mixed>
     */
    public function setAutoSync(int $spaceId, int $connectionId, bool $enabled, int $expectedVersion): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.manage');
        $uid = $this->uid();
        if ($expectedVersion < 1) {
            throw new DomainException('invalid_connection_version');
        }
        $row = $this->find($spaceId, $connectionId);
        if ((int)$row['version'] !== $expectedVersion) {
            throw new DomainException('connection_version_conflict');
        }
        if ($enabled && (string)$row['status'] === 'revoked') {
            throw new DomainException('connection_state_conflict');
        }
        $now = time();
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->update('lfb_connections')
                ->set('auto_sync', $q->createNamedParameter($enabled ? 1 : 0, IQueryBuilder::PARAM_INT))
                ->set('version', $q->createNamedParameter($expectedVersion + 1, IQueryBuilder::PARAM_INT))
                ->set('updated_by', $q->createNamedParameter($uid))
                ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('version', $q->createNamedParameter($expectedVersion, IQueryBuilder::PARAM_INT)));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('connection_version_conflict');
            }
            $status = (string)$row['status'];
            $this->event($spaceId, $connectionId, $enabled ? 'auto_sync_on' : 'auto_sync_off',
                $status, $status, $expectedVersion + 1, $uid, $now);
            if ($enabled && $this->jobs !== null
                && !$this->jobs->has(\OCA\LibreFinance\BackgroundJob\BankSynchronizationJob::class, null)) {
                // Safety net for clean installs (schema-only migrations skip
                // postSchemaChange): registered inside the transaction so a
                // failure rolls the enrollment back. An existing job is kept.
                $this->jobs->add(\OCA\LibreFinance\BackgroundJob\BankSynchronizationJob::class);
            }
            if ($enabled && $this->jobs !== null
                && !$this->jobs->has(\OCA\LibreFinance\BackgroundJob\PixLiveJob::class, null)) {
                $this->jobs->add(\OCA\LibreFinance\BackgroundJob\PixLiveJob::class);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->present($this->find($spaceId, $connectionId));
    }

    /**
     * Internal, session-free, deterministic cross-workspace keyset scan of
     * opted-in active connections (id ascending). Returns at most $limit
     * (spaceId, connectionId) pairs after $afterId plus a cursor, null when the
     * scan reached the end. Eligibility is still decided by
     * requireExecutionContext() at run time.
     *
     * @return array{items:list<array{spaceId:int,connectionId:int}>,nextAfterId:?int}
     */
    public function scanAutoSync(int $afterId, int $limit): array {
        if ($afterId < 0 || $limit < 1) {
            throw new DomainException('invalid_cursor');
        }
        $items = [];
        $lifecycle = [];
        $cursor = $afterId;
        $more = false;
        $examined = 0;
        // Rows examined (not only returned) are bounded, so filtered scopes
        // cannot turn one execution into an unbounded scan.
        $budget = max(100, $limit * 10);
        $exhausted = false;
        while (true) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'space_id')->from('lfb_connections')
                ->where($q->expr()->eq('auto_sync', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('active')))
                ->andWhere($q->expr()->gt('id', $q->createNamedParameter($cursor, IQueryBuilder::PARAM_INT)))
                ->orderBy('id', 'ASC')->setMaxResults($limit + 1);
            $rows = $q->executeQuery()->fetchAllAssociative();
            foreach ($rows as $r) {
                if ($examined >= $budget) {
                    $exhausted = true;
                    break 2;
                }
                $examined++;
                $rowId = (int)$r['id'];
                $sid = (int)$r['space_id'];
                // Archived or suspended scopes must not consume the page.
                $lifecycle[$sid] ??= $this->spaceLifecycleActive($sid);
                if (!$lifecycle[$sid]) {
                    $cursor = $rowId;
                    continue;
                }
                if (count($items) >= $limit) {
                    $more = true;
                    break 2;
                }
                $cursor = $rowId;
                $items[] = ['spaceId' => $sid, 'connectionId' => $rowId];
            }
            if (count($rows) <= $limit) {
                break;
            }
        }
        // Continue after the last examined row when the budget ended the scan.
        $next = $exhausted ? $cursor : ($more && $items !== [] ? $items[count($items) - 1]['connectionId'] : null);
        return ['items' => $items, 'nextAfterId' => $next];
    }

    /** Current opt-in flag, rechecked by the scheduled catch-up before each window. */
    public function isAutoSyncEnabled(int $spaceId, int $connectionId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('auto_sync')->from('lfb_connections')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)));
        $value = $q->executeQuery()->fetchOne();
        return $value !== false && (int)$value === 1;
    }
    /**
     * The only way a future worker may obtain a BankConnectionContext. Needs no
     * user session: the worker's own service actor is authorized by the job
     * wiring, not by impersonating a workspace member. Returns null (no
     * execution) unless the connection is active, its owning app is enabled,
     * the provider is still registered and the account still matches.
     */
    public function executionContext(int $spaceId, int $connectionId): ?BankConnectionContext {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_connections')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false || $row['status'] !== 'active') {
            return null;
        }
        $provider = $this->providers->provider((string)$row['provider_id']);
        if ($provider === null || $provider->appId() !== (string)$row['app_id']
            || !$this->providers->isEnabled($provider->appId())) {
            return null;
        }
        try {
            $account = $this->account($spaceId, (int)$row['bank_account_id'], true);
            if ($account['currency'] !== (string)$row['currency']) {
                return null;
            }
            return new BankConnectionContext($spaceId, (int)$row['bank_account_id'],
                (string)$row['provider_id'], (string)$row['currency'], (string)$row['credential_reference'],
                ($row['provider_account_ref'] ?? null) === null ? null : (string)$row['provider_account_ref']);
        } catch (DomainException|InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Session-free gate for the synchronization checkpoint service (#352): the
     * connection must exist in the workspace (connection_not_found) and still
     * yield an execution context (sync_connection_inactive: paused, revoked,
     * app disabled, provider gone, account or currency mismatch). No write
     * happens before this passes, and no credential is read or returned.
     */
    public function requireExecutionContext(int $spaceId, int $connectionId): BankConnectionContext {
        $this->find($spaceId, $connectionId);
        $context = $this->executionContext($spaceId, $connectionId);
        if ($context === null) {
            throw new DomainException('sync_connection_inactive');
        }
        return $context;
    }

    /**
     * Unattended-only gate: the session-free workspace lifecycle check (no
     * instance-admin override) before the regular execution context. Manual
     * runs keep using requireExecutionContext() and their own access rules.
     */
    public function requireScheduledExecutionContext(int $spaceId, int $connectionId): BankConnectionContext {
        $this->find($spaceId, $connectionId);
        if (!$this->spaceLifecycleActive($spaceId)) {
            throw new DomainException('sync_connection_inactive');
        }
        return $this->requireExecutionContext($spaceId, $connectionId);
    }

    /**
     * Read gate (bank.read) for synchronization progress of an existing
     * connection of the workspace, in any lifecycle status.
     */
    public function requireReadableConnection(int $spaceId, int $connectionId): void {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        $this->find($spaceId, $connectionId);
    }

    /**
     * Gate for an explicit, user-triggered synchronization (bank.manage): the
     * connection must exist in the workspace. Whether it may run is decided
     * afterwards by requireExecutionContext(), before any write.
     */
    public function requireSyncTrigger(int $spaceId, int $connectionId): void {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.manage');
        $this->find($spaceId, $connectionId);
    }

    /**
     * @param list<string> $from
     * @return array<string,mixed>
     */
    private function transition(int $spaceId, int $connectionId, int $expectedVersion,
        string $to, array $from): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.manage');
        $uid = $this->uid();
        if ($expectedVersion < 1) {
            throw new DomainException('invalid_connection_version');
        }
        $row = $this->find($spaceId, $connectionId);
        // The prior status recorded in the audit event must belong to the exact
        // version the UPDATE compare-and-swap will require.
        if ((int)$row['version'] !== $expectedVersion) {
            throw new DomainException('connection_version_conflict');
        }
        if ($to === 'active') {
            // Resuming re-validates the owning app; pause and revoke never need it.
            $provider = $this->providers->provider((string)$row['provider_id']);
            if ($provider === null || $provider->appId() !== (string)$row['app_id']
                || !$this->providers->isEnabledForCurrentUser($provider->appId())) {
                throw new DomainException('bank_provider_unavailable');
            }
        }
        $now = time();
        $this->db->beginTransaction();
        try {
            if ($to === 'active'
                && $this->accountGuard->reserve($spaceId, (int)$row['bank_account_id'], true)
                    !== (string)$row['currency']) {
                // Resume needs a still-active account with the stored currency;
                // pause and revoke stay possible for inactive accounts.
                throw new DomainException('connection_currency_mismatch');
            }
            $q = $this->db->getQueryBuilder();
            $q->update('lfb_connections')
                ->set('status', $q->createNamedParameter($to))
                ->set('version', $q->createNamedParameter($expectedVersion + 1, IQueryBuilder::PARAM_INT))
                ->set('updated_by', $q->createNamedParameter($uid))
                ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->set('active_key', $to === 'revoked' ? $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
                    : $q->createNamedParameter(self::activeKey($spaceId,
                        (int)$row['bank_account_id'], (string)$row['provider_id'])))
                ->where($q->expr()->eq('id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('version', $q->createNamedParameter($expectedVersion, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('status', $q->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));
            if ($q->executeStatement() !== 1) {
                // Compare-and-swap lost: classify against the current row.
                $current = $this->find($spaceId, $connectionId);
                throw new DomainException((int)$current['version'] !== $expectedVersion
                    ? 'connection_version_conflict' : 'connection_state_conflict');
            }
            $action = ['paused' => 'paused', 'active' => 'resumed', 'revoked' => 'revoked'][$to];
            $this->event($spaceId, $connectionId, $action, (string)$this->statusBefore($row, $to),
                $to, $expectedVersion + 1, $uid, $now);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->present($this->find($spaceId, $connectionId));
    }

    /** Status the row had when this transition was authorized (single-source states). */
    private function statusBefore(array $row, string $to): string {
        return match ($to) {
            'paused' => 'active',
            'active' => 'paused',
            default => (string)$row['status'],
        };
    }

    /** Last up-to-4 characters only, never more than half of the value. */
    private static function maskAccountRef(mixed $ref): ?string {
        if ($ref === null || $ref === '') {
            return null;
        }
        $ref = (string)$ref;
        $visible = min(4, intdiv(strlen($ref), 2));
        return str_repeat('*', max(4, strlen($ref) - $visible)) . ($visible > 0 ? substr($ref, -$visible) : '');
    }

    private static function activeKey(int $spaceId, int $bankAccountId, string $providerId): string {
        return $spaceId . ':' . $bankAccountId . ':' . $providerId;
    }

    /** @return array<string,mixed> */
    private function find(int $spaceId, int $connectionId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_connections')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('connection_not_found');
        }
        return $row;
    }

    /** @return array{currency:string} */
    private function account(int $spaceId, int $bankAccountId, bool $requireActive = false): array {
        $q = $this->db->getQueryBuilder();
        $q->select('currency', 'is_bank', 'active')->from('lf_accounts')
            ->where($q->expr()->eq('id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $found = $q->executeQuery()->fetchAssociative();
        if ($found === false || !(bool)$found['is_bank']) {
            throw new DomainException('bank_account_not_found');
        }
        if ($requireActive && !(bool)$found['active']) {
            throw new DomainException('bank_account_not_found');
        }
        return ['currency' => (string)$found['currency']];
    }

    private function event(int $spaceId, int $connectionId, string $action, ?string $from,
        string $to, int $version, string $uid, int $now): void {
        $q = $this->db->getQueryBuilder();
        $q->insert('lfb_connection_events')->values([
            'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
            'connection_id' => $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT),
            'action' => $q->createNamedParameter($action),
            'from_status' => $from === null ? $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
                : $q->createNamedParameter($from),
            'to_status' => $q->createNamedParameter($to),
            'version' => $q->createNamedParameter($version, IQueryBuilder::PARAM_INT),
            'actor_uid' => $q->createNamedParameter($uid),
            'occurred_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ])->executeStatement();
    }

    /**
     * @param array<string,mixed> $row
     * @param ?array<string,string> $names provider names, when already read for a list
     * @return array<string,mixed>
     */
    private function present(array $row, ?array $names = null): array {
        $names ??= $this->providers->names();
        return ['id' => (int)$row['id'], 'spaceId' => (int)$row['space_id'],
            'bankAccountId' => (int)$row['bank_account_id'], 'providerId' => (string)$row['provider_id'],
            // Without its app the provider has no name to show: the id still tells which one it was.
            'providerName' => $names[(string)$row['provider_id']] ?? (string)$row['provider_id'],
            'appId' => (string)$row['app_id'], 'currency' => (string)$row['currency'],
            'credentialReference' => (string)$row['credential_reference'],
            'providerAccountBound' => ($row['provider_account_ref'] ?? null) !== null,
            'providerAccountMask' => self::maskAccountRef($row['provider_account_ref'] ?? null),
            'status' => (string)$row['status'], 'autoSync' => (int)($row['auto_sync'] ?? 0) === 1,
            'version' => (int)$row['version'],
            'createdBy' => (string)$row['created_by'], 'updatedBy' => (string)$row['updated_by'],
            'createdAt' => (int)$row['created_at'], 'updatedAt' => (int)$row['updated_at']];
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
