<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Sales;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\JournalClaimService;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Closings of the daily sales of external systems (docs/DAILY-SALES.md).
 *
 * A closing arrives from a file or with the credential of its store and only waits: a member with
 * ledger.post sees the entry and posts it. A corrected closing posts the difference in a new entry.
 */
final class DailySalesService {
    public const CLAIM_MODULE = 'librefinance_sales';
    public const CLOSINGS = 'lf_sales_closings';
    private const PAGE = 50;
    private const STATUSES = ['received', 'posted', 'superseded', 'discarded'];

    public function __construct(
        private AccessService $access,
        private SalesStoreService $stores,
        private LedgerService $ledger,
        private JournalClaimService $claims,
        private FiscalPeriodService $periods,
        private WriteService $writer,
        private IDBConnection $db,
        private BusinessClock $clock,
    ) {}

    /** @return array<string,mixed> */
    public function list(int $spaceId, string $status = '', int $beforeId = 0): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        if ($beforeId < 0 || ($status !== '' && !in_array($status, self::STATUSES, true))) {
            throw new DomainException('invalid_filter');
        }
        $q = $this->select($spaceId);
        if ($status !== '') {
            $q->andWhere($q->expr()->eq('c.status', $q->createNamedParameter($status)));
        }
        if ($beforeId > 0) {
            $q->andWhere($q->expr()->lt('c.id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
        }
        $rows = $q->orderBy('c.id', 'DESC')->setMaxResults(self::PAGE + 1)->executeQuery()->fetchAllAssociative();
        $page = array_slice($rows, 0, self::PAGE);
        return ['closings' => array_map(self::summary(...), $page),
            'nextBeforeId' => count($rows) > self::PAGE ? (int)$page[self::PAGE - 1]['id'] : null];
    }

    /**
     * One closing with the entry it makes, or would make.
     *
     * @return array<string,mixed>
     */
    public function get(int $spaceId, int $closingId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $row = $this->row($spaceId, $closingId);
        return self::summary($row) + ['content' => self::content($row),
            'entry' => $row['status'] === 'received' ? $this->entry($spaceId, $row) : null];
    }

    /**
     * A file chosen by a member: the CSV form or the JSON of the same format.
     *
     * @return array<string,mixed>
     */
    public function receiveFile(int $spaceId, string $content): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        if (strlen($content) > 1_048_576) {
            throw new DomainException('closing_invalid_file');
        }
        if (str_starts_with(ltrim($content, "\xEF\xBB\xBF \t\r\n"), '{')) {
            $json = json_decode(ltrim($content, "\xEF\xBB\xBF"), true, 8);
            $closing = DailyClosing::normalize(is_array($json) ? $json : throw new DomainException('closing_invalid_file'));
        } else {
            $closing = DailyClosing::fromCsv($content, CurrencyMetadata::precision($this->stores->currency($spaceId)));
        }
        $store = $this->stores->byCode($spaceId, $closing['store']) ?? throw new DomainException('sales_store_not_found');
        $received = $this->receive($spaceId, (int)$store['id'], $closing, 'file', $this->access->uid(), $this->access->uid());
        return $this->get($spaceId, $received['id']) + ['replayed' => $received['replayed']];
    }

    /**
     * The external system itself. The credential decides the store and the workspace, and the answer
     * says nothing about the books.
     *
     * @param array<array-key,mixed> $closing
     * @return array{closingId:string,revision:int,status:string,replayed:bool}
     */
    public function receiveFromSystem(string $token, array $closing): array {
        $credential = $this->stores->authenticate($token);
        $closing = DailyClosing::normalize($closing);
        if ($closing['store'] !== $credential['code']) {
            throw new DomainException('closing_wrong_store');
        }
        $received = $this->receive($credential['spaceId'], $credential['storeId'], $closing, 'api', null,
            'sales-token:' . $credential['tokenId']);
        return ['closingId' => $closing['closingId'], 'revision' => $closing['revision'],
            'status' => 'received', 'replayed' => $received['replayed']];
    }

