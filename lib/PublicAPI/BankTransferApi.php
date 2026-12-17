<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\SaasPolicyRuntimeGate;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * Native banking ownership for imported inter-account transfers.
 *
 * A transfer is one paired, explicitly unresolved event. It is NOT two
 * bank statement rows, a payment or a balanced ledger journal. Its legs
 * must be linked to source statements before contributing to balances.
 */
final class BankTransferApi {
    private const MODULE = 'librefinance_banking';

    public function __construct(
        private FinanceApi $finance,
        private IDBConnection $db,
        private IUserSession $session,
        private SaasPolicyRuntimeGate $policies,
        private LedgerService $ledger,
        private FiscalPeriodService $periods,
    ) {}

    public const NATIVE_STATUS = 'posted_unreconciled';
    /** An imported pair booked by its imported historical cash journal (cash-basis import). */
    public const IMPORTED_POSTED_STATUS = 'posted_imported';
    private const MAX_MINOR = 9000000000000;

    /**
     * Record a LOCAL, already-occurred or user-confirmed internal transfer: one balanced ledger
     * journal (destination debited, source credited), one distinct transfer record and one audit
     * row, in ONE transaction. It never initiates a bank movement, creates no statement leg and
     * never marks anything reconciled. Imported pending pairs are neither read nor changed, and
     * the historical-import endpoint and imports.enabled policy are not part of this path.
     *
     * An exact retry (same idempotency key and payload) returns the original event with
     * replayed=true; a different payload under the same key is idempotency_conflict.
     *
     * @return array<string,mixed>
     */
    public function recordNative(int $spaceId, mixed $fromAccountId, mixed $toAccountId, mixed $bookingDate,
        mixed $amountMinor, mixed $description, mixed $idempotencyKey, mixed $confirmed): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.manage');
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.use');
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'ledger.post');
        if ($confirmed !== true) {
            throw new DomainException('confirmation_required');
        }
        if (!is_string($idempotencyKey) || preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D', $idempotencyKey) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
        if (!is_int($fromAccountId) || !is_int($toAccountId) || $fromAccountId <= 0 || $toAccountId <= 0
            || $fromAccountId === $toAccountId) {
            throw new DomainException('invalid_transfer');
        }
        if (!is_int($amountMinor) || $amountMinor <= 0 || $amountMinor > self::MAX_MINOR) {
            throw new DomainException('invalid_amount');
        }
        if (!is_string($description) || trim($description) !== $description || $description === ''
            || mb_strlen($description) > 255 || preg_match('/[\x00-\x1F\x7F]/', $description) === 1) {
            throw new DomainException('invalid_memo');
        }
        $date = is_string($bookingDate) && !str_contains($bookingDate, "\0")
            ? \DateTimeImmutable::createFromFormat('!Y-m-d', $bookingDate) : false;
        if ($date === false || $date->format('Y-m-d') !== $bookingDate) {
            throw new DomainException('invalid_date');
        }
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        $currencies = $this->finance->requireBankImportAccounts($spaceId, self::MODULE,
            [$fromAccountId, $toAccountId]);
        $currency = $this->assertSupportedCurrency($spaceId, $currencies);

        $digest = hash('sha256', $idempotencyKey);
        $externalId = 'lfnt:' . $digest;
        // Journal keys are 12..64 characters: a namespaced, collision-safe prefix of the digest.
        $journalKey = 'lfnt:' . substr($digest, 0, 48);
        $requestHash = hash('sha256', json_encode(['native-transfer.v1', $fromAccountId, $toAccountId,
            $amountMinor, $currency, $bookingDate, $description], JSON_THROW_ON_ERROR));

        $this->db->beginTransaction();
        try {
            // Lock order shared with posting: fiscal period row, then accounts.
            $periodClosed = $this->periods->lockPeriodClosed($spaceId, $bookingDate);
            $locked = $this->finance->reserveBankAccountsForWrite($spaceId, self::MODULE,
                [$fromAccountId, $toAccountId]);
            $this->assertSupportedCurrency($spaceId, $locked);
            $existing = $this->findNative($spaceId, $externalId);
            if ($existing !== null) {
                $this->db->commit();
                return $this->replayOrConflict($existing, $requestHash);
            }
            // A replay was resolved above and is never denied; a NEW transfer is not
            // posted into a closed period, before any write.
            if ($periodClosed === true) {
                throw new DomainException('fiscal_period_closed');
            }
            $posted = $this->ledger->postJournal($spaceId, $bookingDate, $description, $journalKey, [
                ['accountId' => $toAccountId, 'functionalMinor' => $amountMinor, 'kind' => 'conversion'],
                ['accountId' => $fromAccountId, 'functionalMinor' => -$amountMinor, 'kind' => 'conversion'],
            ]);
            $journalId = (int)$posted['id'];
            $now = time();
            $this->insert('lfb_transfers', [
                'space_id' => $spaceId,
                'external_id' => $externalId,
                'from_account_id' => $fromAccountId,
                'to_account_id' => $toAccountId,
                'booking_date' => $bookingDate,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'description' => $description,
                'status' => self::NATIVE_STATUS,
                'created_by' => $uid,
                'created_at' => $now,
                'journal_id' => $journalId,
                'request_hash' => $requestHash,
            ]);
            $id = (int)$this->db->lastInsertId('*PREFIX*lfb_transfers');
            $this->insert('lfb_transfer_audit', [
                'space_id' => $spaceId,
                'transfer_id' => $id,
                'actor_uid' => $uid,
                'action' => 'bank_transfer.recorded',
                'occurred_at' => $now,
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                // A concurrent identical request won the unique key: resolve against the winner.
                $winner = $this->findNative($spaceId, $externalId);
                if ($winner !== null) {
                    return $this->replayOrConflict($winner, $requestHash);
                }
            }
            throw $e;
        }
        $row = $this->findNative($spaceId, $externalId);
        if ($row === null) {
            throw new \LogicException('native_transfer_missing_after_commit');
        }
        return $this->nativeView($row, false);
    }

    /** @return array<string,mixed>|null */
    private function findNative(int $spaceId, string $externalId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'from_account_id', 'to_account_id', 'booking_date', 'amount_minor', 'currency',
                'description', 'status', 'journal_id', 'request_hash')
            ->from('lfb_transfers')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('external_id', $q->createNamedParameter($externalId)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function replayOrConflict(array $row, string $requestHash): array {
        if ($row['journal_id'] === null || !hash_equals((string)$row['request_hash'], $requestHash)) {
            throw new DomainException('idempotency_conflict');
        }
        return $this->nativeView($row, true);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function nativeView(array $row, bool $replayed): array {
        return $this->present($row) + ['replayed' => $replayed];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function present(array $row): array {
        $booked = $row['journal_id'] !== null;
        $native = $booked && (string)$row['status'] !== self::IMPORTED_POSTED_STATUS;
        return [
            'id' => (int)$row['id'],
            'fromAccountId' => (int)$row['from_account_id'],
            'toAccountId' => (int)$row['to_account_id'],
            'bookingDate' => (string)$row['booking_date'],
            'amountMinor' => (int)$row['amount_minor'],
            'currency' => (string)$row['currency'],
            'description' => (string)$row['description'],
            'status' => (string)$row['status'],
            'ledgerEntriesPosted' => $booked ? 1 : 0,
            'statementLegsCreated' => 0,
            'origin' => $native ? 'native' : 'imported',
            'journalId' => $booked ? (int)$row['journal_id'] : null,
        ];
    }

    /**
     * Both accounts must share ONE currency that is the workspace functional currency with a
     * reviewed scale. Mixed currencies are withheld pending a qualified FX contract.
     *
     * @param array<int,string> $currencies
     */
    private function assertSupportedCurrency(int $spaceId, array $currencies): string {
        $distinct = array_values(array_unique($currencies));
        if (count($distinct) !== 1) {
            throw new DomainException('transfer_currency_mismatch');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $functional = $q->executeQuery()->fetchOne();
        if ($functional === false) {
            throw new DomainException('space_not_found');
        }
        if ($distinct[0] !== (string)$functional) {
            throw new DomainException('transfer_currency_unsupported');
        }
        CurrencyMetadata::precision($distinct[0]);
        return $distinct[0];
    }

    /**
     * @param list<array{externalId:string,fromAccountId:int,toAccountId:int,
     *   bookingDate:string,amountMinor:int,currency:string,description:string}> $rows
     * @return array<string,array<string,int|string>>
     */
    public function inspect(int $spaceId, array $rows, bool $historicalInactive = false): array {
        $this->validate($spaceId, $rows, $historicalInactive);
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'external_id', 'from_account_id', 'to_account_id',
                'booking_date', 'amount_minor', 'currency', 'description', 'status')
            ->from('lfb_transfers')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('external_id', $q->createNamedParameter(
                array_column($rows, 'externalId'), IQueryBuilder::PARAM_STR_ARRAY)));
        $found = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $found[(string)$row['external_id']] = [
                'id' => (int)$row['id'],
                'fromAccountId' => (int)$row['from_account_id'],
                'toAccountId' => (int)$row['to_account_id'],
                'bookingDate' => (string)$row['booking_date'],
                'amountMinor' => (int)$row['amount_minor'],
                'currency' => (string)$row['currency'],
                'description' => (string)$row['description'],
                'status' => (string)$row['status'],
            ];
        }
        return $found;
    }

    /**
     * Caller MUST wrap these inserts and its source mapping records in one
     * transaction. A DB unique key prevents duplicate external events.
     *
     * @param list<array{externalId:string,fromAccountId:int,toAccountId:int,
     *   bookingDate:string,amountMinor:int,currency:string,description:string}> $rows
     * @return array<string,int>
     */
    public function appendPending(int $spaceId, array $rows, bool $historicalInactive = false): array {
        $this->validate($spaceId, $rows, $historicalInactive);
        $this->policies->requireWorkspaceEnabled($spaceId, 'imports.enabled');
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = $row['fromAccountId'];
            $ids[] = $row['toAccountId'];
        }
        $this->finance->reserveBankAccountsForWrite($spaceId, self::MODULE, $ids, $historicalInactive);
        if ($this->inspect($spaceId, $rows, $historicalInactive) !== []) {
            throw new DomainException('transfer_import_collision');
        }
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        $created = [];
        foreach ($rows as $row) {
            $this->insert('lfb_transfers', [
                'space_id' => $spaceId,
                'external_id' => $row['externalId'],
                'from_account_id' => $row['fromAccountId'],
                'to_account_id' => $row['toAccountId'],
                'booking_date' => $row['bookingDate'],
                'amount_minor' => $row['amountMinor'],
                'currency' => $row['currency'],
                'description' => $row['description'],
                'status' => 'pending_source_match',
                'created_by' => $uid,
                'created_at' => time(),
            ]);
            $id = (int)$this->db->lastInsertId('*PREFIX*lfb_transfers');
            $this->insert('lfb_transfer_audit', [
                'space_id' => $spaceId,
                'transfer_id' => $id,
                'actor_uid' => $uid,
                'action' => 'bank_transfer.imported',
                'occurred_at' => time(),
            ]);
            $created[$row['externalId']] = $id;
        }
        return $created;
    }

    /**
     * Book an imported pending pair with its imported historical cash journal, inside the caller's (import)
     * transaction. The journal must hold exactly +amount on the destination and -amount on the source
     * account. Binding is one-way and idempotent: the same journal again is a no-op; another journal, or a
     * pair no longer pending, is transfer_journal_conflict. Nothing else of the pair changes.
     */
    public function bindImportedJournal(int $spaceId, int $transferId, int $journalId): bool {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.manage');
        if (!$this->db->inTransaction()) {
            throw new \LogicException('bank_transfer_bind_requires_transaction');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'from_account_id', 'to_account_id', 'amount_minor', 'status', 'journal_id')
            ->from('lfb_transfers')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($transferId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('bank_transfer_not_found');
        }
        if ($row['journal_id'] !== null) {
            if ((int)$row['journal_id'] === $journalId && (string)$row['status'] === self::IMPORTED_POSTED_STATUS) {
                return false;
            }
            throw new DomainException('transfer_journal_conflict');
        }
        if ((string)$row['status'] !== 'pending_source_match') {
            throw new DomainException('transfer_journal_conflict');
        }
        $amount = (int)$row['amount_minor'];
        $p = $this->db->getQueryBuilder();
        $p->select('account_id', 'amount_minor')->from('lf_postings')
            ->where($p->expr()->eq('space_id', $p->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($p->expr()->eq('journal_id', $p->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $legs = [];
        foreach ($p->executeQuery()->fetchAllAssociative() as $posting) {
            $legs[] = [(int)$posting['account_id'], (int)$posting['amount_minor']];
        }
        sort($legs);
        $expected = [[(int)$row['to_account_id'], $amount], [(int)$row['from_account_id'], -$amount]];
        sort($expected);
        if ($legs !== $expected) {
            throw new DomainException('journal_posting_not_found');
        }
        $u = $this->db->getQueryBuilder();
        $count = $u->update('lfb_transfers')
            ->set('journal_id', $u->createNamedParameter($journalId, IQueryBuilder::PARAM_INT))
            ->set('status', $u->createNamedParameter(self::IMPORTED_POSTED_STATUS))
            ->where($u->expr()->eq('space_id', $u->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($u->expr()->eq('id', $u->createNamedParameter($transferId, IQueryBuilder::PARAM_INT)))
            ->andWhere($u->expr()->isNull('journal_id'))
            ->andWhere($u->expr()->eq('status', $u->createNamedParameter('pending_source_match')))
            ->executeStatement();
        if ($count !== 1) {
            throw new DomainException('transfer_journal_conflict');
        }
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        $this->insert('lfb_transfer_audit', [
            'space_id' => $spaceId,
            'transfer_id' => $transferId,
            'actor_uid' => $uid,
            'action' => 'bank_transfer.journal_bound',
            'occurred_at' => time(),
        ]);
        return true;
    }

    /** @return array<string,mixed> */
    public function listForSpace(int $spaceId, int $afterId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'from_account_id', 'to_account_id',
                'booking_date', 'amount_minor', 'currency', 'description', 'status', 'journal_id')
            ->from('lfb_transfers')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id',
                $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(51);
        $found = $q->executeQuery()->fetchAllAssociative();
        $hasMore = count($found) > 50;
        $rows = array_slice($found, 0, 50);
        $result = [];
        foreach ($rows as $row) {
            $result[] = $this->present($row);
        }
        return [
            'transfers' => $result,
            'nextAfterId' => $hasMore ? (int)end($rows)['id'] : null,
            'allTransfersReconciled' => false,
        ];
    }

    /** @param list<array<string,mixed>> $rows */
    private function validate(int $spaceId, array $rows, bool $historicalInactive = false): void {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.manage');
        if ($rows === [] || !array_is_list($rows) || count($rows) > 50) {
            throw new DomainException('invalid_transfer_batch');
        }
        $ids = [];
        $keys = [];
        foreach ($rows as $row) {
            if (!is_array($row)
                || !is_string($row['externalId'] ?? null)
                || preg_match('/^lfmt:[0-9a-f]{64}$/D', $row['externalId']) !== 1
                || !is_int($row['fromAccountId'] ?? null)
                || !is_int($row['toAccountId'] ?? null)
                || $row['fromAccountId'] <= 0 || $row['toAccountId'] <= 0
                || $row['fromAccountId'] === $row['toAccountId']
                || !is_int($row['amountMinor'] ?? null)
                || $row['amountMinor'] <= 0 || $row['amountMinor'] > 9000000000000
                || !is_string($row['currency'] ?? null)
                || preg_match('/^[A-Z]{3}$/D', $row['currency']) !== 1
                || !is_string($row['description'] ?? null)
                || trim($row['description']) !== $row['description']
                || $row['description'] === '' || mb_strlen($row['description']) > 255
                || !is_string($row['bookingDate'] ?? null)) {
                throw new DomainException('invalid_transfer');
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $row['bookingDate']);
            if ($date === false || $date->format('Y-m-d') !== $row['bookingDate']
                || isset($keys[$row['externalId']])) {
                throw new DomainException('invalid_transfer');
            }
            $keys[$row['externalId']] = true;
            $ids[$row['fromAccountId']] = true;
            $ids[$row['toAccountId']] = true;
        }
        $currencies = $this->finance->requireBankImportAccounts(
            $spaceId, self::MODULE, array_keys($ids), $historicalInactive);
        foreach ($rows as $row) {
            if ($currencies[$row['fromAccountId']] !== $row['currency']
                || $currencies[$row['toAccountId']] !== $row['currency']) {
                throw new DomainException('transfer_currency_mismatch');
            }
            // Amounts are exact minor units of this reviewed currency scale;
            // a currency without stored precision is never guessed as base-100.
            CurrencyMetadata::precision($row['currency']);
        }
    }

    /** @param array<string,int|string|null> $values */
    private function insert(string $table, array $values): void {
        $q = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $key => $value) {
            $params[$key] = $q->createNamedParameter($value,
                is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
        }
        $q->insert($table)->values($params)->executeStatement();
    }
}
