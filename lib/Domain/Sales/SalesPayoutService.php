<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Sales;

use DomainException;
use OCA\LibreFinance\Domain\Banking\BankingService;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Deposits the closings made the shop expect, and the bank entries that paid them.
 *
 * One bank entry may pay many deposits or a part of one. It moves the money from the account of the
 * payment method to the bank and is never a new sale. A reversed entry opens its deposits again.
 */
final class SalesPayoutService {
    private const PAGE = 200;
    private const MAX_ITEMS = 200;

    public function __construct(
        private AccessService $access,
        private SalesStoreService $stores,
        private BankingService $banking,
        private LedgerService $ledger,
        private FiscalPeriodService $periods,
        private WriteService $writer,
        private IDBConnection $db,
        private BusinessClock $clock,
    ) {}

    /**
     * Deposits not fully paid yet, in the order they are expected.
     *
     * @return array{deposits:list<array<string,mixed>>,totalOpenMinor:int}
     */
    public function open(int $spaceId, int $storeId = 0): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $deposits = array_values(array_filter($this->deposits($spaceId, $storeId), static fn(array $d): bool => $d['openMinor'] !== 0));
        return ['deposits' => array_slice($deposits, 0, self::PAGE), 'totalOpenMinor' => array_sum(array_column($deposits, 'openMinor'))];
    }

    /**
     * Record a pending bank entry as the payment of deposits, and reconcile it.
     *
     * @param list<array{depositId:int,amountMinor:int}> $items
     * @param int $feeMinor kept by the payment company beyond what the closings said
     * @return array{transactionId:int,journalId:int,amountMinor:int}
     */
    public function record(int $spaceId, int $transactionId, array $items, int $feeMinor = 0): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $this->access->requireFinancialCapability($spaceId, 'bank.reconcile');
        $chosen = self::items($items);
        if ($feeMinor < 0) {
            throw new DomainException('invalid_sales_payout');
        }
        $this->db->beginTransaction();
        try {
            $line = $this->line($spaceId, $transactionId);
            $this->periods->assertPostingAllowed($spaceId, $line['date']);
            $storeId = $this->storeOf($spaceId, array_keys($chosen));
            $this->stores->lock($spaceId, $storeId);
            // Read again behind the lock: another person may have used this bank entry.
            $line = $this->line($spaceId, $transactionId);
            if ($line['status'] !== 'pending') {
                throw new DomainException('bank_transaction_matched');
            }
            if ($line['amount'] === 0 || array_sum($chosen) - $feeMinor !== $line['amount']) {
                throw new DomainException('sales_payout_mismatch');
            }
            $deposits = array_column($this->deposits($spaceId, $storeId), null, 'id');
            $legs = [$line['account'] => $line['amount']];
            foreach ($chosen as $depositId => $minor) {
                $deposit = $deposits[$depositId] ?? throw new DomainException('sales_deposit_not_found');
                if (($minor > 0) !== ($deposit['openMinor'] > 0) || abs($minor) > abs($deposit['openMinor'])) {
                    throw new DomainException('sales_deposit_exceeded');
                }
                $legs[$deposit['accountId']] = ($legs[$deposit['accountId']] ?? 0) - $minor;
            }
            if ($feeMinor > 0) {
                $fees = $this->stores->mapping($spaceId, $storeId)['roles']['paymentFees']
                    ?? throw new DomainException('closing_mapping_incomplete');
                $legs[$fees] = ($legs[$fees] ?? 0) + $feeMinor;
            }
            $legs = array_filter($legs);
            $journal = $this->ledger->postJournal($spaceId, $line['date'], mb_substr($line['description'], 0, 255) ?: 'Repasse de vendas',
                'sales-payout:' . $transactionId . ':' . $this->attempt($spaceId, $transactionId),
                array_map(static fn(int $account, int $minor): array => ['accountId' => $account,
                    'functionalMinor' => $minor, 'kind' => 'conversion'], array_keys($legs), array_values($legs)));
            if ($journal['replayed']) {
                throw new DomainException('idempotency_conflict');
            }
            $journalId = (int)$journal['id'];
            $this->banking->match($spaceId, $transactionId, $journalId);
            $now = $this->clock->timestamp();
            foreach ($chosen as $depositId => $minor) {
                $this->writer->insert('lf_sales_payouts', ['space_id' => $spaceId, 'deposit_id' => $depositId,
                    'transaction_id' => $transactionId, 'journal_id' => $journalId, 'amount_minor' => $minor,
                    'created_by' => $this->access->uid(), 'created_at' => $now]);
            }
            $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(),
                'action' => 'sales_payout.recorded', 'entity' => 'journal', 'entity_id' => $journalId, 'occurred_at' => $now]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['transactionId' => $transactionId, 'journalId' => $journalId, 'amountMinor' => $line['amount']];
    }

    /**
     * @param array<array-key,mixed> $items
     * @return array<int,int> amount by deposit
     */
    public static function items(array $items): array {
        $chosen = [];
        if ($items === [] || count($items) > self::MAX_ITEMS || !array_is_list($items)) {
            throw new DomainException('invalid_sales_payout');
        }
        foreach ($items as $item) {
            $id = is_array($item) ? $item['depositId'] ?? null : null;
            $minor = is_array($item) ? $item['amountMinor'] ?? null : null;
            if (!is_int($id) || $id < 1 || !is_int($minor) || $minor === 0 || isset($chosen[$id])) {
                throw new DomainException('invalid_sales_payout');
            }
            $chosen[$id] = $minor;
        }
        return $chosen;
    }

    /** @return list<array<string,mixed>> */
    private function deposits(int $spaceId, int $storeId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('d.id', 'd.store_id', 'd.method', 'd.account_id', 'd.expected_on', 'd.amount_minor', 'c.business_date', 'c.external_id')
            ->selectAlias('s.name', 'store_name')
            ->from('lf_sales_deposits', 'd')
            ->innerJoin('d', DailySalesService::CLOSINGS, 'c', 'c.id = d.closing_id')
            ->innerJoin('d', 'lf_sales_stores', 's', 's.id = d.store_id')
            ->where($q->expr()->eq('d.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $p = $this->db->getQueryBuilder();
        $p->select('p.deposit_id')->selectAlias($p->func()->sum('p.amount_minor'), 'paid')
            ->from('lf_sales_payouts', 'p')
            ->innerJoin('p', 'lf_sales_deposits', 'd', 'd.id = p.deposit_id')
            ->leftJoin('p', 'lf_journals', 'r', $p->expr()->andX(
                $p->expr()->eq('r.reversed_journal_id', 'p.journal_id'), $p->expr()->eq('r.space_id', 'p.space_id')))
            ->where($p->expr()->eq('p.space_id', $p->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($p->expr()->isNull('r.id'))->groupBy('p.deposit_id');
        if ($storeId > 0) {
            $q->andWhere($q->expr()->eq('d.store_id', $q->createNamedParameter($storeId, IQueryBuilder::PARAM_INT)));
            $p->andWhere($p->expr()->eq('d.store_id', $p->createNamedParameter($storeId, IQueryBuilder::PARAM_INT)));
        }
        $paid = array_column($p->executeQuery()->fetchAllAssociative(), 'paid', 'deposit_id');
        $deposits = array_map(static fn(array $row): array => ['id' => (int)$row['id'], 'storeId' => (int)$row['store_id'],
            'storeName' => (string)$row['store_name'], 'closingId' => (string)$row['external_id'],
            'businessDate' => (string)$row['business_date'], 'method' => (string)$row['method'], 'accountId' => (int)$row['account_id'],
            'expectedOn' => $row['expected_on'] === null ? null : (string)$row['expected_on'],
            'amountMinor' => (int)$row['amount_minor'],
            'openMinor' => (int)$row['amount_minor'] - (int)($paid[$row['id']] ?? 0)],
            $q->executeQuery()->fetchAllAssociative());
        usort($deposits, static fn(array $a, array $b): int =>
            [$a['expectedOn'] ?? $a['businessDate'], $a['id']] <=> [$b['expectedOn'] ?? $b['businessDate'], $b['id']]);
        return $deposits;
    }

    /** @param list<int> $depositIds */
    private function storeOf(int $spaceId, array $depositIds): int {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'store_id')->from('lf_sales_deposits')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter($depositIds, IQueryBuilder::PARAM_INT_ARRAY)));
        $rows = $q->executeQuery()->fetchAllAssociative();
        if (count($rows) !== count($depositIds)) {
            throw new DomainException('sales_deposit_not_found');
        }
        $stores = array_values(array_unique(array_map(intval(...), array_column($rows, 'store_id'))));
        if (count($stores) !== 1) {
            throw new DomainException('invalid_sales_payout');
        }
        return $stores[0];
    }

    /** @return array{account:int,date:string,amount:int,description:string,status:string} */
    private function line(int $spaceId, int $transactionId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('bank_account_id', 'booking_date', 'amount_minor', 'description', 'status')->from('lfb_transactions')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('bank_transaction_not_found');
        }
        return ['account' => (int)$row['bank_account_id'], 'date' => (string)$row['booking_date'],
            'amount' => (int)$row['amount_minor'], 'description' => trim((string)$row['description']), 'status' => (string)$row['status']];
    }

    /** A bank entry released and reversed may be recorded again, with a key of its own. */
    private function attempt(int $spaceId, int $transactionId): int {
        $q = $this->db->getQueryBuilder();
        $q->selectDistinct('journal_id')->from('lf_sales_payouts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('transaction_id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)));
        return count($q->executeQuery()->fetchFirstColumn()) + 1;
    }
}
