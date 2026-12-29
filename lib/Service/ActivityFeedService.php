<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IDBConnection;

/**
 * Read-only cash activity projection. The ledger, obligation and bank statement
 * tables remain authoritative. Evidence is never a cash posting. All sources
 * are filtered in SQL before bounded, globally ordered keyset pagination.
 */
final class ActivityFeedService {
    private const PAGE_SIZE = 50;
    private const JOURNAL = 3;
    private const OBLIGATION = 2;
    private const EVIDENCE = 1;
    /** List orders: by date or by the signed amount shown, each either way. */
    public const ORDERS = ['date_desc', 'date_asc', 'amount_desc', 'amount_asc'];

    public function __construct(
        private AccessService $access,
        private ModuleService $modules,
        private IDBConnection $db,
        private CustomFieldService $customFields,
    ) {}

    /** @return array{items:list<array<string,mixed>>,nextCursor:?string} */
    public function list(
        int $spaceId,
        string $cursor = '',
        string $direction = 'all',
        string $state = 'all',
        int $accountId = 0,
        string $search = '',
        string $from = '',
        string $through = '',
        int $categoryId = 0,
        int $contactId = 0,
        int $amountMin = 0,
        int $amountMax = 0,
        string $exclude = '',
        string $order = 'date_desc',
        bool $unlinked = false,
        array $customFields = [],
    ): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.read');
        if (!in_array($direction, ['all', 'in', 'out'], true)
            || !in_array($state, ['all', 'planned', 'posted', 'pending'], true)
            || $accountId < 0 || mb_strlen($search) > 120
            || ($from !== '' && (!preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $from) || !$this->dateValid($from)))
            || ($through !== '' && (!preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $through) || !$this->dateValid($through)))
            || ($from !== '' && $through !== '' && $from > $through)
            || $categoryId < 0 || $contactId < 0 || $amountMin < 0 || $amountMax < 0
            || ($amountMin > 0 && $amountMax > 0 && $amountMin > $amountMax)) {
            throw new DomainException('invalid_activity_filter');
        }
        if (!in_array($order, self::ORDERS, true)) {
            throw new DomainException('invalid_activity_order');
        }
        [$key, $dir] = explode('_', $order);
        $sort = ['amount' => $key === 'amount', 'desc' => $dir === 'desc'];
        $filters = new ActivityFilters(
            $categoryId > 0 ? CategoryTree::withDescendants($this->db, $spaceId, $categoryId) : [],
            $contactId, $amountMin, $amountMax,
            ListExclusions::parse($exclude, ['category', 'contact', 'amount'], 'invalid_activity_filter'),
            $unlinked,
            $this->customFields->listFilters($spaceId, $customFields, ['journal'], 'invalid_activity_filter'));
        $marker = $this->cursor($cursor, $sort['amount']);
        $term = trim($search);
        $enabled = [];
        foreach ($this->modules->listForSpace($spaceId)['modules'] as $module) {
            $enabled[(string)$module['id']] = (bool)$module['enabled'];
        }

        $items = [];
        if ($state === 'all' || $state === 'posted') {
            $items = $this->journals($spaceId, $sort, $marker, $direction, $accountId, $term, $from, $through, $filters);
        }
        // A planned item is what a movement settles, never a movement to link.
        if ($accountId === 0 && !$unlinked && ($state === 'all' || $state === 'planned')
            && ($enabled['librefinance_obligations'] ?? false) && $filters->allowsRecordsWithoutFields()) {
            $items = array_merge($items,
                $this->obligations($spaceId, $sort, $marker, $direction, $term, $from, $through, $filters));
        }
        // Statement lines carry no category or contact until they are matched,
        // so they stay only under "is not" for those filters.
        if (($state === 'all' || $state === 'pending')
            && ($enabled['librefinance_banking'] ?? false)
            && !$filters->requires('category') && !$filters->requires('contact')
            && $filters->allowsRecordsWithoutFields()) {
            $items = array_merge($items,
                $this->evidence($spaceId, $sort, $marker, $direction, $accountId, $term, $from, $through, $filters));
        }
        $sign = $sort['desc'] ? -1 : 1;
        $field = $sort['amount'] ? 'amountMinor' : 'date';
        usort($items, static fn(array $a, array $b): int => $sign * (($a[$field] <=> $b[$field])
            ?: ($a['sourceRank'] <=> $b['sourceRank'])
            ?: ($a['sourceId'] <=> $b['sourceId'])));
        $more = count($items) > self::PAGE_SIZE;
        $items = array_slice($items, 0, self::PAGE_SIZE);
        $last = $items === [] ? null : end($items);
        $instants = $this->instants($spaceId, $items);
        $names = $this->counterparties($spaceId, $items);
        $documents = DocumentJournals::of($this->db, $spaceId, array_map(
            static fn(array $item): int => (int)$item['sourceId'],
            array_values(array_filter($items, static fn(array $item): bool => $item['source'] === 'journal'))));
        $fields = $this->journalFields($spaceId, $items);
        foreach ($items as &$item) {
            unset($item['sourceRank']);
            $document = $item['source'] === 'journal' ? ($documents[$item['sourceId']] ?? null) : null;
            $item['invoiceId'] ??= $document['invoiceId'] ?? null;
            $item['categoryId'] ??= $document['categoryId'] ?? null;
            // Custom field values of a posted movement (journal), for the list's optional columns.
            $item['customFields'] = $item['source'] === 'journal' ? ($fields[(int)$item['sourceId']] ?? []) : [];
            // Who the bank named comes first; otherwise, the contact of the document.
            $item['counterparty'] = $names[$item['source'] . ':' . $item['sourceId']]
                ?? $document['contactName'] ?? $item['contactName'] ?? null;
            unset($item['contactName']);
            $item['occurredAt'] = $instants[$item['source'] . ':' . $item['sourceId']] ?? null;
        }
        unset($item);
        return [
            'items' => $items,
            'nextCursor' => $more && $last !== null
                ? $last[$field] . ':' . $last['sourceRank'] . ':' . $last['sourceId']
                : null,
        ];
    }

    /**
     * The moment a movement really happened, where the bank told it: a Pix
     * received, a charge paid or a payment sent. Imported or typed movements
     * keep only their date, so they get none.
     *
     * @param list<array<string,mixed>> $items
     * @return array<string,int> keyed by "source:id"
     */
    private function instants(int $spaceId, array $items): array {
        $ids = ['journal' => [], 'statement' => []];
        foreach ($items as $item) {
            if (isset($ids[$item['source']])) {
                $ids[$item['source']][] = (int)$item['sourceId'];
            }
        }
        $found = [];
        $keep = static function (string $source, array $rows) use (&$found): void {
            foreach ($rows as $row) {
                $key = $source . ':' . (int)$row['ref'];
                $found[$key] = max($found[$key] ?? 0, (int)$row['at']);
            }
        };
        if ($ids['journal'] !== []) {
            foreach ([['lfb_charges', 'journal_id', 'paid_at'],
                ['lf_payment_batch_items', 'settled_journal_id', 'paid_at']] as [$table, $ref, $at]) {
                $q = $this->db->getQueryBuilder();
                $q->selectAlias($ref, 'ref')->selectAlias($at, 'at')->from($table)
                    ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->in($ref, $q->createNamedParameter($ids['journal'], IQueryBuilder::PARAM_INT_ARRAY)))
                    ->andWhere($q->expr()->isNotNull($at));
                $keep('journal', $q->executeQuery()->fetchAllAssociative());
            }
            $q = $this->db->getQueryBuilder();
            $q->selectAlias('t.matched_journal_id', 'ref')->selectAlias('x.received_at', 'at')->from('lfb_pix_received', 'x')
                ->innerJoin('x', 'lfb_transactions', 't', 't.id = x.transaction_id AND t.space_id = x.space_id')
                ->where($q->expr()->eq('x.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('t.matched_journal_id',
                    $q->createNamedParameter($ids['journal'], IQueryBuilder::PARAM_INT_ARRAY)));
            $keep('journal', $q->executeQuery()->fetchAllAssociative());
        }
        if ($ids['statement'] !== []) {
            $q = $this->db->getQueryBuilder();
            $q->selectAlias('transaction_id', 'ref')->selectAlias('received_at', 'at')->from('lfb_pix_received')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('transaction_id',
                    $q->createNamedParameter($ids['statement'], IQueryBuilder::PARAM_INT_ARRAY)));
            $keep('statement', $q->executeQuery()->fetchAllAssociative());
        }
        return array_filter($found, static fn(int $at): bool => $at > 0);
    }

    /**
     * Keeps only money in or out that may still pay a document: not claimed by an invoice or a
     * commitment, not reversed, not itself a reversal and not a transfer between own accounts.
     */
    private function applyUnlinked(IQueryBuilder $q, int $spaceId, IQueryFunction $sum): void {
        $claimed = $this->db->getQueryBuilder();
        $claimed->select('jc.journal_id')->from('lf_journal_claims', 'jc')
            ->where($claimed->expr()->eq('jc.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($claimed->expr()->in('jc.module_id', $q->createNamedParameter(
                ['librefinance_invoicing', 'librefinance_obligations'], IQueryBuilder::PARAM_STR_ARRAY)));
        $reversed = $this->db->getQueryBuilder();
        $reversed->select('jr.reversed_journal_id')->from('lf_journals', 'jr')
            ->where($reversed->expr()->eq('jr.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($reversed->expr()->isNotNull('jr.reversed_journal_id'));
        $q->andWhere($q->expr()->isNull('j.reversed_journal_id'))
            ->andWhere($q->expr()->notIn('j.id', $q->createFunction($claimed->getSQL())))
            ->andWhere($q->expr()->notIn('j.id', $q->createFunction($reversed->getSQL())))
            ->andHaving($q->expr()->neq($sum, $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
    }

    /**
     * Custom field values of the posted movements of the page, in one read.
     *
     * @param list<array<string,mixed>> $items
     * @return array<int,array<string,mixed>> keyed by journal id
     */
    private function journalFields(int $spaceId, array $items): array {
        $ids = [];
        foreach ($items as $item) {
            if ($item['source'] === 'journal') {
                $ids[] = (int)$item['sourceId'];
            }
        }
        return $ids === [] ? [] : $this->customFields->valuesForEntities($spaceId, 'journal', $ids);
    }

    /**
     * Who paid or was paid, as told by the bank on the statement line: the line
     * itself or the one a posted movement was matched with.
     *
     * @param list<array<string,mixed>> $items
     * @return array<string,string> keyed by "source:id"
     */
    private function counterparties(int $spaceId, array $items): array {
        $found = [];
        foreach (['journal' => 'matched_journal_id', 'statement' => 'id'] as $source => $column) {
            $ids = [];
            foreach ($items as $item) {
                if ($item['source'] === $source) {
                    $ids[] = (int)$item['sourceId'];
                }
            }
            if ($ids === []) {
                continue;
            }
            $q = $this->db->getQueryBuilder();
            $q->selectAlias($column, 'ref')->addSelect('counterparty')->from('lfb_transactions')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in($column, $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($q->expr()->isNotNull('counterparty'))->orderBy('id', 'ASC');
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $found[$source . ':' . (int)$row['ref']] ??= (string)$row['counterparty'];
            }
        }
        return $found;
    }

    /** @return ?array{key:string|int,rank:int,id:int} */
    private function cursor(string $value, bool $amount): ?array {
        if ($value === '') {
            return null;
        }
        $pattern = $amount ? '/^(-?\d{1,18}):([1-3]):([1-9]\d{0,17})$/D'
            : '/^(\d{4}-\d{2}-\d{2}):([1-3]):([1-9]\d{0,17})$/D';
        if (!preg_match($pattern, $value, $matches)
            || (!$amount && !$this->dateValid($matches[1]))
            || (float)$matches[3] > PHP_INT_MAX) {
            throw new DomainException('invalid_activity_cursor');
        }
        return ['key' => $amount ? (int)$matches[1] : $matches[1], 'rank' => (int)$matches[2],
            'id' => (int)$matches[3]];
    }

    /** Amount bounds compare magnitudes (minor units), so they work for inflows and outflows. */
    private function applyAmountRange(IQueryBuilder $q, string $magnitude, ActivityFilters $filters, bool $having): void {
        $range = ListExclusions::amountRange($q, $magnitude, $filters->amountMin, $filters->amountMax,
            $filters->excludes('amount'));
        if ($range !== null) {
            $having ? $q->andHaving($range) : $q->andWhere($range);
        }
    }

    private function applyCategories(IQueryBuilder $q, string $column, ActivityFilters $filters): void {
        if ($filters->categoryIds === []) {
            return;
        }
        $ids = $q->createNamedParameter($filters->categoryIds, IQueryBuilder::PARAM_INT_ARRAY);
        // Uncategorized items are "not this category" too.
        $q->andWhere($filters->excludes('category')
            ? $q->expr()->orX($q->expr()->isNull($column), $q->expr()->notIn($column, $ids))
            : $q->expr()->in($column, $ids));
    }

    /** A payment without its own category has the one of the document it pays. */
    private function applyJournalCategories(IQueryBuilder $q, int $spaceId, ActivityFilters $filters): void {
        if ($filters->categoryIds === []) {
            return;
        }
        $ids = $q->createNamedParameter($filters->categoryIds, IQueryBuilder::PARAM_INT_ARRAY);
        $paid = DocumentJournals::inCategories($this->db, $q, $spaceId, $ids);
        $own = $q->expr()->isNull('j.category_id');
        if ($filters->excludes('category')) {
            $q->andWhere($q->expr()->orX(
                $q->expr()->notIn('j.category_id', $ids),
                $q->expr()->andX($own, ...array_map(
                    static fn(string $sql) => $q->expr()->notIn('j.id', $q->createFunction($sql)), $paid)),
            ));
            return;
        }
        $q->andWhere($q->expr()->orX(
            $q->expr()->in('j.category_id', $ids),
            $q->expr()->andX($own, $q->expr()->orX(...array_map(
                static fn(string $sql) => $q->expr()->in('j.id', $q->createFunction($sql)), $paid))),
        ));
    }

    private function dateValid(string $value): bool {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function applyDateRange(IQueryBuilder $q, string $dateField, string $from, string $through): void {
        if ($from !== '') {
            $q->andWhere($q->expr()->gte($dateField, $q->createNamedParameter($from)));
        }
        if ($through !== '') {
            $q->andWhere($q->expr()->lte($dateField, $q->createNamedParameter($through)));
        }
    }

    /**
     * Orders one source by the chosen key and keeps only the rows after the
     * cursor. All sources share one order: key, then source rank, then id.
     *
     * @param array{amount:bool,desc:bool} $sort
     * @param ?array{key:string|int,rank:int,id:int} $cursor
     */
    private function sortSource(IQueryBuilder $q, array $sort, ?array $cursor, string $dateField,
        string $amountKey, bool $amountIsAggregate, string $idField, int $rank): void {
        $key = $sort['amount'] ? $amountKey : $dateField;
        KeysetOrder::order($q, $key, $idField, $sort['desc']);
        if ($cursor === null) {
            return;
        }
        // Equal keys: a lower rank comes after a higher one when descending.
        $ties = $rank === $cursor['rank'] ? KeysetOrder::TIES_BY_ID
            : (($rank < $cursor['rank']) === $sort['desc'] ? KeysetOrder::TIES_AFTER : KeysetOrder::TIES_BEFORE);
        KeysetOrder::after($q, $key, $idField, $sort['desc'], $cursor['key'], $cursor['id'],
            $sort['amount'] && $amountIsAggregate, $ties);
    }

    /** @param array{amount:bool,desc:bool} $sort
     * @param ?array{key:string|int,rank:int,id:int} $cursor
     * @return list<array<string,mixed>> */
    private function journals(int $spaceId, array $sort, ?array $cursor,
        string $direction, int $accountId, string $term, string $from, string $through,
        ActivityFilters $filters): array {
        $q = $this->db->getQueryBuilder();
        $sum = $q->createFunction('SUM(p.amount_minor)');
        $q->select('j.id', 'j.effective_on', 'j.memo', 'j.reversed_journal_id', 'j.category_id')
            ->selectAlias($sum, 'cash_minor')
            ->selectAlias($q->createFunction('MIN(p.account_id)'), 'bank_id')
            ->selectAlias($q->createFunction('COUNT(p.id)'), 'legs')
            ->selectAlias($q->createFunction('MAX(CASE WHEN p.amount_minor < 0 THEN p.account_id ELSE 0 END)'), 'from_id')
            ->selectAlias($q->createFunction('MAX(CASE WHEN p.amount_minor > 0 THEN p.account_id ELSE 0 END)'), 'to_id')
            ->selectAlias($q->createFunction('MAX(ABS(p.amount_minor))'), 'transfer_minor')
            ->from('lf_journals', 'j')
            ->innerJoin('j', 'lf_postings', 'p',
                'p.journal_id = j.id AND p.space_id = j.space_id')
            ->innerJoin('p', 'lf_accounts', 'a',
                'a.id = p.account_id AND a.space_id = p.space_id')
            ->where($q->expr()->eq('j.space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.is_bank',
                $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->groupBy('j.id')->addGroupBy('j.effective_on')
            ->addGroupBy('j.memo')->addGroupBy('j.reversed_journal_id')
            ->addGroupBy('j.category_id')
            ->setMaxResults(self::PAGE_SIZE + 1);
        if ($accountId > 0) {
            $q->andWhere($q->expr()->eq('p.account_id',
                $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        }
        if ($term !== '') {
            // The bank line of the entry may name who paid or was paid.
            $like = $q->createNamedParameter('%' . $this->db->escapeLikeParameter($term) . '%');
            $line = $this->db->getQueryBuilder();
            $line->select('bt.matched_journal_id')->from('lfb_transactions', 'bt')
                ->where($line->expr()->eq('bt.space_id',
                    $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($line->expr()->isNotNull('bt.matched_journal_id'))
                ->andWhere($line->expr()->iLike('bt.counterparty', $like));
            // And the paid document has its contact.
            $party = $this->db->getQueryBuilder();
            $party->select('pa.journal_id')->from('lfi_allocations', 'pa')
                ->innerJoin('pa', 'lfi_invoices', 'pi', 'pi.id = pa.invoice_id AND pi.space_id = pa.space_id')
                ->innerJoin('pi', 'lf_contacts', 'pc', 'pc.id = pi.contact_id AND pc.space_id = pi.space_id')
                ->where($party->expr()->eq('pa.space_id',
                    $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($party->expr()->iLike('pc.name', $like));
            $q->andWhere($q->expr()->orX($q->expr()->iLike('j.memo', $like),
                $q->expr()->in('j.id', $q->createFunction($line->getSQL())),
                $q->expr()->in('j.id', $q->createFunction($party->getSQL()))));
        }
        if ($direction !== 'all') {
            $q->andHaving($direction === 'in'
                ? $q->expr()->gt($sum, $q->createNamedParameter(0, IQueryBuilder::PARAM_INT))
                : $q->expr()->lt($sum, $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
        }
        if ($filters->unlinked) {
            $this->applyUnlinked($q, $spaceId, $sum);
        }
        $this->applyJournalCategories($q, $spaceId, $filters);
        foreach ($filters->fields as $filter) {
            $q->andWhere($this->customFields->filterCondition($q, $spaceId, 'j.id', $filter));
        }
        if ($filters->contactId > 0) {
            // A posted movement belongs to a contact through the invoice it pays.
            $sub = $this->db->getQueryBuilder();
            $sub->select('al.journal_id')->from('lfi_allocations', 'al')
                ->innerJoin('al', 'lfi_invoices', 'ci', 'ci.id = al.invoice_id AND ci.space_id = al.space_id')
                ->where($sub->expr()->eq('al.space_id',
                    $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($sub->expr()->eq('ci.contact_id',
                    $q->createNamedParameter($filters->contactId, IQueryBuilder::PARAM_INT)));
            $q->andWhere($filters->excludes('contact')
                ? $q->expr()->notIn('j.id', $q->createFunction($sub->getSQL()))
                : $q->expr()->in('j.id', $q->createFunction($sub->getSQL())));
        }
        // Same magnitude as the displayed amount: a transfer between own accounts
        // nets to zero and shows the moved amount.
        $this->applyAmountRange($q, 'CASE WHEN SUM(p.amount_minor) = 0 THEN MAX(ABS(p.amount_minor))'
            . ' ELSE ABS(SUM(p.amount_minor)) END', $filters, true);
        $this->applyDateRange($q, 'j.effective_on', $from, $through);
        // The signed amount the list shows: a transfer between own accounts shows the moved amount.
        $this->sortSource($q, $sort, $cursor, 'j.effective_on',
            'CASE WHEN SUM(p.amount_minor) = 0 AND COUNT(p.id) = 2 THEN MAX(ABS(p.amount_minor))'
            . ' ELSE SUM(p.amount_minor) END', true, 'j.id', self::JOURNAL);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $items = [];
        foreach ($rows as $row) {
            $minor = (int)$row['cash_minor'];
            // One journal between two own accounts nets to zero, but showing
            // R$ 0,00 would hide the actual transfer amount from the user.
            // Display the moved magnitude while keeping its net cash impact zero.
            $isTransfer = $minor === 0 && (int)$row['legs'] === 2;
            $items[] = [
                'source' => 'journal', 'sourceRank' => self::JOURNAL,
                'sourceId' => (int)$row['id'], 'date' => (string)$row['effective_on'],
                'description' => (string)$row['memo'],
                'amountMinor' => $isTransfer ? (int)$row['transfer_minor'] : $minor,
                'kind' => $isTransfer ? 'transfer' : ($minor > 0 ? 'in' : 'out'),
                'state' => 'posted', 'countsAsCash' => !$isTransfer,
                'accountId' => $accountId > 0 ? $accountId
                    : ((int)$row['legs'] === 1 ? (int)$row['bank_id'] : null),
                ...($isTransfer ? ['fromAccountId' => (int)$row['from_id'], 'toAccountId' => (int)$row['to_id']] : []),
                'obligationId' => null, 'invoiceId' => null,
                'categoryId' => $row['category_id'] === null ? null : (int)$row['category_id'],
                'reversal' => $row['reversed_journal_id'] !== null,
            ];
        }
        return $items;
    }

    /** @param array{amount:bool,desc:bool} $sort
     * @param ?array{key:string|int,rank:int,id:int} $cursor
     * @return list<array<string,mixed>> */
    private function obligations(int $spaceId, array $sort, ?array $cursor,
        string $direction, string $term, string $from, string $through,
        ActivityFilters $filters): array {
        $q = $this->db->getQueryBuilder();
        $q->select('o.id', 'o.kind', 'o.description', 'o.reference',
                'o.due_on', 'o.amount_minor', 'o.paid_minor', 'o.status')
            // A planned item is classified by the invoice that created it.
            ->addSelect('l.invoice_id', 'i.category_id')
            ->selectAlias('c.name', 'contact_name')
            ->from('lfob_obligations', 'o')
            ->leftJoin('o', 'lf_invoice_obligation_links', 'l',
                'l.obligation_id = o.id AND l.space_id = o.space_id')
            ->leftJoin('l', 'lfi_invoices', 'i', 'i.id = l.invoice_id AND i.space_id = l.space_id')
            ->leftJoin('i', 'lf_contacts', 'c', 'c.id = COALESCE(i.contact_id, o.contact_id) AND c.space_id = o.space_id')
            ->where($q->expr()->eq('o.space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('o.status',
                $q->createNamedParameter(['open', 'partial'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->setMaxResults(self::PAGE_SIZE + 1);
        if ($direction !== 'all') {
            $q->andWhere($q->expr()->eq('o.kind',
                $q->createNamedParameter($direction === 'in' ? 'receivable' : 'payable')));
        }
        if ($term !== '') {
            $pattern = $q->createNamedParameter('%' . $this->db->escapeLikeParameter($term) . '%');
            $q->andWhere($q->expr()->orX(
                $q->expr()->iLike('o.description', $pattern),
                $q->expr()->iLike('c.name', $pattern),
                $q->expr()->iLike('o.reference',
                    $q->createNamedParameter('%' . $this->db->escapeLikeParameter($term) . '%')),
            ));
        }
        // A planned item is classified by the invoice that created it.
        $this->applyCategories($q, 'i.category_id', $filters);
        if ($filters->contactId > 0) {
            $contact = static fn() => $q->createNamedParameter($filters->contactId, IQueryBuilder::PARAM_INT);
            if ($filters->excludes('contact')) {
                // Items without a contact are "not this contact" too.
                $q->andWhere(
                    $q->expr()->orX($q->expr()->isNull('o.contact_id'), $q->expr()->neq('o.contact_id', $contact())),
                    $q->expr()->orX($q->expr()->isNull('i.contact_id'), $q->expr()->neq('i.contact_id', $contact())),
                );
            } else {
                $q->andWhere($q->expr()->orX(
                    $q->expr()->eq('o.contact_id', $contact()),
                    $q->expr()->eq('i.contact_id', $contact()),
                ));
            }
        }
        $this->applyAmountRange($q, 'ABS(o.amount_minor - o.paid_minor)', $filters, false);
        $this->applyDateRange($q, 'o.due_on', $from, $through);
        $this->sortSource($q, $sort, $cursor, 'o.due_on',
            "CASE WHEN o.kind = 'receivable' THEN o.amount_minor - o.paid_minor"
            . ' ELSE o.paid_minor - o.amount_minor END', false, 'o.id', self::OBLIGATION);
        $items = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $remaining = (int)$row['amount_minor'] - (int)$row['paid_minor'];
            if ($remaining <= 0) {
                continue;
            }
            $items[] = [
                'source' => 'obligation', 'sourceRank' => self::OBLIGATION,
                'sourceId' => (int)$row['id'], 'date' => (string)$row['due_on'],
                'description' => (string)$row['description'],
                'amountMinor' => $row['kind'] === 'receivable' ? $remaining : -$remaining,
                'totalMinor' => (int)$row['amount_minor'],
                'paidMinor' => (int)$row['paid_minor'],
                'kind' => $row['kind'] === 'receivable' ? 'in' : 'out',
                'state' => 'planned', 'countsAsCash' => false,
                'accountId' => null, 'obligationId' => (int)$row['id'],
                'invoiceId' => $row['invoice_id'] === null ? null : (int)$row['invoice_id'],
                'categoryId' => $row['category_id'] === null ? null : (int)$row['category_id'],
                'reference' => (string)$row['reference'],
                'contactName' => $row['contact_name'] === null ? null : (string)$row['contact_name'],
            ];
        }
        return $items;
    }

    /** @param array{amount:bool,desc:bool} $sort
     * @param ?array{key:string|int,rank:int,id:int} $cursor
     * @return list<array<string,mixed>> */
    private function evidence(int $spaceId, array $sort, ?array $cursor,
        string $direction, int $accountId, string $term, string $from, string $through,
        ActivityFilters $filters): array {
        $q = $this->db->getQueryBuilder();
        $q->select('b.id', 'b.booking_date', 'b.description',
                'b.amount_minor', 'b.bank_account_id')
            ->from('lfb_transactions', 'b')
            ->where($q->expr()->eq('b.space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('b.status', $q->createNamedParameter('pending')))
            ->setMaxResults(self::PAGE_SIZE + 1);
        if ($accountId > 0) {
            $q->andWhere($q->expr()->eq('b.bank_account_id',
                $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        }
        if ($direction !== 'all') {
            $q->andWhere($direction === 'in'
                ? $q->expr()->gt('b.amount_minor', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT))
                : $q->expr()->lt('b.amount_minor', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
        }
        if ($term !== '') {
            $like = $q->createNamedParameter('%' . $this->db->escapeLikeParameter($term) . '%');
            $q->andWhere($q->expr()->orX($q->expr()->iLike('b.description', $like),
                $q->expr()->iLike('b.counterparty', $like)));
        }
        $this->applyAmountRange($q, 'ABS(b.amount_minor)', $filters, false);
        $this->applyDateRange($q, 'b.booking_date', $from, $through);
        $this->sortSource($q, $sort, $cursor, 'b.booking_date', 'b.amount_minor', false, 'b.id', self::EVIDENCE);
        $items = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $minor = (int)$row['amount_minor'];
            $items[] = [
                'source' => 'statement', 'sourceRank' => self::EVIDENCE,
                'sourceId' => (int)$row['id'], 'date' => (string)$row['booking_date'],
                'description' => (string)$row['description'], 'amountMinor' => $minor,
                'kind' => $minor >= 0 ? 'in' : 'out',
                'state' => 'pending', 'countsAsCash' => false,
                'accountId' => (int)$row['bank_account_id'],
                'obligationId' => null, 'invoiceId' => null, 'categoryId' => null,
            ];
        }
        return $items;
    }
}

