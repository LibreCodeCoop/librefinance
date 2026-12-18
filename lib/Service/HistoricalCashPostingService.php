<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccountHierarchy;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Cash-basis ledger posting of imported source history: one journal per source cash transaction (on its
 * own date, bank account against the effective account of the transaction's category), one per transfer
 * pair (destination against source) and one per opening balance (bank against an explicit equity account).
 *
 * Every journal goes through LedgerService::postHistoricalJournal (ledger.post, period lock, replay by
 * key). Keys are deterministic per source record, so a replay posts nothing new. Every row-level reason NOT to post is decided by a read-only preflight before the
 * ledger is called: an exception thrown inside the (nested) ledger transaction would mark the caller's
 * import transaction rollback-only. A row with a reason keeps its evidence and is reported, never posted.
 */
final class HistoricalCashPostingService {
    public const TRANSACTION = 'hctx:';
    public const TRANSFER = 'hctr:';
    public const OPENING = 'hcop:';
    /** Same bound as LedgerService::MAX_MINOR: a larger amount is reported, never sent to the ledger. */
    private const MAX_MINOR = 9000000000000;

    public function __construct(
        private LedgerService $ledger,
        private CategoryService $categories,
        private FiscalPeriodService $periods,
        private IDBConnection $db,
        private AccessService $access,
    ) {}

    /**
     * Read-only permission preflight of cash-basis posting: the importer must also be allowed to post to the
     * ledger, use categories and reconcile/manage bank evidence. Without them nothing is posted and every
     * row is reported as ledger_permission_denied; the import of the evidence itself is unaffected.
     */
    public function permissionReason(int $spaceId): ?string {
        try {
            foreach (['ledger.post', 'categories.use', 'bank.reconcile', 'bank.manage'] as $capability) {
                $this->access->requireFinancialCapability($spaceId, $capability);
            }
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'permission_denied') {
                throw $e;
            }
            return 'ledger_permission_denied';
        }
        return null;
    }

    /** Deterministic journal key of one source record (53 characters, ledger key alphabet). */
    public static function key(string $prefix, string $system, string $companyId, string $sourceId): string {
        if (!in_array($prefix, [self::TRANSACTION, self::TRANSFER, self::OPENING], true)) {
            throw new \InvalidArgumentException('invalid_historical_cash_key');
        }
        return $prefix . substr(hash('sha256', json_encode(['librefinance.historical-cash.v1', $prefix,
            $system, $companyId, $sourceId], JSON_THROW_ON_ERROR)), 0, 48);
    }

    /** Memo of a historical journal: non-empty, single line, at most 255 characters. */
    public static function memo(string $text, string $fallback): string {
        $text = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        if ($text === '') {
            $text = $fallback;
        }
        return mb_strlen($text) > 255 ? mb_substr($text, 0, 254) . '…' : $text;
    }

    /**
     * One source cash transaction: the bank account receives (inflow) or pays (outflow) the amount; the
     * counter leg is the effective account of the transaction's category or, for a transaction without one,
     * the counter account the source names (an active non-bank leaf, e.g. transfers in transit).
     *
     * @return array{journalId:?int,replayed:bool,reason:?string}
     */
    public function postTransaction(int $spaceId, string $key, string $date, string $memo, int $bankAccountId,
        int $amountMinor, bool $inflow, ?int $categoryId, ?int $counterAccountId = null): array {
        $signed = $inflow ? $amountMinor : -$amountMinor;
        // A counter account named by the source (no category) is part of what the replay must match.
        $existing = $this->existingJournal($spaceId, $key, $date, [$bankAccountId => $signed]
            + ($categoryId === null && $counterAccountId !== null ? [$counterAccountId => -$signed] : []),
            $categoryId);
        if ($existing !== null) {
            return $existing;
        }
        if ($amountMinor <= 0 || $amountMinor > self::MAX_MINOR) {
            return self::unresolved('amount_invalid');
        }
        if ($categoryId === null && $counterAccountId === null) {
            return self::unresolved('category_missing');
        }
        if ($this->periods->lockPeriodClosed($spaceId, $date)) {
            return self::unresolved('fiscal_period_closed');
        }
        try {
            $counterId = $categoryId === null ? $counterAccountId
                : $this->categories->resolveForHistoricalPosting($spaceId, $categoryId);
        } catch (DomainException $e) {
            if (!in_array($e->getMessage(), ['category_not_found', 'category_account_unresolved',
                'category_account_incompatible', 'category_cycle', 'category_parent_not_found',
                'category_depth_exceeded'], true)) {
                throw $e;
            }
            return self::unresolved($e->getMessage());
        }
        $reason = $this->accountsReason($spaceId, [$bankAccountId], $counterId);
        if ($reason !== null) {
            return self::unresolved($reason);
        }
        return $this->post($spaceId, $key, $date, $memo, $bankAccountId, $counterId, $amountMinor, $inflow,
            $categoryId);
    }

    /**
     * One transfer pair: the destination bank account receives what the source bank account pays.
     *
     * @return array{journalId:?int,replayed:bool,reason:?string}
     */
    public function postTransfer(int $spaceId, string $key, string $date, string $memo, int $fromAccountId,
        int $toAccountId, int $amountMinor): array {
        $existing = $this->existingJournal($spaceId, $key, $date,
            [$toAccountId => $amountMinor, $fromAccountId => -$amountMinor], null);
        if ($existing !== null) {
            return $existing;
        }
        if ($amountMinor <= 0 || $amountMinor > self::MAX_MINOR) {
            return self::unresolved('amount_invalid');
        }
        if ($fromAccountId === $toAccountId) {
            return self::unresolved('same_target_account');
        }
        if ($this->periods->lockPeriodClosed($spaceId, $date)) {
            return self::unresolved('fiscal_period_closed');
        }
        $reason = $this->accountsReason($spaceId, [$fromAccountId, $toAccountId], null);
        if ($reason !== null) {
            return self::unresolved($reason);
        }
        return $this->post($spaceId, $key, $date, $memo, $toAccountId, $fromAccountId, $amountMinor, true, null);
    }

    /**
     * Opening balance of one bank account against an explicit equity account (a negative opening, an
     * overdraft, credits the bank account).
     *
     * @return array{journalId:?int,replayed:bool,reason:?string}
     */
    public function postOpening(int $spaceId, string $key, string $date, string $memo, int $bankAccountId,
        int $equityAccountId, int $openingMinor): array {
        $existing = $this->existingJournal($spaceId, $key, $date,
            [$bankAccountId => $openingMinor, $equityAccountId => -$openingMinor], null);
        if ($existing !== null) {
            return $existing;
        }
        if ($openingMinor === 0 || abs($openingMinor) > self::MAX_MINOR) {
            return self::unresolved('amount_invalid');
        }
        if ($this->hasOtherOpening($spaceId, $bankAccountId)) {
            return self::unresolved('opening_exists');
        }
        if ($this->periods->lockPeriodClosed($spaceId, $date)) {
            return self::unresolved('fiscal_period_closed');
        }
        $reason = $this->accountsReason($spaceId, [$bankAccountId], $equityAccountId, 'equity');
        if ($reason !== null) {
            return self::unresolved($reason);
        }
        return $this->post($spaceId, $key, $date, $memo, $bankAccountId, $equityAccountId, abs($openingMinor),
            $openingMinor > 0, null);
    }

    /**
     * Cash-basis journals of the recorded source payments of one imported document: each payment is one
     * journal on its own date, bank account against its own category (an inflow for a sales invoice, an
     * outflow for a bill). Called inside the document page transaction, right after the history is recorded.
     *
     * @param array{system:string,companyId:string,instanceId:string} $source
     * @param list<array<string,mixed>> $rows proven rows with accountId, categoryId and categoryUnmapped
     * @return array{posted:int,replayed:int,unresolved:list<array{sourceId:string,reason:string}>}
     */
    public function postDocumentPayments(int $spaceId, array $source, int $invoiceId, array $rows): array {
        $q = $this->db->getQueryBuilder();
        $q->select('number')->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $number = (string)($q->executeQuery()->fetchOne() ?: $invoiceId);
        $out = ['posted' => 0, 'replayed' => 0, 'unresolved' => []];
        $denied = $this->permissionReason($spaceId);
        if ($denied !== null) {
            foreach ($rows as $row) {
                $out['unresolved'][] = ['sourceId' => (string)$row['sourceId'], 'reason' => $denied];
            }
            return $out;
        }
        foreach ($rows as $row) {
            $sourceId = (string)$row['sourceId'];
            if (($row['categoryUnmapped'] ?? false) === true) {
                $out['unresolved'][] = ['sourceId' => $sourceId, 'reason' => 'category_unmapped'];
                continue;
            }
            $r = $this->postTransaction($spaceId, self::key(self::TRANSACTION, $source['system'],
                $source['companyId'], $sourceId), (string)$row['bookingDate'],
                self::memo('Payment ' . $number, 'Payment ' . $sourceId), (int)$row['accountId'],
                (int)$row['amountMinor'], $row['direction'] === 'in', $row['categoryId'] ?? null);
            if ($r['reason'] !== null) {
                $out['unresolved'][] = ['sourceId' => $sourceId, 'reason' => $r['reason']];
                continue;
            }
            $out[$r['replayed'] ? 'replayed' : 'posted']++;
        }
        return $out;
    }

    /** @return array{journalId:?int,replayed:bool,reason:?string} */
    private function post(int $spaceId, string $key, string $date, string $memo, int $bankAccountId,
        int $counterId, int $amountMinor, bool $inflow, ?int $categoryId): array {
        $signed = $inflow ? $amountMinor : -$amountMinor;
        $result = $this->ledger->postHistoricalJournal($spaceId, $date, $memo, $key, [
            ['accountId' => $bankAccountId, 'functionalMinor' => $signed, 'kind' => 'conversion'],
            ['accountId' => $counterId, 'functionalMinor' => -$signed, 'kind' => 'conversion'],
        ], $categoryId);
        return ['journalId' => (int)$result['id'], 'replayed' => (bool)$result['replayed'], 'reason' => null];
    }

    /** @return array{journalId:null,replayed:false,reason:string} */
    private static function unresolved(string $reason): array {
        return ['journalId' => null, 'replayed' => false, 'reason' => $reason];
    }

    /**
     * A key already posted is a replay: the existing journal is returned and nothing is written. The replay
     * must describe the same journal (date, category and the given legs); a source record that changed
     * after it was posted is reported as journal_conflict and left for review, never silently kept.
     *
     * @param array<int,int> $legs account id => signed amount that the existing journal must carry
     * @return ?array{journalId:?int,replayed:bool,reason:?string}
     */
    private function existingJournal(int $spaceId, string $key, string $date, array $legs,
        ?int $categoryId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'effective_on', 'category_id')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('external_key', $q->createNamedParameter($key)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            return null;
        }
        $id = (int)$row['id'];
        $storedCategory = $row['category_id'] === null ? null : (int)$row['category_id'];
        if (substr((string)$row['effective_on'], 0, 10) !== $date || $storedCategory !== $categoryId) {
            return self::unresolved('journal_conflict');
        }
        $p = $this->db->getQueryBuilder();
        $p->select('account_id', 'amount_minor')->from('lf_postings')
            ->where($p->expr()->eq('space_id', $p->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($p->expr()->eq('journal_id', $p->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $stored = [];
        foreach ($p->executeQuery()->fetchAllAssociative() as $post) {
            $stored[(int)$post['account_id']] = ($stored[(int)$post['account_id']] ?? 0) + (int)$post['amount_minor'];
        }
        foreach ($legs as $accountId => $amount) {
            if (($stored[$accountId] ?? null) !== $amount) {
                return self::unresolved('journal_conflict');
            }
        }
        return ['journalId' => $id, 'replayed' => true, 'reason' => null];
    }

    /** An opening posted for this account by another path (manual opening balances) is never doubled. */
    private function hasOtherOpening(int $spaceId, int $bankAccountId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('j.id')->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', $q->expr()->eq('j.id', 'p.journal_id'))
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.account_id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->orX(
                $q->expr()->like('j.external_key', $q->createNamedParameter('opening:%')),
                $q->expr()->like('j.external_key', $q->createNamedParameter(self::OPENING . '%'))))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /**
     * Read-only account preflight of a new historical journal: every bank account is a bank leaf of one
     * currency (it may be inactive: history of an account archived at the source); the counter account
     * (if any) is an active leaf of that currency and, for an opening, of class equity.
     *
     * @param list<int> $bankAccountIds
     */
    private function accountsReason(int $spaceId, array $bankAccountIds, ?int $counterId,
        ?string $counterClass = null): ?string {
        $ids = array_values(array_unique(array_merge($bankAccountIds, $counterId === null ? [] : [$counterId])));
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'active', 'is_bank', 'kind', 'class', 'currency')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        $rows = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $rows[(int)$row['id']] = $row;
        }
        $currencies = [];
        foreach ($bankAccountIds as $id) {
            $row = $rows[$id] ?? null;
            if ($row === null || !(bool)$row['is_bank']
                || ($row['kind'] ?? AccountHierarchy::KIND_LEAF) !== AccountHierarchy::KIND_LEAF) {
                return 'account_not_bank';
            }
            $currencies[] = (string)$row['currency'];
        }
        if ($counterId !== null) {
            $row = $rows[$counterId] ?? null;
            if ($row === null || !(bool)$row['active'] || (bool)$row['is_bank']
                || ($row['kind'] ?? AccountHierarchy::KIND_LEAF) !== AccountHierarchy::KIND_LEAF
                || ($counterClass !== null && (string)$row['class'] !== $counterClass)) {
                return 'counter_account_incompatible';
            }
            $currencies[] = (string)$row['currency'];
        }
        if (count(array_unique($currencies)) !== 1) {
            return 'currency_mismatch';
        }
        // Legs carry functional amounts only: an account in another currency would need an original amount
        // and rate the source does not give, so its history stays as pending evidence.
        $c = $this->db->getQueryBuilder();
        $c->select('currency')->from('lf_spaces')
            ->where($c->expr()->eq('id', $c->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if ((string)$c->executeQuery()->fetchOne() !== $currencies[0]) {
            return 'currency_not_functional';
        }
        // A historical journal carries no custom field values: a required active journal field would make the
        // ledger refuse it inside its own transaction, so it is reported here instead.
        $f = $this->db->getQueryBuilder();
        $f->select('id')->from('lf_custom_fields')
            ->where($f->expr()->eq('space_id', $f->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($f->expr()->eq('entity_kind', $f->createNamedParameter('journal')))
            ->andWhere($f->expr()->eq('required', $f->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($f->expr()->eq('active', $f->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->setMaxResults(1);
        return $f->executeQuery()->fetchOne() === false ? null : 'journal_custom_field_required';
    }
}
