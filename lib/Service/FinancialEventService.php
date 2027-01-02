<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DateTimeImmutable;
use OCA\LibreFinance\Domain\Events\EventCatalog;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Financial events for Nextcloud Flow, Webhook Listeners and other apps. They are read from the
 * audit history, which is written in the same transaction as each change: a change that failed
 * has no row, and a slow or broken rule runs in the background, away from the financial operation.
 */
final class FinancialEventService {
    /** A row may become visible after a later one, while its transaction is still open. */
    private const SETTLE_SECONDS = 60;
    /** Events of one workspace per background run; the rest waits for the next run. */
    private const BATCH = 200;
    /** Every item due on the day of the cursor was announced. */
    private const DAY_DONE = 2147483647;
    private const IMPORTS = [
        'lfm_audit' => null,
        'lfb_audit' => 'bank_transaction.imported',
    ];

    public function __construct(private AccessService $access, private BusinessClock $clock, private IDBConnection $db,
        private IEventDispatcher $dispatcher, private IURLGenerator $urls, private IUserManager $users,
        private IUserSession $session, private LoggerInterface $logger) {}

    /** @return array{available:list<string>,enabled:list<string>} */
    public function read(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'modules.configure');
        return ['available' => array_keys(EventCatalog::EVENTS), 'enabled' => array_keys($this->settings($spaceId)['events'] ?? [])];
    }

    /**
     * @param array<mixed> $events
     * @return array{available:list<string>,enabled:list<string>}
     */
    public function save(int $spaceId, array $events): array {
        $this->access->requireFinancialCapability($spaceId, 'modules.configure');
        $current = $this->settings($spaceId);
        $enabled = EventCatalog::turnOn($events, $current['events'] ?? [], $this->clock->timestamp());
        if ($enabled === []) {
            $q = $this->db->getQueryBuilder();
            $q->delete('lfe_settings')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            return $this->read($spaceId);
        }
        // What happened before the events were turned on is never published.
        $this->store($spaceId, ['events' => $enabled, 'cursors' => $current['cursors'] ?? $this->start($spaceId)], $current === null);
        return $this->read($spaceId);
    }

    /** Whether a person may see this workspace now. */
    public function canRead(string $uid, int $spaceId): bool {
        $user = $this->users->get($uid);
        if ($user === null || !$user->isEnabled()) {
            return false;
        }
        $previous = $this->session->getUser();
        try {
            $this->session->setVolatileActiveUser($user);
            $this->access->requireFinancialCapability($spaceId, 'workspace.read');
            return true;
        } catch (\DomainException) {
            return false;
        } finally {
            $this->session->setVolatileActiveUser($previous);
        }
    }

    /** Background entry point. Returns how many events were published. */
    public function publishDue(): int {
        $q = $this->db->getQueryBuilder();
        $q->select('e.space_id')->from('lfe_settings', 'e')
            ->innerJoin('e', 'lf_spaces', 's', $q->expr()->eq('s.id', 'e.space_id'))
            ->where($q->expr()->eq('s.archived', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            ->orderBy('e.space_id', 'ASC');
        $published = 0;
        // Nobody is signed in: a rule must never run just because of who made the change.
        $previous = $this->session->getUser();
        $this->session->setVolatileActiveUser(null);
        try {
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                try {
                    $published += $this->publish((int)$row['space_id']);
                } catch (\Throwable $e) {
                    $this->logger->error('LibreFinance could not publish events', ['exception' => $e, 'workspace' => (int)$row['space_id']]);
                }
            }
        } finally {
            $this->session->setVolatileActiveUser($previous);
        }
        return $published;
    }

    private function publish(int $spaceId): int {
        $published = 0;
        foreach (['lfi_audit' => ['lfi_invoices', 'invoice_id'], 'lfob_audit' => ['lfob_obligations', 'obligation_id']] as $table => [$records, $key]) {
            foreach ($this->audited($spaceId, $table, $records, $key) as $row) {
                $type = EventCatalog::ofAction($table, (string)$row['action']);
                $published += $this->emit($spaceId, (string)$type, [$table => (int)$row['id']], $table . '-' . $row['id'],
                    self::recordType($table, (string)$row['kind']), (int)$row[$key],
                    isset($row['category_id']) ? (int)$row['category_id'] : null, (int)$row['occurred_at']);
            }
        }
        return $published + $this->publishImports($spaceId) + $this->publishOverdue($spaceId);
    }

    /** One event for everything imported since the last one, once the import has been quiet for a while. */
    private function publishImports(int $spaceId): int {
        $cursors = $this->settings($spaceId)['cursors'] ?? null;
        if ($cursors === null) {
            return 0;
        }
        $last = [];
        $at = 0;
        foreach (self::IMPORTS as $table => $action) {
            $q = $this->db->getQueryBuilder();
            $q->selectAlias($q->func()->max('id'), 'last_id')->selectAlias($q->func()->max('occurred_at'), 'last_at')->from($table)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->gt('id', $q->createNamedParameter($cursors[$table] ?? 0, IQueryBuilder::PARAM_INT)));
            if ($action !== null) {
                $q->andWhere($q->expr()->eq('action', $q->createNamedParameter($action)));
            }
            $row = $q->executeQuery()->fetchAssociative();
            if ($row !== false && $row['last_id'] !== null) {
                $last[$table] = (int)$row['last_id'];
                $at = max($at, (int)$row['last_at']);
            }
        }
        if ($last === [] || $at > $this->clock->timestamp() - self::SETTLE_SECONDS) {
            return 0;
        }
        return $this->emit($spaceId, 'import.completed', $last,
            'import-' . $spaceId . '-' . implode('-', array_map(static fn(string $t, int $id): string => $t . '-' . $id, array_keys($last), $last)),
            'import', 0, null, $at);
    }

    /** Items whose due date passed since the last one announced, in the time zone of the workspace. */
    private function publishOverdue(int $spaceId): int {
        $settings = $this->settings($spaceId);
        $yesterday = self::dayBefore($this->clock->today($spaceId));
        if ($settings === null || strcmp((string)$settings['cursors']['overdue'], $yesterday) >= 0 && $settings['cursors']['overdueId'] === self::DAY_DONE) {
            return 0;
        }
        $q = $this->db->getQueryBuilder();
        $due = $q->createNamedParameter((string)$settings['cursors']['overdue']);
        $q->select('id', 'kind', 'due_on')->from('lfob_obligations')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(['open', 'partial'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->gt('amount_minor', 'paid_minor'))
            ->andWhere($q->expr()->lte('due_on', $q->createNamedParameter($yesterday)))
            ->andWhere($q->expr()->orX($q->expr()->gt('due_on', $due), $q->expr()->andX($q->expr()->eq('due_on', $due),
                $q->expr()->gt('id', $q->createNamedParameter((int)$settings['cursors']['overdueId'], IQueryBuilder::PARAM_INT)))))
            ->orderBy('due_on', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults(self::BATCH);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $published = 0;
        foreach ($rows as $row) {
            $published += $this->emit($spaceId, 'item.overdue', ['overdue' => (string)$row['due_on'], 'overdueId' => (int)$row['id']],
                'overdue-' . $row['id'] . '-' . $row['due_on'], self::recordType('lfob_audit', (string)$row['kind']), (int)$row['id'], null,
                $this->clock->timestamp());
        }
        if (count($rows) < self::BATCH) {
            // An item recorded later with a due date already announced was never on time here: it is not new.
            $this->advance($spaceId, ['overdue' => $yesterday, 'overdueId' => self::DAY_DONE]);
        }
        return $published;
    }

    /**
     * Moves past the fact first and publishes it after, so that a rule that breaks the process
     * is not run again and again: each event is offered at most once.
     *
     * @param array<string,int|string> $cursor
     */
    private function emit(int $spaceId, string $type, array $cursor, string $eventId, string $recordType, int $recordId,
        ?int $categoryId, int $occurredAt): int {
        // Read again for every event: turning one off has effect at once.
        $enabledAt = $this->settings($spaceId)['events'][$type] ?? null;
        $this->advance($spaceId, $cursor);
        if ($enabledAt === null || $occurredAt < $enabledAt) {
            return 0;
        }
        $view = match ($recordType) {
            'invoice', 'bill' => ['view' => 'documents'],
            'import' => ['view' => 'finance'],
            default => ['view' => 'finance', 'state' => 'planned', 'direction' => $recordType === 'payable' ? 'out' : 'in'],
        };
        $class = EventCatalog::EVENTS[$type];
        try {
            $this->dispatcher->dispatchTyped(new $class($eventId, $spaceId, $recordType, $recordId, $categoryId, $occurredAt,
                $this->urls->linkToRouteAbsolute('librefinance.page.index', $view + ['spaceId' => $spaceId])));
        } catch (\Throwable $e) {
            $this->logger->warning('A rule for a LibreFinance event failed', ['exception' => $e, 'event' => $eventId]);
        }
        return 1;
    }

    /** @return list<array<string,mixed>> */
    private function audited(int $spaceId, string $table, string $records, string $key): array {
        $cursor = $this->settings($spaceId)['cursors'][$table] ?? null;
        if ($cursor === null) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('a.id', 'a.action', 'a.occurred_at', 'a.' . $key, 'r.kind')->from($table, 'a')
            ->innerJoin('a', $records, 'r', $q->expr()->andX($q->expr()->eq('r.id', 'a.' . $key), $q->expr()->eq('r.space_id', 'a.space_id')))
            ->where($q->expr()->eq('a.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('a.id', $q->createNamedParameter((int)$cursor, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lte('a.occurred_at', $q->createNamedParameter($this->clock->timestamp() - self::SETTLE_SECONDS, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('a.action', $q->createNamedParameter(EventCatalog::actions($table), IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('a.id', 'ASC')->setMaxResults(self::BATCH);
        if ($records === 'lfi_invoices') {
            $q->addSelect('r.category_id');
        }
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @return ?array{events:array<string,int>,cursors:array<string,int|string>} */
    private function settings(int $spaceId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('events', 'cursors')->from('lfe_settings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : ['events' => json_decode((string)$row['events'], true),
            'cursors' => json_decode((string)$row['cursors'], true)];
    }

    /** @param array<string,int|string> $cursor */
    private function advance(int $spaceId, array $cursor): void {
        $settings = $this->settings($spaceId);
        if ($settings !== null) {
            $q = $this->db->getQueryBuilder();
            $q->update('lfe_settings')
                ->set('cursors', $q->createNamedParameter(json_encode($cursor + $settings['cursors'], JSON_THROW_ON_ERROR)))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
        }
    }

    /** @param array{events:array<string,int>,cursors:array<string,int|string>} $settings */
    private function store(int $spaceId, array $settings, bool $new): void {
        $q = $this->db->getQueryBuilder();
        $values = ['events' => json_encode($settings['events'], JSON_THROW_ON_ERROR),
            'updated_by' => $this->access->uid(), 'updated_at' => $this->clock->timestamp()];
        if ($new) {
            $values += ['space_id' => $spaceId, 'cursors' => json_encode($settings['cursors'], JSON_THROW_ON_ERROR)];
            $q->insert('lfe_settings')->values(array_map(static fn(string|int $v) => $q->createNamedParameter($v), $values));
        } else {
            $q->update('lfe_settings')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            foreach ($values as $column => $value) {
                $q->set($column, $q->createNamedParameter($value));
            }
        }
        $q->executeStatement();
    }

    /** @return array<string,int|string> */
    private function start(int $spaceId): array {
        $cursors = ['overdue' => self::dayBefore($this->clock->today($spaceId)), 'overdueId' => self::DAY_DONE];
        foreach (['lfi_audit', 'lfob_audit', ...array_keys(self::IMPORTS)] as $table) {
            $q = $this->db->getQueryBuilder();
            $q->select($q->func()->max('id'))->from($table)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            $cursors[$table] = (int)$q->executeQuery()->fetchOne();
        }
        return $cursors;
    }

    private static function recordType(string $table, string $kind): string {
        return $table === 'lfi_audit' ? ($kind === 'bill' ? 'bill' : 'invoice') : ($kind === 'payable' ? 'payable' : 'receivable');
    }

    private static function dayBefore(string $day): string {
        return (new DateTimeImmutable($day . ' 00:00:00 UTC'))->modify('-1 day')->format('Y-m-d');
    }
}
