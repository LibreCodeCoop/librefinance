<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Obligations;

use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\RecurrenceAlerts;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\BackgroundJob\GenerateRecurringObligationsJob;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;

final class ObligationService {
    private const MODULE = 'librefinance_obligations';
    private const MAX_MINOR = 9000000000000;
    /** Installments of a loan: paid and cancelled only by the loan, which separates principal, interest and fees. */
    public const LOAN_REFERENCE = 'LF-LOAN-';

    public function __construct(
        private FinanceApi $finance,
        private IDBConnection $db,
        private IUserSession $session,
        private IUserManager $users,
        private IJobList $jobs,
        private BusinessClock $clock,
        private RecurrenceAlerts $alerts,
    ) {}

    /** @return array<string,mixed> */
    public function list(int $spaceId, int $afterId = 0, string $status = 'all',
        string $kind = 'all', string $dueRange = 'all', string $search = '',
        string $sortBy = 'id', string $sortDirection = 'asc',
        string $referenceDate = ''): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        if (!in_array($status, ['all', 'open', 'partial', 'settled', 'cancelled'], true)) {
            throw new DomainException('invalid_status');
        }
        if (!in_array($kind, ['all', 'payable', 'receivable'], true)) {
            throw new DomainException('invalid_kind');
        }
        if (!in_array($dueRange, ['all', 'overdue', 'next7'], true)) {
            throw new DomainException('invalid_due_range');
        }
        // Use a whitelist of real columns, never user supplied SQL identifiers.
        $columns = [
            'id' => 'id', 'due' => 'due_on', 'description' => 'description',
            'amount' => 'amount_minor', 'reference' => 'reference',
        ];
        if (!isset($columns[$sortBy]) || !in_array($sortDirection, ['asc', 'desc'], true)) {
            throw new DomainException('invalid_sort');
        }
        if (mb_strlen($search) > 120) {
            throw new DomainException('invalid_search');
        }
        $column = $columns[$sortBy];
        $sort = strtoupper($sortDirection);
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'kind', 'description', 'reference', 'contact_id',
            'amount_minor', 'paid_minor', 'currency', 'issued_on', 'due_on', 'status', 'version')
            ->from('lfob_obligations')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy($column, $sort)
            ->setMaxResults(51);
        if ($column !== 'id') {
            $q->addOrderBy('id', $sort);
        }
        // Continuation is resolved from the last row ID, not by shifting
        // offsets. This remains stable across several sorted pages with ties.
        if ($afterId > 0) {
            if ($column === 'id') {
                $comparison = $sort === 'ASC' ? 'gt' : 'lt';
                $q->andWhere($q->expr()->{$comparison}('id',
                    $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)));
            } else {
                $anchor = $this->db->getQueryBuilder();
                $anchor->select($column)->from('lfob_obligations')
                    ->where($anchor->expr()->eq('space_id',
                        $anchor->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($anchor->expr()->eq('id',
                        $anchor->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)));
                $marker = $anchor->executeQuery()->fetchOne();
                if ($marker === false) throw new DomainException('invalid_cursor');
                $markerType = $column === 'amount_minor'
                    ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR;
                $comparison = $sort === 'ASC' ? 'gt' : 'lt';
                $q->andWhere($q->expr()->orX(
                    $q->expr()->{$comparison}($column, $q->createNamedParameter($marker, $markerType)),
                    $q->expr()->andX(
                        $q->expr()->eq($column, $q->createNamedParameter($marker, $markerType)),
                        $q->expr()->{$comparison}('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)),
                    ),
                ));
            }
        }
        $needle = trim($search);
        if ($needle !== '') {
            $pattern = $q->createNamedParameter('%' . $this->db->escapeLikeParameter($needle) . '%');
            $q->andWhere($q->expr()->orX(
                $q->expr()->iLike('description', $pattern),
                $q->expr()->iLike('reference', $pattern),
            ));
        }
        if ($status !== 'all') {
            $q->andWhere($q->expr()->eq('status', $q->createNamedParameter($status)));
        }
        // Authorization and flow kind are resolved in SQL before keyset paging.
        if ($kind !== 'all') {
            $q->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)));
        }
        // Apply time filters before keyset pagination, never to the current page.
        if ($dueRange !== 'all') {
            $q->andWhere($q->expr()->in('status', $q->createNamedParameter(
                ['open', 'partial'], IQueryBuilder::PARAM_STR_ARRAY)));
            // The workspace's business date (BusinessClock); a browser-local hint
            // within one day of it only controls read filters, never amounts,
            // due dates or audit/posting timestamps.
            $today = $this->clock->today($spaceId);
            if ($referenceDate !== '') {
                if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $referenceDate, $parts)
                    || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
                    throw new DomainException('invalid_reference_date');
                }
                $utcDay = new \DateTimeImmutable($today, new \DateTimeZone('UTC'));
                $userDay = new \DateTimeImmutable($referenceDate, new \DateTimeZone('UTC'));
                if ($utcDay->diff($userDay)->days > 1) {
                    throw new DomainException('invalid_reference_date');
                }
                $today = $referenceDate;
            }
            if ($dueRange === 'overdue') {
                $q->andWhere($q->expr()->lt('due_on', $q->createNamedParameter($today)));
            } else {
                $through = (new \DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d');
                $q->andWhere($q->expr()->gte('due_on', $q->createNamedParameter($today)))
                    ->andWhere($q->expr()->lte('due_on', $q->createNamedParameter($through)));
            }
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $hasMore = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        foreach ($rows as &$row) {
            $row = self::cast($row);
        }
        unset($row);
        // Fetch links in one bounded query, not one lookup per obligation.
        $links = [];
        if ($rows !== []) {
            $q = $this->db->getQueryBuilder();
            $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
            $q->select('obligation_id', 'invoice_id')->from('lf_invoice_obligation_links')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('obligation_id',
                    $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $link) {
                $links[(int)$link['obligation_id']] = (int)$link['invoice_id'];
            }
        }
        $ledgerPaid = $this->ledgerPaidByIds($spaceId, array_map(
            static fn(array $row): int => (int)$row['id'], $rows));
        foreach ($rows as &$row) {
            $row['linkedInvoiceId'] = $links[(int)$row['id']] ?? null;
            $row['ledgerPaidMinor'] = $ledgerPaid[(int)$row['id']] ?? 0;
            $row['administrativePaidMinor'] = (int)$row['paid_minor'] - $row['ledgerPaidMinor'];
        }
        unset($row);
        return ['obligations' => $rows, 'nextAfterId' => $hasMore ? (int)end($rows)['id'] : null];
    }

    /** @return array<string,mixed> */
    public function show(int $spaceId, int $id): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.read');
        if ($id < 1) {
            throw new DomainException('obligation_not_found');
        }
        $row = $this->find($spaceId, $id);
        if ($row === null) {
            throw new DomainException('obligation_not_found');
        }
        $row = self::cast($row);
        $row['linkedInvoiceId'] = $this->invoiceIdForObligation($spaceId, $id);
        $ledgerPaid = $this->ledgerPaidByIds($spaceId, [$id]);
        $row['ledgerPaidMinor'] = $ledgerPaid[$id] ?? 0;
        $row['administrativePaidMinor'] = (int)$row['paid_minor'] - $row['ledgerPaidMinor'];
        return ['obligation' => $row];
    }

    /** @return array<string,mixed> */
    public function recurrencePreview(int $spaceId, int $id, int $count, int $stepMonths, string $endOfMonth,
        ?RecurrenceRule $rule = null): array {
        $row = $this->show($spaceId, $id)['obligation'];
        self::requireLoan($row, false);

        if ($row['status'] !== 'open' || (int)$row['paid_minor'] !== 0 || $row['linkedInvoiceId'] !== null) {
            throw new DomainException('invalid_recurrence_template');
        }
        $rule = self::ruleOrLegacy($rule, $count, $stepMonths, $endOfMonth);
        // Only dates after the workspace's today are listed: earlier ones are never generated.
        $today = $this->clock->today($spaceId);
        $window = self::window($rule, (string)$row['issued_on'], (string)$row['due_on'], 1, $today,
            RecurrenceRule::horizon(max($today, (string)$row['issued_on'])));
        $occurrences = [];
        foreach ($window['occurrences'] as $index => $o) {
            $occurrences[] = ['index' => $index] + $o;
        }

        $contactId = $row['contact_id'] !== null ? (int)$row['contact_id'] : null;

        return [
            'templateId' => (int)$row['id'],
            'kind' => (string)$row['kind'],
            'description' => (string)$row['description'],
            'amountMinor' => (int)$row['amount_minor'],
            'currency' => (string)$row['currency'],
            'contactId' => $contactId,
            'rule' => $rule->describe(),
            'complete' => $window['complete'],
            'occurrences' => $occurrences,
        ];
    }

    /** Legacy calls pass only count, stepMonths and endOfMonth (monthly, 1 to 24 occurrences). */
    private static function ruleOrLegacy(?RecurrenceRule $rule, int $count, int $stepMonths, string $endOfMonth): RecurrenceRule {
        if ($rule !== null) {
            return $rule;
        }
        if ($count < 1 || $count > 24) {
            throw new DomainException('invalid_recurrence');
        }
        return RecurrenceRule::monthly($count, $stepMonths, $endOfMonth);
    }

    /**
     * Occurrences of a title rule from $fromIndex, after $after, up to $through.
     *
     * @return array{occurrences:array<int,array{issuedOn:string,dueOn:string,generateOn:string}>,complete:bool,nextIndex:int,through:string}
     *         through is the last date covered, so a later extension starts after it
     */
    private static function window(RecurrenceRule $rule, string $baseIssued, string $baseDue, int $fromIndex,
        ?string $after, string $through): array {
        if ($fromIndex === 1) {
            self::assertRuleDates($rule, $baseIssued, $baseDue);
        }
        $result = $rule->occurrences($baseIssued, $fromIndex, $after, $through);
        $occurrences = [];
        foreach ($result['dates'] as $index => $issuedOn) {
            $dueOn = $rule->dateAt($baseDue, $index);
            if ($dueOn < $issuedOn) {
                throw new DomainException('due_before_issue');
            }
            $occurrences[$index] = ['issuedOn' => $issuedOn, 'dueOn' => $dueOn,
                'generateOn' => RecurrenceRule::minusDays($issuedOn, $rule->leadDays)];
        }
        $covered = $through;
        if (!$result['complete'] && count($result['dates']) >= RecurrenceRule::MAX_BATCH) {
            $covered = (string)end($result['dates']);
        }
        return ['occurrences' => $occurrences, 'complete' => $result['complete'],
            'nextIndex' => $result['nextIndex'], 'through' => $covered];
    }

    /**
     * With endOfMonth=reject, a date that does not exist must be refused at approval, not
     * discovered years later when the window reaches it: every counted date (or, for rules
     * ending on a date or never, the first MAX_COUNT) is computed once; it is plain arithmetic.
     */
    private static function assertRuleDates(RecurrenceRule $rule, string $baseIssued, string $baseDue): void {
        if ($rule->endOfMonth !== 'reject') {
            return;
        }
        $last = $rule->limitBy === 'count' ? $rule->count : RecurrenceRule::MAX_COUNT;
        for ($k = 1; $k <= $last; $k++) {
            $issued = $rule->dateAt($baseIssued, $k);
            if ($rule->limitBy === 'until' && $issued > (string)$rule->untilOn) {
                return;
            }
            $rule->dateAt($baseDue, $k);
        }
    }

    /**
     * Sum only journal-backed installments. A paid title is NOT necessarily
     * an accounted cash receipt; administrative and ledger-backed payments
     * must be distinguishable in every financial view. Bounded by page IDs.
     *
     * @param list<int> $ids
     * @return array<int,int>
     */
    private function ledgerPaidByIds(int $spaceId, array $ids): array {
        if ($ids === []) return [];
        $q = $this->db->getQueryBuilder();
        $q->select('obligation_id')
            ->selectAlias($q->createFunction('SUM(amount_minor)'), 'paid_minor')
            ->from('lfob_settlements')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('obligation_id',
                $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->isNotNull('journal_id'))
            ->groupBy('obligation_id');
        $amounts = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $amounts[(int)$row['obligation_id']] = (int)$row['paid_minor'];
        }
        return $amounts;
    }

    /** @return array<string,mixed> */
    public function create(int $spaceId, string $kind, string $description, string $reference,
        int $amountMinor, string $issuedOn, string $dueOn, ?int $contactId = null, bool $forLoan = false): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.manage');
        if (!in_array($kind, ['payable', 'receivable'], true)) {
            throw new DomainException('invalid_kind');
        }
        $description = trim($description);
        if ($description === '' || mb_strlen($description) > 255) {
            throw new DomainException('invalid_description');
        }
        if ($amountMinor < 1 || $amountMinor > self::MAX_MINOR) {
            throw new DomainException('invalid_amount');
        }
        self::date($issuedOn);
        self::date($dueOn);
        if ($dueOn < $issuedOn) {
            throw new DomainException('due_before_issue');
        }
        $reference = strtoupper(trim($reference));
        if ($reference === '') {
            $reference = 'LF-' . strtoupper(bin2hex(random_bytes(8)));
        }
        if (str_starts_with($reference, 'LF-INVOICE-')) {
            throw new DomainException('invoice_reference_reserved');
        }
        if (str_starts_with($reference, self::LOAN_REFERENCE) !== $forLoan) {
            throw new DomainException('loan_reference_reserved');
        }
        if (!preg_match('/^[A-Z0-9_.:\/-]{4,80}$/', $reference)) {
            throw new DomainException('invalid_reference');
        }
        if ($contactId !== null) {
            if ($contactId < 1) {
                throw new DomainException('contact_not_found');
            }
            $this->finance->requireActiveContact($spaceId, self::MODULE, $contactId);
        }
        $currency = $this->finance->currency($spaceId, self::MODULE);
        $values = [
            'space_id' => $spaceId, 'kind' => $kind, 'description' => $description,
            'reference' => $reference, 'contact_id' => $contactId,
            'amount_minor' => $amountMinor, 'paid_minor' => 0, 'currency' => $currency,
            'issued_on' => $issuedOn, 'due_on' => $dueOn, 'status' => 'open',
            'version' => 0, 'created_by' => $this->uid(), 'created_at' => time(),
        ];
        $this->db->beginTransaction();
        try {
            $this->insert('lfob_obligations', $values);
            $id = (int)$this->db->lastInsertId('*PREFIX*lfob_obligations');
            $this->audit($spaceId, $id, 'obligation.created');
            $this->db->commit();
            return ['id' => $id, 'reference' => $reference, 'status' => 'open',
                'kind' => $kind, 'description' => $description,
                'currency' => $currency, 'amount_minor' => $amountMinor,
                'paid_minor' => 0, 'issued_on' => $issuedOn, 'due_on' => $dueOn];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('reference_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    public function settle(int $spaceId, int $id, int $amountMinor, string $paidOn,
        string $operationKey, ?string $note, bool $forLoan = false): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.manage');
        if ($amountMinor < 1 || $amountMinor > self::MAX_MINOR) {
            throw new DomainException('invalid_amount');
        }
        self::date($paidOn);
        $note = trim($note ?? '');
        if (mb_strlen($note) > 255) {
            throw new DomainException('invalid_note');
        }
        if (!preg_match('/^[A-Za-z0-9_.:-]{12,64}$/', $operationKey)) {
            throw new DomainException('invalid_idempotency_key');
        }
        $hash = hash('sha256', json_encode([$id, $amountMinor, $paidOn, $note], JSON_THROW_ON_ERROR));
        $this->db->beginTransaction();
        try {
            $prior = $this->findSettlementByKey($spaceId, $operationKey);
            if ($prior !== null) {
                if ($prior['request_hash'] !== $hash) {
                    throw new DomainException('idempotency_conflict');
                }
                $this->db->commit();
                return ['id' => (int)$prior['id'], 'replayed' => true];
            }
            $obligation = $this->find($spaceId, $id);
            if ($obligation === null) {
                throw new DomainException('obligation_not_found');
            }
            // Linked commercial documents must be settled only via their
            // posted journal allocation, never via a second cash counter.
            if ($this->invoiceIdForObligation($spaceId, $id) !== null) {
                throw new DomainException('invoice_payment_via_allocation');
            }
            self::requireLoan($obligation, $forLoan);
            if (!in_array($obligation['status'], ['open', 'partial'], true)) {
                throw new DomainException('obligation_closed');
            }
            if ((string)$obligation['currency'] !== $this->finance->currency($spaceId, self::MODULE)) {
                throw new DomainException('obligation_currency_mismatch');
            }
            $newPaid = (int)$obligation['paid_minor'] + $amountMinor;
            if ($newPaid > (int)$obligation['amount_minor']) {
                throw new DomainException('amount_exceeds_balance');
            }
            $status = $newPaid === (int)$obligation['amount_minor'] ? 'settled' : 'partial';
            $version = (int)$obligation['version'];
            $q = $this->db->getQueryBuilder();
            $changed = $q->update('lfob_obligations')
                ->set('paid_minor', $q->createNamedParameter($newPaid, IQueryBuilder::PARAM_INT))
                ->set('status', $q->createNamedParameter($status))
                ->set('version', $q->createNamedParameter($version + 1, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('version', $q->createNamedParameter($version, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            if ($changed !== 1) {
                throw new DomainException('concurrent_change');
            }
            $this->insert('lfob_settlements', [
                'space_id' => $spaceId, 'obligation_id' => $id,
                'operation_key' => $operationKey, 'request_hash' => $hash,
                'amount_minor' => $amountMinor, 'paid_on' => $paidOn,
                'note' => $note !== '' ? $note : null,
                'created_by' => $this->uid(), 'created_at' => time(),
            ]);
            $settlementId = (int)$this->db->lastInsertId('*PREFIX*lfob_settlements');
            $this->audit($spaceId, $id, 'obligation.settled');
            $this->db->commit();
            return ['id' => $settlementId, 'obligationId' => $id,
                'status' => $status, 'paidMinor' => $newPaid, 'replayed' => false];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            // Resolve duplicate retries only when the previously committed
            // operation has exactly the same content.
            if ($e instanceof \OCP\DB\Exception || ($e instanceof DomainException && $e->getMessage() === 'concurrent_change')) {
                $prior = $this->findSettlementByKey($spaceId, $operationKey);
                if ($prior !== null) {
                    if ($prior['request_hash'] !== $hash) {
                        throw new DomainException('idempotency_conflict');
                    }
                    return ['id' => (int)$prior['id'], 'replayed' => true];
                }
            }
            throw $e;
        }
    }

    /**
     * Settle a standalone obligation with a posted journal in the same SQL
     * transaction. The caller owns the outer payment+ledger transaction;
     * this method never creates a second bank or accounting movement.
     *
     * @return array<string,mixed>
     */
    public function settleWithJournal(int $spaceId, int $id, int $amountMinor,
        string $paidOn, string $operationKey, int $journalId, int $bankId, bool $forLoan = false): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.manage');
        if ($journalId < 1 || $bankId < 1) {
            throw new DomainException('invalid_payment');
        }
        $this->db->beginTransaction();
        try {
            $obligation = $this->find($spaceId, $id);
            if ($obligation === null) {
                throw new DomainException('obligation_not_found');
            }
            if ($this->invoiceIdForObligation($spaceId, $id) !== null) {
                throw new DomainException('invoice_payment_via_allocation');
            }
            $bankCurrency = $this->finance->requireBankAccount($spaceId, self::MODULE, $bankId);
            if ((string)$obligation['currency'] !== $bankCurrency
                || $bankCurrency !== $this->finance->currency($spaceId, self::MODULE)) {
                throw new DomainException('payment_currency_mismatch');
            }
            $signed = $obligation['kind'] === 'receivable' ? $amountMinor : -$amountMinor;
            $this->finance->journalContainsBankPosting($spaceId, self::MODULE,
                $bankId, $journalId, $signed);
            $result = $this->settle($spaceId, $id, $amountMinor, $paidOn,
                $operationKey, 'Bank journal linked to standalone obligation', $forLoan);
            if (($result['replayed'] ?? false) === true) {
                $q = $this->db->getQueryBuilder();
                $q->select('journal_id')->from('lfob_settlements')
                    ->where($q->expr()->eq('space_id',
                        $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('id',
                        $q->createNamedParameter((int)$result['id'], IQueryBuilder::PARAM_INT)));
                if ((int)$q->executeQuery()->fetchOne() !== $journalId) {
                    throw new DomainException('idempotency_conflict');
                }
                $this->db->commit();
                return $result;
            }
            $this->finance->claimJournal($spaceId, self::MODULE, $journalId,
                'obligation:' . $id);
            $q = $this->db->getQueryBuilder();
            $changed = $q->update('lfob_settlements')
                ->set('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id',
                    $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id',
                    $q->createNamedParameter((int)$result['id'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNull('journal_id'))->executeStatement();
            if ($changed !== 1) {
                throw new DomainException('concurrent_change');
            }
            $this->audit($spaceId, $id, 'obligation.journal_settlement');
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    public function cancel(int $spaceId, int $id, bool $forLoan = false): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.cancel');
        $this->db->beginTransaction();
        try {
            $obligation = $this->find($spaceId, $id);
            if ($obligation === null) {
                throw new DomainException('obligation_not_found');
            }
            if ($this->invoiceIdForObligation($spaceId, $id) !== null) {
                throw new DomainException('invoice_payment_via_allocation');
            }
            self::requireLoan($obligation, $forLoan);
            if ($obligation['status'] !== 'open' || (int)$obligation['paid_minor'] !== 0) {
                throw new DomainException('obligation_closed');
            }
            $version = (int)$obligation['version'];
            $q = $this->db->getQueryBuilder();
            $changed = $q->update('lfob_obligations')
                ->set('status', $q->createNamedParameter('cancelled'))
                ->set('version', $q->createNamedParameter($version + 1, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('version', $q->createNamedParameter($version, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            if ($changed !== 1) {
                throw new DomainException('concurrent_change');
            }
            $this->audit($spaceId, $id, 'obligation.cancelled');
            $this->db->commit();
            return ['id' => $id, 'status' => 'cancelled'];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    public function settlements(int $spaceId, int $id, int $afterId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        if ($this->find($spaceId, $id) === null) {
            throw new DomainException('obligation_not_found');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'amount_minor', 'paid_on', 'journal_id', 'note', 'created_by', 'created_at')
            ->from('lfob_settlements')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('obligation_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')
            ->setMaxResults(51);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['amount_minor'] = (int)$row['amount_minor'];
            $row['journal_id'] = $row['journal_id'] === null ? null : (int)$row['journal_id'];
        }
        unset($row);
        return ['settlements' => $rows, 'nextAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    /**
     * Construct exactly one payable/receivable for a newly issued commercial
     * document, in the same SQL transaction as the invoice status change.
     * A historical import may state the evidenced outstanding amount of a
     * partially paid document: the obligation then carries ONLY that amount,
     * with no settlement recorded: amount_minor keeps the document total and
     * paid_minor holds the historical paid portion with no settlement row, so
     * ageing reports it as evidence_unavailable. Outstanding never exceeds the total.
     * @param array<string,mixed> $invoice
     */
    public function linkIssuedInvoice(int $spaceId, int $invoiceId, array $invoice,
        ?int $outstandingMinor = null): int {
        $this->finance->requireModuleCapability($spaceId, 'librefinance_invoicing', 'invoice.issue');
        if ($invoiceId < 1 || (int)($invoice['paid_minor'] ?? -1) !== 0
            || (int)($invoice['total_minor'] ?? 0) <= 0
            || !in_array($invoice['kind'] ?? null, ['invoice', 'bill'], true)
            || ($outstandingMinor !== null && ($outstandingMinor < 0
                || $outstandingMinor > (int)$invoice['total_minor']))) {
            throw new DomainException('invoice_link_invalid');
        }
        if ($this->linkedObligationId($spaceId, $invoiceId) !== null) {
            throw new DomainException('invoice_already_linked');
        }
        $reference = 'LF-INVOICE-' . $invoiceId;
        $this->insert('lfob_obligations', [
            'space_id' => $spaceId,
            'kind' => $invoice['kind'] === 'invoice' ? 'receivable' : 'payable',
            'description' => ($invoice['kind'] === 'invoice' ? 'Venda ' : 'Compra ')
                . (string)$invoice['number'],
            'reference' => $reference,
            'contact_id' => $invoice['contact_id'] === null ? null : (int)$invoice['contact_id'],
            'amount_minor' => (int)$invoice['total_minor'],
            'paid_minor' => $outstandingMinor === null ? 0
                : (int)$invoice['total_minor'] - $outstandingMinor,
            'currency' => (string)$invoice['currency'],
            'issued_on' => (string)$invoice['issue_on'],
            'due_on' => (string)$invoice['due_on'],
            // Zero evidenced outstanding (historical paid import): settled by
            // evidence only, with no settlement row, journal or payment.
            'status' => $outstandingMinor === 0 ? 'settled'
                : (($outstandingMinor === null || $outstandingMinor === (int)$invoice['total_minor'])
                    ? 'open' : 'partial'),
            'version' => 0,
            'created_by' => $this->uid(),
            'created_at' => time(),
        ]);
        $obligationId = (int)$this->db->lastInsertId('*PREFIX*lfob_obligations');
        $this->insert('lf_invoice_obligation_links', [
            'space_id' => $spaceId,
            'invoice_id' => $invoiceId,
            'obligation_id' => $obligationId,
            'created_at' => time(),
        ]);
        $this->audit($spaceId, $obligationId, 'obligation.from_invoice');
        return $obligationId;
    }

    /**
     * Cancel the open, unpaid obligation linked to a commercially cancelled
     * document. InvoiceService owns the transaction and cancels the document in
     * the same one. Nothing is settled, reversed, posted or deleted: only the
     * status and version change, through a compare-and-swap that also pins
     * paid_minor to zero, and an obligation audit row is written.
     *
     * @return array{obligationId:int,version:int}
     */
    public function cancelForInvoice(int $spaceId, int $invoiceId, int $invoiceTotalMinor): array {
        $this->finance->requireModuleCapability($spaceId, 'librefinance_invoicing', 'invoice.manage');
        $obligationId = $this->linkedObligationId($spaceId, $invoiceId);
        if ($obligationId === null) {
            throw new DomainException('invoice_obligation_unlinked');
        }
        $obligation = $this->find($spaceId, $obligationId);
        if ($obligation === null || $obligation['status'] !== 'open'
            || (int)$obligation['paid_minor'] !== 0
            || (int)$obligation['amount_minor'] !== $invoiceTotalMinor) {
            throw new DomainException('invoice_obligation_mismatch');
        }
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->count('*'))->from('lfob_settlements')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('obligation_id', $q->createNamedParameter($obligationId, IQueryBuilder::PARAM_INT)));
        if ((int)$q->executeQuery()->fetchOne() > 0) {
            throw new DomainException('invoice_has_dependents');
        }
        $version = (int)$obligation['version'];
        $q = $this->db->getQueryBuilder();
        $changed = $q->update('lfob_obligations')
            ->set('status', $q->createNamedParameter('cancelled'))
            ->set('version', $q->createNamedParameter($version + 1, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($obligationId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('open')))
            ->andWhere($q->expr()->eq('paid_minor', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('version', $q->createNamedParameter($version, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        if ($changed !== 1) {
            throw new DomainException('invoice_obligation_mismatch');
        }
        $this->audit($spaceId, $obligationId, 'obligation.invoice_cancelled');
        return ['obligationId' => $obligationId, 'version' => $version + 1];
    }

    /** Read-only one-to-one relationship for a visible commercial invoice. */
    public function linkedObligationId(int $spaceId, int $invoiceId): ?int {
        $this->finance->requireModuleCapability($spaceId, 'librefinance_invoicing', 'invoice.read');
        $q = $this->db->getQueryBuilder();
        $q->select('obligation_id')->from('lf_invoice_obligation_links')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',
                $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $found = $q->executeQuery()->fetchOne();
        return $found === false ? null : (int)$found;
    }

    /**
     * Apply a previously validated and claimed bank journal allocation to the
     * related receivable/payable. InvoiceService owns the transaction and
     * must commit both projections together or roll back both.
     */
    public function recordInvoiceAllocation(int $spaceId, int $invoiceId,
        int $journalId, int $amountMinor, int $previousPaidMinor, int $invoiceTotalMinor): void {
        $this->finance->requireModuleCapability($spaceId, 'librefinance_invoicing', 'invoice.manage');
        if ($amountMinor <= 0 || $journalId <= 0) {
            throw new DomainException('invalid_allocation');
        }
        $obligationId = $this->linkedObligationId($spaceId, $invoiceId);
        if ($obligationId === null) {
            // Do not fabricate past payments or link unrelated legacy
            // invoices by their human-readable number.
            throw new DomainException('invoice_obligation_unlinked');
        }
        $obligation = $this->find($spaceId, $obligationId);
        if ($obligation === null || (int)$obligation['paid_minor'] !== $previousPaidMinor
            || (int)$obligation['amount_minor'] !== $invoiceTotalMinor
            || !in_array($obligation['status'], ['open', 'partial'], true)) {
            throw new DomainException('invoice_obligation_mismatch');
        }
        $newPaid = $previousPaidMinor + $amountMinor;
        if ($newPaid > $invoiceTotalMinor) {
            throw new DomainException('amount_exceeds_balance');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('effective_on')->from('lf_journals')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id',
                $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $paidOn = $q->executeQuery()->fetchOne();
        if ($paidOn === false) {
            throw new DomainException('journal_posting_not_found');
        }
        $status = $newPaid === $invoiceTotalMinor ? 'settled' : 'partial';
        $q = $this->db->getQueryBuilder();
        $changed = $q->update('lfob_obligations')
            ->set('paid_minor', $q->createNamedParameter($newPaid, IQueryBuilder::PARAM_INT))
            ->set('status', $q->createNamedParameter($status))
            ->set('version', $q->createNamedParameter(
                (int)$obligation['version'] + 1, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id',
                $q->createNamedParameter($obligationId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('version',
                $q->createNamedParameter((int)$obligation['version'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('paid_minor',
                $q->createNamedParameter($previousPaidMinor, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        if ($changed !== 1) {
            throw new DomainException('invoice_obligation_mismatch');
        }
        $this->insert('lfob_settlements', [
            'space_id' => $spaceId,
            'obligation_id' => $obligationId,
            'operation_key' => 'invoice:' . $invoiceId . ':journal:' . $journalId,
            'request_hash' => hash('sha256', json_encode(
                [$obligationId, $amountMinor, (string)$paidOn, $journalId],
                JSON_THROW_ON_ERROR)),
            'amount_minor' => $amountMinor,
            'paid_on' => (string)$paidOn,
            'journal_id' => $journalId,
            'note' => 'Commercial invoice payment allocation',
            'created_by' => $this->uid(),
            'created_at' => time(),
        ]);
        $this->audit($spaceId, $obligationId, 'obligation.invoice_allocation');
    }

    /** @param array<string,mixed> $obligation */
    private static function requireLoan(array $obligation, bool $forLoan): void {
        if (str_starts_with((string)$obligation['reference'], self::LOAN_REFERENCE) !== $forLoan) {
            throw new DomainException('loan_payment_via_loan');
        }
    }

    /**
     * Open again the installment of a loan whose payment journal the loan has just reversed, inside its
     * transaction. The loan keeps the history of the payment.
     */
    public function reopenForLoan(int $spaceId, int $id, int $journalId): void {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.manage');
        $obligation = $this->find($spaceId, $id) ?? throw new DomainException('obligation_not_found');
        self::requireLoan($obligation, true);
        if ($obligation['status'] !== 'settled') {
            throw new DomainException('concurrent_change');
        }
        $d = $this->db->getQueryBuilder();
        $removed = $d->delete('lfob_settlements')
            ->where($d->expr()->eq('space_id', $d->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($d->expr()->eq('obligation_id', $d->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($d->expr()->eq('journal_id', $d->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        $u = $this->db->getQueryBuilder();
        $changed = $u->update('lfob_obligations')
            ->set('paid_minor', $u->createNamedParameter(0, IQueryBuilder::PARAM_INT))
            ->set('status', $u->createNamedParameter('open'))
            ->set('version', $u->createNamedParameter((int)$obligation['version'] + 1, IQueryBuilder::PARAM_INT))
            ->where($u->expr()->eq('id', $u->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($u->expr()->eq('space_id', $u->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($u->expr()->eq('version', $u->createNamedParameter((int)$obligation['version'], IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        if ($removed !== 1 || $changed !== 1) {
            throw new DomainException('concurrent_change');
        }
        $this->audit($spaceId, $id, 'obligation.loan_payment_reversed');
    }

    /**
     * Undo recordInvoiceAllocation() for one reversed invoice payment, inside the caller's transaction:
     * its settlement row is removed and the obligation is open (or partial) again. An allocation that
     * never recorded a settlement (imported before obligations were linked) changes nothing here.
     */
    public function reverseInvoiceAllocation(int $spaceId, int $invoiceId, int $journalId, int $amountMinor): void {
        $this->finance->requireModuleCapability($spaceId, 'librefinance_invoicing', 'invoice.manage');
        $obligationId = $this->linkedObligationId($spaceId, $invoiceId);
        if ($obligationId === null) {
            return;
        }
        $key = 'invoice:' . $invoiceId . ':journal:' . $journalId;
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'amount_minor')->from('lfob_settlements')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('obligation_id', $q->createNamedParameter($obligationId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('operation_key', $q->createNamedParameter($key)));
        $settlement = $q->executeQuery()->fetchAssociative();
        if ($settlement === false) {
            return;
        }
        $obligation = $this->find($spaceId, $obligationId);
        if ($obligation === null || (int)$settlement['amount_minor'] !== $amountMinor
            || (int)$obligation['paid_minor'] < $amountMinor
            || !in_array($obligation['status'], ['partial', 'settled'], true)) {
            throw new DomainException('invoice_obligation_mismatch');
        }
        $paid = (int)$obligation['paid_minor'] - $amountMinor;
        $d = $this->db->getQueryBuilder();
        $removed = $d->delete('lfob_settlements')
            ->where($d->expr()->eq('id', $d->createNamedParameter((int)$settlement['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($d->expr()->eq('space_id', $d->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        $u = $this->db->getQueryBuilder();
        $changed = $u->update('lfob_obligations')
            ->set('paid_minor', $u->createNamedParameter($paid, IQueryBuilder::PARAM_INT))
            ->set('status', $u->createNamedParameter($paid === 0 ? 'open' : 'partial'))
            ->set('version', $u->createNamedParameter((int)$obligation['version'] + 1, IQueryBuilder::PARAM_INT))
            ->where($u->expr()->eq('id', $u->createNamedParameter($obligationId, IQueryBuilder::PARAM_INT)))
            ->andWhere($u->expr()->eq('space_id', $u->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($u->expr()->eq('version', $u->createNamedParameter((int)$obligation['version'], IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        if ($removed !== 1 || $changed !== 1) {
            throw new DomainException('invoice_obligation_mismatch');
        }
        $this->audit($spaceId, $obligationId, 'obligation.invoice_allocation_reversed');
    }

    /**
     * Enable generation for a previewed schedule. The caller must present the
     * exact previewed issue dates and the previewed amount; any drift is
     * refused. Only future occurrences are materialized, as pending rows.
     * Nothing is created, settled, posted or sent to a bank here.
     *
     * @param list<mixed> $approvedIssuedOn
     * @return array<string,mixed>
     */
    public function approveRecurrence(int $spaceId, int $obligationId, int $count, int $stepMonths,
        string $endOfMonth, array $approvedIssuedOn, int $approvedAmountMinor, ?RecurrenceRule $rule = null): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.manage');
        $rule = self::ruleOrLegacy($rule, $count, $stepMonths, $endOfMonth);
        $preview = $this->recurrencePreview($spaceId, $obligationId, $count, $stepMonths, $endOfMonth, $rule);
        $source = $this->find($spaceId, $obligationId);
        if ($source === null) {
            throw new DomainException('obligation_not_found');
        }
        $this->assertApproved($preview['occurrences'], (int)$preview['amountMinor'],
            $approvedIssuedOn, $approvedAmountMinor);
        $future = [];
        foreach ($preview['occurrences'] as $o) {
            $future[(int)$o['index']] = $o;
        }
        if ($future === []) {
            throw new DomainException('recurrence_not_future');
        }
        $today = $this->clock->today($spaceId);
        $window = self::window($rule, (string)$source['issued_on'], (string)$source['due_on'], 1, $today,
            RecurrenceRule::horizon(max($today, (string)$source['issued_on'])));
        $uid = $this->uid();
        $now = time();
        $this->db->beginTransaction();
        try {
            $this->insert('lfob_rec_templates', [
                'space_id' => $spaceId, 'source_obligation_id' => $obligationId,
                'active_source_id' => $obligationId, 'version' => 1,
            ] + $rule->columns() + [
                'next_index' => $window['complete'] ? 0 : $window['nextIndex'],
                'materialized_through' => $window['complete'] ? null : $window['through'],
                'effective_start' => reset($future)['issuedOn'],
                'stop_on' => null, 'paused' => 0, 'status' => 'active',
                'kind' => (string)$source['kind'], 'description' => (string)$source['description'],
                'amount_minor' => (int)$source['amount_minor'], 'currency' => (string)$source['currency'],
                'contact_id' => $source['contact_id'] === null ? null : (int)$source['contact_id'],
                'base_issued_on' => (string)$source['issued_on'], 'base_due_on' => (string)$source['due_on'],
                'last_run_created' => 0, 'created_by' => $uid, 'updated_by' => $uid,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $templateId = (int)$this->db->lastInsertId('*PREFIX*lfob_rec_templates');
            $this->insertOccurrences($spaceId, $templateId, 1, $future, $now);
            $this->audit($spaceId, $obligationId, 'obligation.recurrence_approved');
            // Idempotent: add() ignores an already registered job (clean installs skip postSchemaChange).
            $this->jobs->add(GenerateRecurringObligationsJob::class);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('recurrence_already_enabled', previous: $e);
            }
            throw $e;
        }
        return $this->templateDetail($spaceId, $templateId);
    }

    /**
     * Change the template to a new version. Occurrences already created keep
     * their obligation; only pending or blocked occurrences are replaced.
     *
     * @param list<mixed> $approvedIssuedOn
     * @return array<string,mixed>
     */
    public function reviseRecurrence(int $spaceId, int $templateId, int $count, int $stepMonths,
        string $endOfMonth, array $approvedIssuedOn, int $approvedAmountMinor, ?RecurrenceRule $rule = null): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.manage');
        $tpl = $this->requireLiveTemplate($spaceId, $templateId);
        $rule = self::ruleOrLegacy($rule, $count, $stepMonths, $endOfMonth);
        $today = $this->clock->today($spaceId);
        // The approver reviewed the same list the preview shows: dates after today, up to the horizon.
        $window = self::window($rule, (string)$tpl['base_issued_on'], (string)$tpl['base_due_on'], 1, $today,
            RecurrenceRule::horizon(max($today, (string)$tpl['base_issued_on'])));
        $occurrences = array_values($window['occurrences']);
        $this->assertApproved($occurrences, (int)$tpl['amount_minor'], $approvedIssuedOn, $approvedAmountMinor);
        $oldVersion = (int)$tpl['version'];
        $now = time();
        $this->db->beginTransaction();
        try {
            // Claim the version bump first, then read the cutoff in the same transaction, so a
            // date a worker created under the old version is never re-enqueued as pending.
            $q = $this->db->getQueryBuilder();
            $changed = $q->update('lfob_rec_templates')
                ->set('version', $q->createNamedParameter($oldVersion + 1, IQueryBuilder::PARAM_INT))
                ->set('updated_by', $q->createNamedParameter($this->uid()))
                ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('version', $q->createNamedParameter($oldVersion, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->neq('status', $q->createNamedParameter('stopped')))
                ->executeStatement();
            if ($changed !== 1) {
                throw new DomainException('concurrent_change');
            }
            $q = $this->db->getQueryBuilder();
            $q->select($q->func()->max('issued_on'))->from('lfob_rec_occurrences')
                ->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('created')));
            $lastCreated = $q->executeQuery()->fetchOne();
            $floor = max($today, $lastCreated === false || $lastCreated === null ? '' : (string)$lastCreated);
            $future = array_filter($window['occurrences'], static fn(array $o): bool => $o['issuedOn'] > $floor);
            if ($future === []) {
                throw new DomainException('recurrence_not_future');
            }
            $q = $this->db->getQueryBuilder();
            $q->update('lfob_rec_templates');
            foreach ($rule->columns() + [
                'next_index' => $window['complete'] ? 0 : $window['nextIndex'],
                'materialized_through' => $window['complete'] ? null : $window['through'],
                'extend_error' => null,
                'effective_start' => reset($future)['issuedOn'],
            ] as $column => $value) {
                $q->set($column, $value === null ? $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
                    : $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
            }
            $q->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            $this->cancelOpenOccurrences($templateId, $now);
            $this->insertOccurrences($spaceId, $templateId, $oldVersion + 1, $future, $now);
            $this->audit($spaceId, (int)$tpl['source_obligation_id'], 'obligation.recurrence_revised');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->templateDetail($spaceId, $templateId);
    }

    /** @return array<string,mixed> */
    public function pauseRecurrence(int $spaceId, int $templateId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.manage');
        $this->requireLiveTemplate($spaceId, $templateId);
        $this->db->beginTransaction();
        try {
            $this->updateTemplate($spaceId, $templateId, ['paused' => 1]);
            // Re-read after the guarded update: a concurrent stop makes this throw.
            $tpl = $this->requireLiveTemplate($spaceId, $templateId);
            // Bump the state token of pending occurrences so a worker that already read
            // paused = 0 cannot commit an obligation after pause returned (see blockOccurrence()).
            $q = $this->db->getQueryBuilder();
            $q->update('lfob_rec_occurrences')
                ->set('attempts', $q->createFunction('attempts + 1'))
                ->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('template_version',
                    $q->createNamedParameter((int)$tpl['version'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('pending')))
                ->executeStatement();
            $this->audit($spaceId, (int)$tpl['source_obligation_id'], 'obligation.recurrence_paused');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->templateDetail($spaceId, $templateId);
    }

    /**
     * Resume generation. Occurrences blocked in the current version are
     * retried; created obligations are never touched.
     *
     * @return array<string,mixed>
     */
    public function resumeRecurrence(int $spaceId, int $templateId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.manage');
        $this->db->beginTransaction();
        try {
            // The guarded update takes the row lock and serializes against revise/stop;
            // the version used below is read only after that lock is held.
            $this->updateTemplate($spaceId, $templateId, ['paused' => 0]);
            $q = $this->db->getQueryBuilder();
            $q->update('lfob_rec_templates')
                ->set('extend_error', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            // Re-read after the update (some drivers report 0 rows for a no-op update).
            $tpl = $this->requireLiveTemplate($spaceId, $templateId);
            // Invalidate refusals computed by in-flight workers for the superseded state:
            // the attempts counter is the occurrence's state token (see blockOccurrence()).
            $q = $this->db->getQueryBuilder();
            $q->update('lfob_rec_occurrences')
                ->set('attempts', $q->createFunction('attempts + 1'))
                ->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('template_version',
                    $q->createNamedParameter((int)$tpl['version'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('pending')))
                ->executeStatement();
            $q = $this->db->getQueryBuilder();
            $q->update('lfob_rec_occurrences')
                ->set('attempts', $q->createFunction('attempts + 1'))
                ->set('status', $q->createNamedParameter('pending'))
                ->set('blocked_reason', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('template_version',
                    $q->createNamedParameter((int)$tpl['version'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('blocked')))
                ->executeStatement();
            $this->audit($spaceId, (int)$tpl['source_obligation_id'], 'obligation.recurrence_resumed');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->templateDetail($spaceId, $templateId);
    }

    /**
     * Stop permanently. Pending and blocked occurrences are cancelled;
     * already generated obligations are never deleted or changed.
     *
     * @return array<string,mixed>
     */
    public function stopRecurrence(int $spaceId, int $templateId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.cancel');
        $tpl = $this->findTemplate($spaceId, $templateId);
        if ($tpl === null) {
            throw new DomainException('recurrence_not_found');
        }
        if ($tpl['status'] === 'stopped') {
            return $this->templateDetail($spaceId, $templateId);
        }
        $now = time();
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $changed = $q->update('lfob_rec_templates')
                ->set('status', $q->createNamedParameter('stopped'))
                ->set('active_source_id', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('stop_on', $q->createNamedParameter($this->clock->today($spaceId)))
                ->set('updated_by', $q->createNamedParameter($this->uid()))
                ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->neq('status', $q->createNamedParameter('stopped')))
                ->executeStatement();
            if ($changed === 1) {
                $this->cancelOpenOccurrences($templateId, $now);
                $this->audit($spaceId, (int)$tpl['source_obligation_id'], 'obligation.recurrence_stopped');
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->templateDetail($spaceId, $templateId);
    }

    /** @return array<string,mixed> */
    public function recurrenceTemplates(int $spaceId, int $sourceObligationId = 0, int $beforeId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.read');
        if ($sourceObligationId < 0 || $beforeId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfob_rec_templates')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if ($sourceObligationId > 0) {
            $q->andWhere($q->expr()->eq('source_obligation_id',
                $q->createNamedParameter($sourceObligationId, IQueryBuilder::PARAM_INT)));
        }
        if ($beforeId > 0) {
            $q->andWhere($q->expr()->lt('id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
        }
        $q->orderBy('id', 'DESC')->setMaxResults(51);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        $nextBeforeId = $more ? (int)end($rows)['id'] : null;
        $counts = $this->occurrenceCounts(array_map(static fn(array $r): int => (int)$r['id'], $rows));
        return ['templates' => array_map(fn(array $r): array => $this->templateView($r,
            $counts[(int)$r['id']] ?? []), $rows), 'nextBeforeId' => $nextBeforeId];
    }

    /** @return array<string,mixed> */
    public function recurrenceOccurrences(int $spaceId, int $templateId, int $afterId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        if ($this->findTemplate($spaceId, $templateId) === null) {
            throw new DomainException('recurrence_not_found');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfob_rec_occurrences')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(51);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        $out = array_map(static fn(array $r): array => [
            'id' => (int)$r['id'], 'templateId' => (int)$r['template_id'],
            'templateVersion' => (int)$r['template_version'], 'index' => (int)$r['occurrence_index'],
            'issuedOn' => (string)$r['issued_on'], 'dueOn' => (string)$r['due_on'],
            'generateOn' => (string)($r['generate_on'] ?? $r['issued_on']),
            'status' => (string)$r['status'],
            'obligationId' => $r['obligation_id'] === null ? null : (int)$r['obligation_id'],
            'blockedReason' => $r['blocked_reason'] === null ? null : (string)$r['blocked_reason'],
        ], $rows);
        return ['occurrences' => $out, 'nextAfterId' => $more ? (int)end($out)['id'] : null];
    }

    /**
     * Native background-job entry point: create the obligations of pending
     * occurrences whose issue date has arrived, oldest first, at most $limit
     * per call. Missed runs are caught up because selection is "issue date
     * not after today". Each occurrence acts as the template's last authorized
     * actor and revalidates that actor's current capability, so a revoked
     * actor blocks the occurrence instead of creating it. The unique
     * occurrence key plus a conditional claim make retries and concurrent
     * workers harmless.
     *
     * @return array{processed:int,created:int,blocked:int,skipped:int,failed:int}
     */
    public function generateDue(string $today = '', int $limit = 50): array {
        if ($today !== '') {
            self::date($today);
        }
        if ($limit < 1 || $limit > 100) {
            throw new DomainException('invalid_batch');
        }
        $summary = ['processed' => 0, 'created' => 0, 'blocked' => 0, 'skipped' => 0, 'failed' => 0];
        // Each workspace runs on its own business date; an explicit date (tests, catch-up) applies to all.
        foreach ($today !== '' ? [null] : $this->spacesWithLiveTemplates() as $spaceId) {
            $day = $today !== '' ? $today : $this->clock->today((int)$spaceId);
            $this->extendWindows($day, $spaceId);
            $left = $limit - $summary['processed'];
            if ($left < 1) {
                break;
            }
            foreach ($this->generateDueIn($day, $left, $spaceId) as $key => $value) {
                $summary[$key] += $value;
            }
        }
        return $summary;
    }

    /** @return list<int> */
    private function spacesWithLiveTemplates(): array {
        $q = $this->db->getQueryBuilder();
        $q->selectDistinct('space_id')->from('lfob_rec_templates')
            ->where($q->expr()->eq('status', $q->createNamedParameter('active')))
            ->orderBy('space_id', 'ASC');
        return array_map('intval', array_column($q->executeQuery()->fetchAllAssociative(), 'space_id'));
    }

    /**
     * Store the next occurrences of open-ended or long rules, up to the horizon after $today.
     * The guarded next_index update makes a concurrent run extend each template only once.
     */
    private function extendWindows(string $today, ?int $spaceId): void {
        $horizon = RecurrenceRule::horizon($today);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfob_rec_templates')
            ->where($q->expr()->eq('status', $q->createNamedParameter('active')))
            ->andWhere($q->expr()->eq('paused', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('next_index', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('extend_error'))
            ->andWhere($q->expr()->orX(
                $q->expr()->isNull('materialized_through'),
                $q->expr()->lt('materialized_through', $q->createNamedParameter($horizon)),
            ))
            ->orderBy('materialized_through', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults(20);
        if ($spaceId !== null) {
            $q->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        }
        foreach ($q->executeQuery()->fetchAllAssociative() as $tpl) {
            try {
                $this->extendTemplate($tpl, $horizon);
            } catch (\Throwable $e) {
                $reason = $e instanceof DomainException ? $e->getMessage() : 'generation_failed';
                // Not retried on every run (no repeated notices, no starving of other templates):
                // a resume or a revision clears the mark and tries again.
                $u = $this->db->getQueryBuilder();
                $u->update('lfob_rec_templates')
                    ->set('extend_error', $u->createNamedParameter(substr($reason, 0, 64)))
                    ->where($u->expr()->eq('id', $u->createNamedParameter((int)$tpl['id'], IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
                $this->alerts->notify('recurrence_extend_failed', 'obligation', (int)$tpl['space_id'],
                    (int)$tpl['id'], 0, '', $reason,
                    (string)$tpl['description'], [(string)$tpl['updated_by'], (string)$tpl['created_by']]);
            }
        }
    }

    /** @param array<string,mixed> $tpl */
    private function extendTemplate(array $tpl, string $horizon): void {
        $rule = RecurrenceRule::fromRow($tpl);
        $from = (int)$tpl['next_index'];
        $window = self::window($rule, (string)$tpl['base_issued_on'], (string)$tpl['base_due_on'], $from, null, $horizon);
        $now = time();
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $claimed = $q->update('lfob_rec_templates')
                ->set('next_index', $q->createNamedParameter($window['complete'] ? 0 : $window['nextIndex'], IQueryBuilder::PARAM_INT))
                ->set('materialized_through', $window['complete'] ? $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
                    : $q->createNamedParameter($window['through']))
                ->where($q->expr()->eq('id', $q->createNamedParameter((int)$tpl['id'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('next_index', $q->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('version', $q->createNamedParameter((int)$tpl['version'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('active')))
                ->executeStatement();
            if ($claimed === 1) {
                $this->insertOccurrences((int)$tpl['space_id'], (int)$tpl['id'], (int)$tpl['version'],
                    $window['occurrences'], $now);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return array{processed:int,created:int,blocked:int,skipped:int,failed:int} */
    private function generateDueIn(string $today, int $limit, ?int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('o.id', 'o.space_id', 'o.template_id', 'o.template_version',
                'o.occurrence_index', 'o.issued_on', 'o.due_on')
            ->from('lfob_rec_occurrences', 'o')
            ->innerJoin('o', 'lfob_rec_templates', 't', 't.id = o.template_id AND t.version = o.template_version')
            ->where($q->expr()->eq('o.status', $q->createNamedParameter('pending')))
            // generate_on is the issue date minus the template's lead days.
            ->andWhere($q->expr()->orX(
                $q->expr()->lte('o.generate_on', $q->createNamedParameter($today)),
                $q->expr()->andX($q->expr()->isNull('o.generate_on'),
                    $q->expr()->lte('o.issued_on', $q->createNamedParameter($today))),
            ))
            ->andWhere($q->expr()->eq('t.status', $q->createNamedParameter('active')))
            ->andWhere($q->expr()->eq('t.paused', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->orderBy('o.issued_on', 'ASC')->addOrderBy('o.id', 'ASC')
            ->setMaxResults($limit);
        if ($spaceId !== null) {
            $q->andWhere($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        }
        $summary = ['processed' => 0, 'created' => 0, 'blocked' => 0, 'skipped' => 0, 'failed' => 0];
        $perTemplate = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            ++$summary['processed'];
            $templateId = (int)$row['template_id'];
            $perTemplate[$templateId] ??= 0;
            try {
                $outcome = $this->generateOccurrence($row);
            } catch (\Throwable $e) {
                // Leave the occurrence pending: the next run retries it.
                $outcome = 'failed';
            }
            ++$summary[$outcome];
            if ($outcome === 'created') {
                ++$perTemplate[$templateId];
            } elseif ($outcome === 'blocked') {
                $this->notifyBlocked((int)$row['id']);
            }
        }
        foreach ($perTemplate as $templateId => $created) {
            $q = $this->db->getQueryBuilder();
            $q->update('lfob_rec_templates')
                ->set('last_run_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->set('last_run_created', $q->createNamedParameter($created, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
        }
        return $summary;
    }

    private function notifyBlocked(int $occurrenceId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('o.space_id', 'o.template_id', 'o.issued_on', 'o.blocked_reason', 't.description',
                't.updated_by', 't.created_by')
            ->from('lfob_rec_occurrences', 'o')
            ->innerJoin('o', 'lfob_rec_templates', 't', 't.id = o.template_id')
            ->where($q->expr()->eq('o.id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)));
        $r = $q->executeQuery()->fetchAssociative();
        if ($r === false) {
            return;
        }
        $this->alerts->notify('recurrence_blocked', 'obligation', (int)$r['space_id'], (int)$r['template_id'],
            $occurrenceId, (string)$r['issued_on'], (string)$r['blocked_reason'], (string)$r['description'],
            [(string)$r['updated_by'], (string)$r['created_by']]);
    }

    /**
     * @param array<string,mixed> $row candidate occurrence (possibly stale)
     * @return 'created'|'blocked'|'skipped'
     */
    private function generateOccurrence(array $row): string {
        $occurrenceId = (int)$row['id'];
        $tpl = $this->findTemplateById((int)$row['template_id']);
        if ($tpl === null) {
            return 'skipped';
        }
        $q = $this->db->getQueryBuilder();
        $q->select('attempts')->from('lfob_rec_occurrences')
            ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('pending')));
        $seen = $q->executeQuery()->fetchOne();
        if ($seen === false) {
            return 'skipped';
        }
        $row['seen_attempts'] = (int)$seen;
        $actor = $this->users->get((string)$tpl['updated_by']);
        if ($actor === null || !$actor->isEnabled()) {
            return $this->blockOccurrence($occurrenceId, 'actor_unavailable', (int)$tpl['id'],
                (string)$tpl['updated_by'], (int)$row['template_version'], (int)$seen);
        }
        $previous = $this->session->getUser();
        $this->session->setUser($actor);
        try {
            return $this->generateAsActor($row, (string)$tpl['updated_by']);
        } finally {
            $this->session->setUser($previous);
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return 'created'|'blocked'|'skipped'
     */
    private function generateAsActor(array $row, string $actorUid): string {
        $occurrenceId = (int)$row['id'];
        $spaceId = (int)$row['space_id'];
        $this->db->beginTransaction();
        try {
            // Conditional claim: only one worker flips the row from pending.
            // A concurrent worker blocks on the row lock and then matches 0 rows.
            $q = $this->db->getQueryBuilder();
            $claimed = $q->update('lfob_rec_occurrences')
                ->set('attempts', $q->createFunction('attempts + 1'))
                ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('pending')))
                ->andWhere($q->expr()->eq('attempts',
                    $q->createNamedParameter((int)$row['seen_attempts'], IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            $tpl = $claimed === 1 ? $this->findTemplateById((int)$row['template_id']) : null;
            // Act only as the actor whose template state is validated here.
            if ($tpl === null || $tpl['status'] !== 'active' || (int)$tpl['paused'] !== 0
                || (int)$tpl['version'] !== (int)$row['template_version']
                || (string)$tpl['updated_by'] !== $actorUid) {
                $this->db->rollBack();
                return 'skipped';
            }
            // A date already created under another version is never created twice.
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lfob_rec_occurrences')
                ->where($q->expr()->eq('template_id', $q->createNamedParameter((int)$tpl['id'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('created')))
                ->andWhere($q->expr()->eq('issued_on', $q->createNamedParameter((string)$row['issued_on'])))
                ->setMaxResults(1);
            if ($q->executeQuery()->fetchOne() !== false) {
                $q = $this->db->getQueryBuilder();
                $q->update('lfob_rec_occurrences')
                    ->set('status', $q->createNamedParameter('cancelled'))
                    ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                    ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
                $this->db->commit();
                return 'skipped';
            }
            // Occurrence data comes from the stored row, never the caller's copy.
            $q = $this->db->getQueryBuilder();
            $q->select('*')->from('lfob_rec_occurrences')
                ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)));
            $occurrence = $q->executeQuery()->fetchAssociative();
            if ($occurrence === false) {
                $this->db->rollBack();
                return 'skipped';
            }
            $issuedOn = (string)$occurrence['issued_on'];
            $dueOn = (string)$occurrence['due_on'];
            // Eligibility, scope, currency and period rules, then the caller's
            // current capability inside the authoritative create().
            if ($this->find($spaceId, (int)$tpl['source_obligation_id']) === null) {
                throw new DomainException('obligation_not_found');
            }
            if ($issuedOn < (string)$tpl['effective_start']
                || ($tpl['stop_on'] !== null && $issuedOn > (string)$tpl['stop_on'])) {
                throw new DomainException('occurrence_outside_period');
            }
            $this->finance->requireModuleCapability($spaceId, self::MODULE, 'obligations.manage');
            if ((string)$tpl['currency'] !== $this->finance->currency($spaceId, self::MODULE)) {
                throw new DomainException('obligation_currency_mismatch');
            }
            $created = $this->create($spaceId, (string)$tpl['kind'], (string)$tpl['description'],
                sprintf('LF-REC-%d-V%d-%d', (int)$tpl['id'], (int)$occurrence['template_version'],
                    (int)$occurrence['occurrence_index']),
                (int)$tpl['amount_minor'], $issuedOn, $dueOn,
                $tpl['contact_id'] === null ? null : (int)$tpl['contact_id']);
            $q = $this->db->getQueryBuilder();
            $done = $q->update('lfob_rec_occurrences')
                ->set('status', $q->createNamedParameter('created'))
                ->set('obligation_id', $q->createNamedParameter((int)$created['id'], IQueryBuilder::PARAM_INT))
                ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('pending')))
                ->executeStatement();
            if ($done !== 1) {
                throw new DomainException('concurrent_change');
            }
            $this->audit($spaceId, (int)$created['id'], 'obligation.recurrence_generated');
            $this->db->commit();
            return 'created';
        } catch (DomainException $e) {
            $this->db->rollBack();
            return $this->blockOccurrence($occurrenceId, $e->getMessage(), (int)$row['template_id'],
                $actorUid, (int)$row['template_version'], (int)$row['seen_attempts']);
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Record a refusal only for the state that produced it. $seenAttempts is the occurrence's
     * attempts counter read when the worker picked it up; resume, pause and revision change
     * it (or the status), so a refusal for superseded state never leaves the row blocked.
     *
     * @return 'blocked'|'skipped'
     */
    private function blockOccurrence(int $occurrenceId, string $reason, int $templateId, string $actorUid,
        int $version, int $seenAttempts): string {
        $this->db->beginTransaction();
        try {
            // Lock the template row only while it still holds the state (actor, version, not
            // paused) that produced the refusal; a resume, revision or stop that ran meanwhile wins.
            $q = $this->db->getQueryBuilder();
            $held = $q->update('lfob_rec_templates')
                ->set('last_run_at', $q->createFunction('last_run_at'))
                ->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('updated_by', $q->createNamedParameter($actorUid)))
                ->andWhere($q->expr()->eq('version', $q->createNamedParameter($version, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('paused', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('active')))
                ->executeStatement();
            $result = $held === 1 ? $this->writeBlock($occurrenceId, $reason, $seenAttempts) : 'skipped';
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return 'blocked'|'skipped' */
    private function writeBlock(int $occurrenceId, string $reason, int $seenAttempts): string {
        $q = $this->db->getQueryBuilder();
        $changed = $q->update('lfob_rec_occurrences')
            ->set('status', $q->createNamedParameter('blocked'))
            ->set('blocked_reason', $q->createNamedParameter(substr($reason, 0, 64)))
            ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('pending')))
            ->andWhere($q->expr()->eq('attempts', $q->createNamedParameter($seenAttempts, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        return $changed === 1 ? 'blocked' : 'skipped';
    }

    /**
     * @param list<array{issuedOn:string,dueOn:string}> $previewed
     * @param list<mixed> $approvedIssuedOn
     */
    private function assertApproved(array $previewed, int $previewedAmount,
        array $approvedIssuedOn, int $approvedAmount): void {
        $expected = array_map(static fn(array $o): string => $o['issuedOn'], $previewed);
        if ($approvedAmount !== $previewedAmount || array_values($approvedIssuedOn) !== $expected) {
            throw new DomainException('preview_changed');
        }
    }

    /** @param array<int,array{issuedOn:string,dueOn:string,generateOn?:string}> $future */
    private function insertOccurrences(int $spaceId, int $templateId, int $version, array $future, int $now): void {
        foreach ($future as $index => $occurrence) {
            $this->insert('lfob_rec_occurrences', [
                'space_id' => $spaceId, 'template_id' => $templateId, 'template_version' => $version,
                'occurrence_index' => $index, 'issued_on' => $occurrence['issuedOn'],
                'due_on' => $occurrence['dueOn'], 'generate_on' => $occurrence['generateOn'] ?? $occurrence['issuedOn'],
                'status' => 'pending', 'attempts' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    private function cancelOpenOccurrences(int $templateId, int $now): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfob_rec_occurrences')
            ->set('status', $q->createNamedParameter('cancelled'))
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(
                ['pending', 'blocked'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->executeStatement();
    }

    /** @param array<string,int> $values */
    private function updateTemplate(int $spaceId, int $templateId, array $values): int {
        $q = $this->db->getQueryBuilder();
        $q->update('lfob_rec_templates');
        foreach ($values as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, IQueryBuilder::PARAM_INT));
        }
        $affected = $q->set('updated_by', $q->createNamedParameter($this->uid()))
            ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('active')))
            ->executeStatement();
        return (int)$affected;
    }

    /** @return array<string,mixed> */
    private function requireLiveTemplate(int $spaceId, int $templateId): array {
        $tpl = $this->findTemplate($spaceId, $templateId);
        if ($tpl === null) {
            throw new DomainException('recurrence_not_found');
        }
        if ($tpl['status'] !== 'active') {
            throw new DomainException('recurrence_stopped');
        }
        return $tpl;
    }

    /** @return array<string,mixed>|null */
    private function findTemplate(int $spaceId, int $templateId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfob_rec_templates')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @return array<string,mixed>|null */
    private function findTemplateById(int $templateId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfob_rec_templates')
            ->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @return array<string,mixed> */
    private function templateDetail(int $spaceId, int $templateId): array {
        $tpl = $this->findTemplate($spaceId, $templateId);
        if ($tpl === null) {
            throw new DomainException('recurrence_not_found');
        }
        $counts = $this->occurrenceCounts([$templateId]);
        return ['template' => $this->templateView($tpl, $counts[$templateId] ?? [])];
    }

    /**
     * @param list<int> $ids
     * @return array<int,array<string,int>>
     */
    private function occurrenceCounts(array $ids): array {
        if ($ids === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('template_id', 'status')
            ->selectAlias($q->func()->count('*'), 'total')
            ->from('lfob_rec_occurrences')
            ->where($q->expr()->in('template_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->groupBy('template_id', 'status');
        $counts = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $counts[(int)$r['template_id']][(string)$r['status']] = (int)$r['total'];
        }
        return $counts;
    }

    /**
     * @param array<string,mixed> $r
     * @param array<string,int> $counts
     * @return array<string,mixed>
     */
    private function templateView(array $r, array $counts): array {
        return [
            'id' => (int)$r['id'], 'sourceObligationId' => (int)$r['source_obligation_id'],
            'version' => (int)$r['version'], 'count' => (int)$r['occurrence_count'],
            'stepMonths' => (int)$r['step_months'], 'endOfMonth' => (string)$r['end_of_month'],
            'effectiveStart' => (string)$r['effective_start'],
            'stopOn' => $r['stop_on'] === null ? null : (string)$r['stop_on'],
            'paused' => (int)$r['paused'] === 1, 'status' => (string)$r['status'],
            'kind' => (string)$r['kind'], 'description' => (string)$r['description'],
            'amountMinor' => (int)$r['amount_minor'], 'currency' => (string)$r['currency'],
            'contactId' => $r['contact_id'] === null ? null : (int)$r['contact_id'],
            'lastRunAt' => $r['last_run_at'] === null ? null : (int)$r['last_run_at'],
            'lastRunCreated' => (int)$r['last_run_created'],
            'rule' => RecurrenceRule::fromRow($r)->describe(),
            'scheduledThrough' => $r['materialized_through'] === null ? null : (string)$r['materialized_through'],
            'extendError' => ($r['extend_error'] ?? null) === null ? null : (string)$r['extend_error'],
            'createdBy' => (string)$r['created_by'], 'updatedBy' => (string)$r['updated_by'],
            'counts' => [
                'pending' => $counts['pending'] ?? 0, 'created' => $counts['created'] ?? 0,
                'blocked' => $counts['blocked'] ?? 0, 'cancelled' => $counts['cancelled'] ?? 0,
            ],
        ];
    }

    private function invoiceIdForObligation(int $spaceId, int $obligationId): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('invoice_id')->from('lf_invoice_obligation_links')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('obligation_id',
                $q->createNamedParameter($obligationId, IQueryBuilder::PARAM_INT)));
        $id = $q->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /** @return array<string,mixed>|null */
    private function find(int $spaceId, int $id): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfob_obligations')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @return array<string,mixed>|null */
    private function findSettlementByKey(int $spaceId, string $key): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'request_hash')->from('lfob_settlements')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('operation_key', $q->createNamedParameter($key)));
        return $q->executeQuery()->fetchAssociative() ?: null;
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

    private function audit(int $spaceId, int $id, string $action): void {
        $this->insert('lfob_audit', [
            'space_id' => $spaceId, 'obligation_id' => $id,
            'actor_uid' => $this->uid(), 'action' => $action, 'occurred_at' => time(),
        ]);
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }

    private static function date(string $date): void {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new DomainException('invalid_date');
        }
    }

    /** @param array<string,mixed> $row */
    private static function cast(array $row): array {
        foreach (['id', 'amount_minor', 'paid_minor', 'version'] as $field) {
            $row[$field] = (int)$row[$field];
        }
        $row['contact_id'] = $row['contact_id'] === null ? null : (int)$row['contact_id'];
        return $row;
    }
}