    /**
     * Post the entry the member saw: the whole closing, or what a correction changes.
     *
     * @return array<string,mixed>
     */
    public function post(int $spaceId, int $closingId, string $previewHash, ?string $postOn = null): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $this->db->beginTransaction();
        try {
            $row = $this->row($spaceId, $closingId);
            if ($row['status'] !== 'received') {
                throw new DomainException('closing_status_conflict');
            }
            $date = $this->postingDate($spaceId, $row, $postOn);
            $this->periods->assertPostingAllowed($spaceId, $date);
            // The store row serializes every decision about its closings and deposits.
            $this->stores->lock($spaceId, (int)$row['store_id']);
            $row = $this->row($spaceId, $closingId);
            $entry = $this->entry($spaceId, $row);
            if ($row['status'] !== 'received') {
                throw new DomainException('closing_status_conflict');
            }
            if ($entry['missing'] !== ['roles' => [], 'methods' => [], 'categories' => []]) {
                throw new DomainException('closing_mapping_incomplete');
            }
            if (!hash_equals($entry['previewHash'], $previewHash)) {
                throw new DomainException('closing_preview_changed');
            }
            $journalId = null;
            if ($entry['lines'] !== []) {
                $memo = mb_substr(($entry['adjusts'] === null ? 'Vendas ' : 'Ajuste de vendas ')
                    . $row['store_name'] . ' ' . $row['business_date'] . ' ' . $row['external_id'], 0, 255);
                $journal = $this->ledger->postJournal($spaceId, $date, $memo, 'sales-closing:' . $closingId,
                    array_map(static fn(array $line): array => ['accountId' => $line['accountId'],
                        'functionalMinor' => $line['amountMinor'], 'kind' => 'conversion'], $entry['lines']));
                if ($journal['replayed']) {
                    throw new DomainException('idempotency_conflict');
                }
                $journalId = (int)$journal['id'];
                // Reversing it by hand would make the next correction wrong: a correction is the way back.
                $this->claims->claim($spaceId, $journalId, self::CLAIM_MODULE, 'closing:' . $closingId);
            }
            $now = $this->clock->timestamp();
            foreach ($entry['deposits'] as $deposit) {
                $this->writer->insert('lf_sales_deposits', ['space_id' => $spaceId, 'store_id' => (int)$row['store_id'],
                    'closing_id' => $closingId, 'method' => $deposit['method'], 'account_id' => $deposit['accountId'],
                    'expected_on' => $deposit['expectedOn'], 'amount_minor' => $deposit['amountMinor'], 'created_at' => $now]);
            }
            $this->writer->update(self::CLOSINGS, ['status' => 'posted', 'journal_id' => $journalId,
                'ledger_json' => json_encode($this->position($spaceId, $row), JSON_THROW_ON_ERROR),
                'decided_by' => $this->access->uid(), 'decided_at' => $now], ['id' => $closingId]);
            $this->audit($spaceId, $closingId, 'posted', $this->access->uid(), $now);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->get($spaceId, $closingId);
    }

