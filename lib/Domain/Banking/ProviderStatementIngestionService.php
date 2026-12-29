<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCA\LibreFinance\Service\SaasPolicyRuntimeGate;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Accepts one bounded statement batch from a registered bank provider as
 * PENDING evidence only. It never writes a journal, a match or a payment,
 * never calls a bank and never reconciles.
 *
 * Authority comes exclusively from BankConnectionService::executionContext()
 * (active connection, enabled app, registered provider, matching account) plus
 * the workspace imports policy. Rows and audit events are attributed to the
 * reserved core-owned service actor SERVICE_ACTOR. That value is a constant:
 * it can be neither supplied by a provider nor taken from a user session
 * (a Nextcloud user id can never contain ':').
 *
 * Deduplication reuses the manual-import rules: the same lfm: identifier
 * space, the database's own identifier equality (StatementIdentifierEquivalence),
 * identical amount/date/description is a replay, anything else a conflict that
 * rejects the WHOLE batch in one transaction. lfb_provider_batches records
 * provenance and makes replays and concurrent submissions idempotent.
 *
 * A bank entry that is new to the provider but already present as a line
 * imported another way (a statement file or a migrated history: same account,
 * booking date and amount, not created by a provider and not adopted yet) is
 * not inserted again: the provider identity adopts that line
 * (lfb_provider_adoptions), so a sync that starts over imported history never
 * duplicates it. Later replays of that entry resolve to the adopted line and
 * only its amount and date must stay equal (its description is the importer's).
 *
 * The counterparty name is descriptive only: it is outside the identity, the
 * payload hash and the conflict rules, so a provider that starts to tell it
 * completes the lines already stored instead of conflicting with them.
 */
final class ProviderStatementIngestionService {
    public const SERVICE_ACTOR = 'librefinance:bank-provider';
    public const MAX_ENTRIES = 100;
    private const ACTION = 'bank_transaction.provider_imported';
    public const ADOPT_ACTION = 'bank_transaction.provider_adopted';

    public function __construct(
        private IDBConnection $db,
        private BankConnectionService $connections,
        private SaasPolicyRuntimeGate $policies,
        private StatementIdentifierEquivalence $identifiers,
        private AccountReferenceGuard $accountGuard,
    ) {}

    /**
     * @param list<BankStatementEntry> $entries
     * @return array{batchKey:string,replayed:bool,entries:int,created:int,skipped:int,
     *     currency:string,transactionIds:list<int>}
     */
    public function accept(int $spaceId, int $connectionId, string $batchKey, array $entries,
        ?string $currency = null): array {
        if (preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/D', $batchKey) !== 1
            || $entries === [] || count($entries) > self::MAX_ENTRIES || !array_is_list($entries)) {
            throw new DomainException('invalid_import_batch');
        }
        $seen = [];
        foreach ($entries as $entry) {
            if (!($entry instanceof BankStatementEntry) || isset($seen[$entry->externalId])) {
                throw new DomainException('invalid_import_transaction');
            }
            $seen[$entry->externalId] = true;
        }
        $this->policies->requireWorkspaceEnabled($spaceId, 'imports.enabled');
        $context = $this->context($spaceId, $connectionId, $currency);
        $rows = $this->rows($context, $entries);
        $hash = hash('sha256', json_encode([
            'v' => 1, 'connectionId' => $connectionId, 'accountId' => $context->bankAccountId,
            'currency' => $context->currency, 'rows' => $rows,
        ], JSON_THROW_ON_ERROR));

        $result = $this->acceptRows($spaceId, $connectionId, $context, $batchKey, $currency, $rows, $hash);
        $this->completeCounterparties($spaceId, $context->bankAccountId, $rows, $entries);
        return $result;
    }

    /**
     * Completes the counterparty of lines this provider already delivered,
     * without storing, matching or changing anything else. Entries unknown to
     * the account are ignored.
     *
     * @param list<BankStatementEntry> $entries
     * @return int lines completed
     */
    public function fillCounterparties(int $spaceId, int $connectionId, array $entries): int {
        $context = $this->context($spaceId, $connectionId, null);
        return $this->completeCounterparties($spaceId, $context->bankAccountId, $this->rows($context, $entries), $entries);
    }

    /**
     * @param list<array{id:string,date:string,amountMinor:int,description:string}> $rows same order as $entries
     * @param list<BankStatementEntry> $entries
     */
    private function completeCounterparties(int $spaceId, int $accountId, array $rows, array $entries): int {
        $names = [];
        foreach ($entries as $index => $entry) {
            if ($entry->counterparty !== null) {
                $names[$rows[$index]['id']] = trim($entry->counterparty);
            }
        }
        $filled = 0;
        foreach (array_chunk($names, 100, true) as $chunk) {
            $ids = array_map('strval', array_keys($chunk));
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'external_id')->from('lfb_transactions')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('bank_account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNull('counterparty'))
                ->andWhere($q->expr()->in('external_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)));
            $open = $q->executeQuery()->fetchAllAssociative();
            $q = $this->db->getQueryBuilder();
            $q->select('t.id', 'a.external_id')->from('lfb_provider_adoptions', 'a')
                ->innerJoin('a', 'lfb_transactions', 't', 't.id = a.transaction_id AND t.space_id = a.space_id')
                ->where($q->expr()->eq('a.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('a.bank_account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNull('t.counterparty'))
                ->andWhere($q->expr()->in('a.external_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach (array_merge($open, $q->executeQuery()->fetchAllAssociative()) as $line) {
                $u = $this->db->getQueryBuilder();
                $filled += $u->update('lfb_transactions')
                    ->set('counterparty', $u->createNamedParameter($chunk[(string)$line['external_id']]))
                    ->where($u->expr()->eq('id', $u->createNamedParameter((int)$line['id'], IQueryBuilder::PARAM_INT)))
                    ->andWhere($u->expr()->isNull('counterparty'))->executeStatement();
            }
        }
        return $filled;
    }

    /**
     * @param list<array{id:string,date:string,amountMinor:int,description:string}> $rows
     * @return array{batchKey:string,replayed:bool,entries:int,created:int,skipped:int,
     *     currency:string,transactionIds:list<int>}
     */
    private function acceptRows(int $spaceId, int $connectionId, BankConnectionContext $context, string $batchKey,
        ?string $currency, array $rows, string $hash): array {
        $known = $this->findBatch($spaceId, $connectionId, $batchKey);
        if ($known !== null) {
            return $this->replay($known, $hash, $context->currency);
        }
        try {
            return $this->store($spaceId, $connectionId, $context->bankAccountId, $batchKey, $currency,
                $rows, $hash);
        } catch (DbException $e) {
            if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            // A concurrent submission won the unique key: replay or reject.
            $winner = $this->findBatch($spaceId, $connectionId, $batchKey);
            if ($winner === null) {
                throw new DomainException('bank_import_conflict', previous: $e);
            }
            return $this->replay($winner, $hash, $context->currency);
        }
    }

    private function context(int $spaceId, int $connectionId, ?string $currency): BankConnectionContext {
        $context = $this->connections->executionContext($spaceId, $connectionId);
        if ($context === null) {
            throw new DomainException('connection_unavailable');
        }
        // Stored precision is authoritative; an unsupported currency is rejected.
        CurrencyMetadata::precision($context->currency);
        if ($currency !== null && $currency !== $context->currency) {
            throw new DomainException('import_currency_mismatch');
        }
        return $context;
    }

    /**
     * @param list<BankStatementEntry> $entries
     * @return list<array{id:string,date:string,amountMinor:int,description:string}>
     */
    private function rows(BankConnectionContext $context, array $entries): array {
        $rows = [];
        foreach ($entries as $entry) {
            if (trim($entry->description) !== $entry->description) {
                throw new DomainException('invalid_import_transaction');
            }
            $rows[] = [
                'id' => 'lfm:' . hash('sha256', json_encode(['bank_provider', $context->providerId,
                    $context->bankAccountId, $entry->externalId], JSON_THROW_ON_ERROR)),
                'date' => $entry->date, 'amountMinor' => $entry->amountMinor,
                'description' => $entry->description,
            ];
        }
        return $rows;
    }

    /**
     * @param list<array{id:string,date:string,amountMinor:int,description:string}> $rows
     * @return array{batchKey:string,replayed:bool,entries:int,created:int,skipped:int,
     *     currency:string,transactionIds:list<int>}
     */
    private function store(int $spaceId, int $connectionId, int $accountId, string $batchKey,
        ?string $currency, array $rows, string $hash): array {
        $this->db->beginTransaction();
        try {
            // First write: a same-value UPDATE locks the connection row, so a
            // concurrent pause/revoke (which UPDATEs it) waits until this batch
            // commits. A stop that succeeds is therefore ordered after the batch.
            $lock = $this->db->getQueryBuilder();
            $lock->update('lfb_connections')
                ->set('updated_at', $lock->createFunction('updated_at'))
                ->where($lock->expr()->eq('id', $lock->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($lock->expr()->eq('space_id', $lock->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            $lock->executeStatement();
            // Serializes with every other writer of this account, including a
            // concurrent submission of the same batch, BEFORE any read.
            $this->accountGuard->reserve($spaceId, $accountId, true);
            $this->requireActiveSpace($spaceId);
            $this->policies->requireWorkspaceEnabled($spaceId, 'imports.enabled');
            $context = $this->context($spaceId, $connectionId, $currency);
            if ($context->bankAccountId !== $accountId) {
                throw new DomainException('connection_unavailable');
            }
            $known = $this->findBatch($spaceId, $connectionId, $batchKey);
            if ($known !== null) {
                $result = $this->replay($known, $hash, $context->currency);
                $this->db->commit();
                return $result;
            }
            $existing = $this->existing($spaceId, $accountId, $rows);
            $groups = $this->identifiers->representatives(array_column($rows, 'id'));
            $prospective = [];
            $plan = [];
            $adopt = [];
            foreach ($rows as $index => $row) {
                $current = $existing[$row['id']] ?? $prospective[$groups[$index]] ?? null;
                if ($current === null) {
                    $line = $this->adoptable($spaceId, $accountId, $row['date'], $row['amountMinor'], array_values($adopt));
                    if ($line !== null) {
                        $adopt[$index] = $line;
                        $prospective[$groups[$index]] = $row + ['dbId' => $line];
                        $plan[$index] = $line;
                        continue;
                    }
                    $prospective[$groups[$index]] = $row;
                    $plan[$index] = null;
                    continue;
                }
                if ($current['amountMinor'] !== $row['amountMinor'] || $current['date'] !== $row['date']
                    || (!($current['adopted'] ?? false) && $current['description'] !== $row['description'])) {
                    // One conflicting entry rejects the whole batch.
                    throw new DomainException('bank_import_conflict');
                }
                // false: an identical equivalent entry earlier in this batch is inserted once.
                $plan[$index] = $current['dbId'] ?? false;
            }
            $now = time();
            $ids = [];
            $created = 0;
            foreach ($rows as $index => $row) {
                if ($plan[$index] === false) {
                    continue;
                }
                if (isset($adopt[$index])) {
                    $this->insert('lfb_provider_adoptions', [
                        'space_id' => $spaceId, 'bank_account_id' => $accountId,
                        'external_id' => $row['id'], 'transaction_id' => $adopt[$index], 'created_at' => $now,
                    ]);
                    $this->insert('lfb_audit', [
                        'space_id' => $spaceId, 'transaction_id' => $adopt[$index],
                        'actor_uid' => self::SERVICE_ACTOR, 'action' => self::ADOPT_ACTION,
                        'occurred_at' => $now,
                    ]);
                }
                if ($plan[$index] !== null) {
                    $ids[] = $plan[$index];
                    continue;
                }
                $this->insert('lfb_transactions', [
                    'space_id' => $spaceId, 'bank_account_id' => $accountId,
                    'external_id' => $row['id'], 'booking_date' => $row['date'],
                    'amount_minor' => $row['amountMinor'], 'description' => $row['description'],
                    'status' => 'pending', 'matched_journal_id' => null,
                    'created_by' => self::SERVICE_ACTOR, 'created_at' => $now,
                ]);
                $id = (int)$this->db->lastInsertId('*PREFIX*lfb_transactions');
                $this->insert('lfb_audit', [
                    'space_id' => $spaceId, 'transaction_id' => $id,
                    'actor_uid' => self::SERVICE_ACTOR, 'action' => self::ACTION,
                    'occurred_at' => $now,
                ]);
                $ids[] = $id;
                ++$created;
            }
            $this->insert('lfb_provider_batches', [
                'space_id' => $spaceId, 'connection_id' => $connectionId,
                'bank_account_id' => $accountId, 'provider_id' => $context->providerId,
                'batch_key' => $batchKey, 'payload_hash' => $hash,
                'entry_count' => count($rows), 'created_count' => $created,
                'transaction_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
                'actor_uid' => self::SERVICE_ACTOR, 'created_at' => $now,
            ]);
            $this->db->commit();
            return ['batchKey' => $batchKey, 'replayed' => false, 'entries' => count($rows),
                'created' => $created, 'skipped' => count($rows) - $created,
                'currency' => $context->currency, 'transactionIds' => $ids];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Same error as the manual path gives for an archived or missing workspace. */
    private function requireActiveSpace(int $spaceId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('archived')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $space = $q->executeQuery()->fetchAssociative();
        if (!$space || (bool)$space['archived']) {
            throw new DomainException('space_not_found');
        }
    }

    /** @return ?array<string,mixed> */
    private function findBatch(int $spaceId, int $connectionId, string $batchKey): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_provider_batches')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('connection_id', $q->createNamedParameter($connectionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('batch_key', $q->createNamedParameter($batchKey)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /**
     * @param array<string,mixed> $batch
     * @return array{batchKey:string,replayed:bool,entries:int,created:int,skipped:int,
     *     currency:string,transactionIds:list<int>}
     */
    private function replay(array $batch, string $hash, string $currency): array {
        if (!hash_equals((string)$batch['payload_hash'], $hash)) {
            throw new DomainException('provider_batch_conflict');
        }
        $ids = json_decode((string)$batch['transaction_ids'], true, 4, JSON_THROW_ON_ERROR);
        return ['batchKey' => (string)$batch['batch_key'], 'replayed' => true,
            'entries' => (int)$batch['entry_count'], 'created' => 0,
            'skipped' => (int)$batch['entry_count'], 'currency' => $currency,
            'transactionIds' => array_map('intval', $ids)];
    }

    /**
     * Uses the column's own equality (including a case-insensitive legacy
     * collation), in bounded chunks, like the manual import.
     *
     * @param list<array{id:string,date:string,amountMinor:int,description:string}> $rows
     * @return array<string,array{dbId:int,date:string,amountMinor:int,description:string}>
     */
    private function existing(int $spaceId, int $accountId, array $rows): array {
        $existing = [];
        foreach (array_chunk(array_column($rows, 'id'), 100) as $ids) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'amount_minor', 'booking_date', 'description')
                ->from('lfb_transactions')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('bank_account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('external_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($ids as $index => $id) {
                $parameter = $q->createNamedParameter($id);
                $q->selectAlias($q->createFunction('CASE WHEN external_id = ' . $parameter
                    . ' THEN 1 ELSE 0 END'), 'matches_' . $index);
            }
            if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
                $q->forUpdate();
            }
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $current = ['dbId' => (int)$row['id'], 'amountMinor' => (int)$row['amount_minor'],
                    'date' => (string)$row['booking_date'], 'description' => (string)$row['description']];
                foreach ($ids as $index => $id) {
                    if ((int)$row['matches_' . $index] === 1) {
                        $existing[$id] = $current;
                    }
                }
            }
            // Identities that adopted a line imported another way.
            $q = $this->db->getQueryBuilder();
            $q->select('t.id', 't.amount_minor', 't.booking_date', 't.description')
                ->from('lfb_provider_adoptions', 'a')
                ->innerJoin('a', 'lfb_transactions', 't', 't.id = a.transaction_id')
                ->where($q->expr()->eq('a.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('a.bank_account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('a.external_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($ids as $index => $id) {
                $parameter = $q->createNamedParameter($id);
                $q->selectAlias($q->createFunction('CASE WHEN a.external_id = ' . $parameter
                    . ' THEN 1 ELSE 0 END'), 'matches_' . $index);
            }
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $current = ['dbId' => (int)$row['id'], 'amountMinor' => (int)$row['amount_minor'],
                    'date' => (string)$row['booking_date'], 'description' => (string)$row['description'],
                    'adopted' => true];
                foreach ($ids as $index => $id) {
                    if ((int)$row['matches_' . $index] === 1 && !isset($existing[$id])) {
                        $existing[$id] = $current;
                    }
                }
            }
        }
        return $existing;
    }

    /**
     * Oldest line of the account with this date and amount that was imported another
     * way (not by a provider) and is not adopted yet; null when there is none.
     *
     * @param list<int> $taken lines already adopted earlier in the same batch
     */
    public function adoptable(int $spaceId, int $accountId, string $date, int $amountMinor, array $taken = []): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('t.id')->from('lfb_transactions', 't')
            ->leftJoin('t', 'lfb_provider_adoptions', 'a', 'a.transaction_id = t.id')
            ->where($q->expr()->eq('t.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('t.bank_account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('t.booking_date', $q->createNamedParameter($date)))
            ->andWhere($q->expr()->eq('t.amount_minor', $q->createNamedParameter($amountMinor, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->neq('t.created_by', $q->createNamedParameter(self::SERVICE_ACTOR)))
            ->andWhere($q->expr()->isNull('a.id'))
            ->orderBy('t.id', 'ASC')->setMaxResults(1);
        if ($taken !== []) {
            $q->andWhere($q->expr()->notIn('t.id', $q->createNamedParameter($taken, IQueryBuilder::PARAM_INT_ARRAY)));
        }
        $id = $q->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /** @param array<string,int|string|null> $values */
    private function insert(string $table, array $values): void {
        $q = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $name => $value) {
            $params[$name] = $q->createNamedParameter($value,
                is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
        }
        $q->insert($table)->values($params)->executeStatement();
    }
}