    /** @return array<string,mixed> */
    public function discard(int $spaceId, int $closingId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $this->db->beginTransaction();
        try {
            $row = $this->row($spaceId, $closingId);
            $this->stores->lock($spaceId, (int)$row['store_id']);
            if ($this->row($spaceId, $closingId)['status'] !== 'received') {
                throw new DomainException('closing_status_conflict');
            }
            $now = $this->clock->timestamp();
            $this->writer->update(self::CLOSINGS, ['status' => 'discarded', 'decided_by' => $this->access->uid(),
                'decided_at' => $now], ['id' => $closingId]);
            $this->audit($spaceId, $closingId, 'discarded', $this->access->uid(), $now);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->get($spaceId, $closingId);
    }

    /**
     * @param array<string,mixed> $closing canonical
     * @return array{id:int,replayed:bool}
     */
    private function receive(int $spaceId, int $storeId, array $closing, string $source, ?string $uid, string $actor): array {
        if ($closing['currency'] !== $this->stores->currency($spaceId)) {
            throw new DomainException('closing_currency_mismatch');
        }
        // One day of tolerance: the clock of the store may be ahead of the workspace.
        $latest = (new DateTimeImmutable($this->clock->today($spaceId)))->modify('+1 day')->format('Y-m-d');
        if ($closing['businessDate'] > $latest) {
            throw new DomainException('invalid_closing_date');
        }
        $hash = DailyClosing::hash($closing);
        $this->db->beginTransaction();
        try {
            $this->stores->lock($spaceId, $storeId);
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'revision', 'payload_hash', 'status', 'business_date')->from(self::CLOSINGS)
                ->where($q->expr()->eq('store_id', $q->createNamedParameter($storeId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('external_id', $q->createNamedParameter($closing['closingId'])))
                ->orderBy('revision', 'DESC');
            $previous = $q->executeQuery()->fetchAllAssociative();
            foreach ($previous as $row) {
                if ((int)$row['revision'] === $closing['revision']) {
                    if ($row['payload_hash'] !== $hash) {
                        throw new DomainException('closing_revision_conflict');
                    }
                    $this->db->commit();
                    return ['id' => (int)$row['id'], 'replayed' => true];
                }
            }
            if ($previous !== [] && (int)$previous[0]['revision'] > $closing['revision']) {
                throw new DomainException('closing_outdated');
            }
            if ($previous !== [] && $previous[0]['business_date'] !== $closing['businessDate']) {
                throw new DomainException('closing_date_changed');
            }
            foreach ($previous as $row) {
                if ($row['status'] === 'received') {
                    $this->writer->update(self::CLOSINGS, ['status' => 'superseded'], ['id' => (int)$row['id']]);
                }
            }
            $now = $this->clock->timestamp();
            $this->writer->insert(self::CLOSINGS, ['space_id' => $spaceId, 'store_id' => $storeId,
                'external_id' => $closing['closingId'], 'revision' => $closing['revision'],
                'business_date' => $closing['businessDate'],
                'payload_json' => json_encode($closing, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'payload_hash' => $hash,
                'status' => 'received', 'source' => $source, 'received_by' => $uid, 'received_at' => $now]);
            $id = (int)$this->db->lastInsertId('*PREFIX*' . self::CLOSINGS);
            $this->audit($spaceId, $id, 'received', $actor, $now);
            $this->db->commit();
            return ['id' => $id, 'replayed' => false];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION
                ? new DomainException('concurrent_change', previous: $e) : $e;
        }
    }

    /**
     * What posting this closing would write, against what its earlier revisions already wrote.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function entry(int $spaceId, array $row): array {
        $closing = self::content($row);
        $mapping = $this->stores->mapping($spaceId, (int)$row['store_id']);
        $missing = [];
        foreach (DailyClosing::needs($closing) as $kind => $names) {
            $missing[$kind] = array_values(array_filter($names,
                static fn(string $name): bool => !isset($mapping[$kind][$name])));
        }
        $prior = $this->posted((int)$row['store_id'], (string)$row['external_id'], (int)$row['revision']);
        $entry = ['adjusts' => $prior === null ? null : (int)$prior['revision'], 'missing' => $missing,
            'lines' => [], 'deposits' => [], 'previewHash' => '',
            'otherClosings' => $this->sameDay($row), 'salesAlreadyPostedMinor' => $this->salesPosted($spaceId, $row, $mapping)];
        if (array_filter($missing) !== []) {
            return $entry;
        }
        $position = $this->position($spaceId, $row);
        $old = $prior === null ? ['ledger' => [], 'deposits' => []] : json_decode((string)$prior['ledger_json'], true, 8, JSON_THROW_ON_ERROR);
        foreach (DailyClosing::difference($position['ledger'], $old['ledger']) as $account => $minor) {
            $entry['lines'][] = ['accountId' => (int)$account, 'amountMinor' => $minor];
        }
        foreach (DailyClosing::difference($position['deposits'], $old['deposits']) as $key => $minor) {
            [$method, $expectedOn, $account] = explode('|', (string)$key);
            $entry['deposits'][] = ['method' => $method, 'expectedOn' => $expectedOn === '' ? null : $expectedOn,
                'accountId' => (int)$account, 'amountMinor' => $minor];
        }
        $entry['previewHash'] = hash('sha256', json_encode([$row['id'], $entry['adjusts'], $entry['lines'], $entry['deposits']], JSON_THROW_ON_ERROR));
        return $entry;
    }

    /**
     * Everything the closing means in the books: totals per account and money still to arrive.
     *
     * @param array<string,mixed> $row
     * @return array{ledger:array<int,int>,deposits:array<string,int>}
     */
    private function position(int $spaceId, array $row): array {
        $closing = self::content($row);
        $mapping = $this->stores->mapping($spaceId, (int)$row['store_id']);
        $cash = $this->stores->bankAccounts($spaceId, array_values($mapping['methods']));
        $deposits = [];
        foreach (DailyClosing::deposits($closing) as $deposit) {
            $account = $mapping['methods'][$deposit['method']];
            // Paid straight into a cash or bank account: the money is already there.
            if (!in_array($account, $cash, true)) {
                $key = $deposit['method'] . '|' . $deposit['expectedOn'] . '|' . $account;
                $deposits[$key] = $deposit['amountMinor'];
            }
        }
        return ['ledger' => DailyClosing::ledger($closing, $mapping), 'deposits' => array_filter($deposits)];
    }

    /** @param array<string,mixed> $row */
    private function postingDate(int $spaceId, array $row, ?string $postOn): string {
        $businessDate = (string)$row['business_date'];
        if ($postOn === null || $postOn === $businessDate) {
            return $businessDate;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $postOn);
        $correction = $this->posted((int)$row['store_id'], (string)$row['external_id'], (int)$row['revision']) !== null;
        // Only a correction may move, for example out of a month that was closed in the meantime.
        if ($date === false || $date->format('Y-m-d') !== $postOn || !$correction
            || $postOn < $businessDate || $postOn > $this->clock->today($spaceId)) {
            throw new DomainException('invalid_closing_date');
        }
        return $postOn;
    }

    /** @return ?array<string,mixed> the last posted revision before this one */
    private function posted(int $storeId, string $externalId, int $revision): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'revision', 'ledger_json')->from(self::CLOSINGS)
            ->where($q->expr()->eq('store_id', $q->createNamedParameter($storeId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('external_id', $q->createNamedParameter($externalId)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('posted')))
            ->andWhere($q->expr()->lt('revision', $q->createNamedParameter($revision, IQueryBuilder::PARAM_INT)))
            ->orderBy('revision', 'DESC')->setMaxResults(1);
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /**
     * Other closings of the same store and day: one of them may be the same sales with another name.
     *
     * @param array<string,mixed> $row
     * @return list<string>
     */
    private function sameDay(array $row): array {
        $q = $this->db->getQueryBuilder();
        $q->selectDistinct('external_id')->from(self::CLOSINGS)
            ->where($q->expr()->eq('store_id', $q->createNamedParameter((int)$row['store_id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('business_date', $q->createNamedParameter((string)$row['business_date'])))
            ->andWhere($q->expr()->neq('external_id', $q->createNamedParameter((string)$row['external_id'])))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(['received', 'posted'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('external_id')->setMaxResults(20);
        return array_map(strval(...), $q->executeQuery()->fetchFirstColumn());
    }

    /**
     * Sales of the day that reached the same accounts by another way, such as an invoice.
     *
     * @param array<string,mixed> $row
     * @param array{categories:array<string,int>} $mapping
     */
    private function salesPosted(int $spaceId, array $row, array $mapping): int {
        $accounts = array_values(array_unique($mapping['categories']));
        if ($accounts === []) {
            return 0;
        }
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->sum('p.amount_minor'))->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id')
            ->leftJoin('j', self::CLOSINGS, 'c', $q->expr()->andX(
                $q->expr()->eq('c.journal_id', 'j.id'), $q->expr()->eq('c.space_id', 'j.space_id')))
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.effective_on', $q->createNamedParameter((string)$row['business_date'])))
            ->andWhere($q->expr()->in('p.account_id', $q->createNamedParameter($accounts, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->isNull('c.id'));
        return -(int)$q->executeQuery()->fetchOne();
    }

    private function select(int $spaceId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        return $q->select('c.*')->selectAlias('s.name', 'store_name')->from(self::CLOSINGS, 'c')
            ->innerJoin('c', 'lf_sales_stores', 's', 's.id = c.store_id')
            ->where($q->expr()->eq('c.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
    }

    /** @return array<string,mixed> */
    private function row(int $spaceId, int $closingId): array {
        $q = $this->select($spaceId);
        $q->andWhere($q->expr()->eq('c.id', $q->createNamedParameter($closingId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: throw new DomainException('sales_closing_not_found');
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function content(array $row): array {
        return json_decode((string)$row['payload_json'], true, 8, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function summary(array $row): array {
        $closing = self::content($row);
        return ['id' => (int)$row['id'], 'storeId' => (int)$row['store_id'], 'storeName' => (string)$row['store_name'],
            'closingId' => (string)$row['external_id'], 'revision' => (int)$row['revision'],
            'businessDate' => (string)$row['business_date'], 'status' => (string)$row['status'], 'source' => (string)$row['source'],
            'grossSalesMinor' => (int)$closing['grossSalesMinor'],
            'receivedMinor' => array_sum(array_column($closing['payments'], 'amountMinor')),
            'journalId' => $row['journal_id'] === null ? null : (int)$row['journal_id'],
            'receivedAt' => (int)$row['received_at']];
    }

    private function audit(int $spaceId, int $closingId, string $action, string $actor, int $now): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $actor,
            'action' => 'sales_closing.' . $action, 'entity' => 'sales_closing', 'entity_id' => $closingId, 'occurred_at' => $now]);
    }
}
