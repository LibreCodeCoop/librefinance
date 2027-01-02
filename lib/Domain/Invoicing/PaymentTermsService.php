<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Invoicing;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Domain\Obligations\ObligationService;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Reusable payment terms, the holidays of a workspace, and the installments and late charges of one document.
 *
 * A document keeps its own copy of the term it received: later changes to the term or to the holidays never reach it.
 * While it is a draft, the copy follows its issue date and total; issuing freezes it. A late charge never changes the
 * document either: it is previewed, then a person charges it as a separate receivable or waives it with a reason.
 */
final class PaymentTermsService {
    private const MODULE = 'librefinance_invoicing';
    private const MAX_TERMS = 100;
    private const MAX_HOLIDAYS = 1000;

    public function __construct(
        private FinanceApi $finance,
        private AccessService $access,
        private IDBConnection $db,
        private WriteService $writer,
        private BusinessClock $clock,
        private ObligationService $obligations,
    ) {}

    /** @return array{terms:list<array<string,mixed>>,holidays:list<array{on:string,name:string}>} */
    public function list(int $spaceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $q = $this->select('lfi_terms', $spaceId);
        $q->orderBy('name', 'ASC')->addOrderBy('id', 'ASC');
        $holidays = [];
        foreach ($this->holidays($spaceId) as $on => $name) {
            $holidays[] = ['on' => (string)$on, 'name' => $name];
        }
        return ['terms' => array_map(self::term(...), $q->executeQuery()->fetchAllAssociative()), 'holidays' => $holidays];
    }

    /** @param array<string,mixed> $definition @return array<string,mixed> */
    public function create(int $spaceId, string $name, array $definition): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'workspace.configure');
        $q = $this->select('lfi_terms', $spaceId, $this->db->getQueryBuilder()->func()->count('*'));
        if ((int)$q->executeQuery()->fetchOne() >= self::MAX_TERMS) {
            throw new DomainException('payment_term_limit');
        }
        $id = $this->write(function () use ($spaceId, $name, $definition): int {
            $this->writer->insert('lfi_terms', ['space_id' => $spaceId, 'version' => 1, 'created_at' => $this->clock->timestamp()]
                + $this->values($name, $definition, true));
            // MySQL and MariaDB forget the number after the commit.
            return (int)$this->db->lastInsertId('*PREFIX*lfi_terms');
        });
        $this->audit($spaceId, 'payment_term.created', $id);
        return self::term($this->row('lfi_terms', $spaceId, $id) ?? throw new DomainException('payment_term_not_found'));
    }

    /** @param array<string,mixed> $definition @return array<string,mixed> */
    public function update(int $spaceId, int $termId, string $name, array $definition, bool $active, int $expectedVersion): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'workspace.configure');
        if ($this->row('lfi_terms', $spaceId, $termId) === null) {
            throw new DomainException('payment_term_not_found');
        }
        $changed = $this->write(fn(): int => $this->change('lfi_terms', ['version' => $expectedVersion + 1] + $this->values($name, $definition, $active),
            ['space_id' => $spaceId, 'id' => $termId, 'version' => $expectedVersion]));
        if ($changed !== 1) {
            throw new DomainException('payment_term_changed');
        }
        $this->audit($spaceId, 'payment_term.updated', $termId);
        return self::term($this->row('lfi_terms', $spaceId, $termId) ?? throw new DomainException('payment_term_not_found'));
    }

    /** Replace the holidays of the workspace. @param list<mixed> $holidays @return array{terms:list<array<string,mixed>>,holidays:list<array{on:string,name:string}>} */
    public function saveHolidays(int $spaceId, array $holidays): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'workspace.configure');
        $rows = [];
        foreach ($holidays as $holiday) {
            $on = is_array($holiday) ? ($holiday['on'] ?? null) : null;
            $name = is_array($holiday) && is_string($holiday['name'] ?? null) ? trim($holiday['name']) : '';
            if (!is_string($on) || self::badDate($on) || isset($rows[$on]) || mb_strlen($name) > 120) {
                throw new DomainException('invalid_holidays');
            }
            $rows[$on] = $name;
        }
        if (count($rows) > self::MAX_HOLIDAYS) {
            throw new DomainException('invalid_holidays');
        }
        ksort($rows);
        // A run of holidays that leaves no business day within reach is a mistake.
        foreach (array_keys($rows) as $on) {
            PaymentTerms::businessDay((string)$on, $rows);
        }
        $this->write(function () use ($spaceId, $rows): void {
            $this->delete('lfi_holidays', ['space_id' => $spaceId]);
            foreach ($rows as $on => $name) {
                $this->writer->insert('lfi_holidays', ['space_id' => $spaceId, 'on_date' => (string)$on, 'name' => $name]);
            }
            $this->audit($spaceId, 'holidays.updated', $spaceId);
        });
        return $this->list($spaceId);
    }

    /** Terms, installments, discount and late charges of one document on one day. @return array<string,mixed> */
    public function document(int $spaceId, int $invoiceId, ?string $on = null): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $on ??= $this->clock->today($spaceId);
        if (self::badDate($on)) {
            throw new DomainException('invalid_date');
        }
        return $this->read($spaceId, $this->invoice($spaceId, $invoiceId), $on);
    }

    /** Give a draft one term, or none; its due date becomes the one of the last installment. @return array<string,mixed> */
    public function apply(int $spaceId, int $invoiceId, ?int $termId, int $expectedVersion): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $invoice = $this->invoice($spaceId, $invoiceId);
        InvoiceDraftRevision::assertEditable($invoice, $expectedVersion);
        $term = $termId === null ? null : $this->row('lfi_terms', $spaceId, $termId);
        if ($termId !== null && ($term === null || !(bool)$term['active'])) {
            throw new DomainException('payment_term_not_found');
        }
        $this->write(function () use ($spaceId, $invoiceId, $term, $expectedVersion): void {
            if ($this->change('lfi_invoices', ['version' => $expectedVersion + 1],
                ['space_id' => $spaceId, 'id' => $invoiceId, 'status' => 'draft', 'version' => $expectedVersion]) !== 1) {
                throw new DomainException('invoice_concurrent_change');
            }
            foreach (['lfi_installments', 'lfi_invoice_terms'] as $table) {
                $this->delete($table, ['space_id' => $spaceId, 'invoice_id' => $invoiceId]);
            }
            if ($term !== null) {
                $this->writer->insert('lfi_invoice_terms', ['space_id' => $spaceId, 'invoice_id' => $invoiceId, 'term_id' => (int)$term['id'],
                    'name' => (string)$term['name'], 'definition' => (string)$term['definition'], 'created_by' => $this->access->uid(),
                    'created_at' => $this->clock->timestamp()]);
                $this->follow($spaceId, $invoiceId);
            }
            $this->auditInvoice($spaceId, $invoiceId, $term === null ? 'invoice.terms_removed' : 'invoice.terms_applied');
        });
        return $this->document($spaceId, $invoiceId);
    }

    /**
     * Recompute the installments of a draft from its own copy of the term, and set its due date. Called by InvoiceService
     * in the transaction that changes the draft; a draft without a term is left alone.
     */
    public function follow(int $spaceId, int $invoiceId): void {
        $copy = $this->copy($spaceId, $invoiceId);
        if ($copy === null) {
            return;
        }
        $invoice = $this->invoice($spaceId, $invoiceId);
        $schedule = PaymentTerms::schedule($copy['definition'], (string)$invoice['issue_on'], (int)$invoice['total_minor'], $this->holidays($spaceId));
        $this->delete('lfi_installments', ['space_id' => $spaceId, 'invoice_id' => $invoiceId]);
        foreach ($schedule as $row) {
            $this->writer->insert('lfi_installments', ['space_id' => $spaceId, 'invoice_id' => $invoiceId, 'position' => $row['position'],
                'due_on' => $row['dueOn'], 'amount_minor' => $row['amountMinor']]);
        }
        $this->change('lfi_invoices', ['due_on' => $schedule[array_key_last($schedule)]['dueOn']],
            ['space_id' => $spaceId, 'id' => $invoiceId, 'status' => 'draft']);
    }

    /** Refuse to issue a document whose installments do not match it. @param array<string,mixed> $invoice the row being issued */
    public function assertSealed(int $spaceId, int $invoiceId, array $invoice): void {
        if ($this->copy($spaceId, $invoiceId) === null) {
            return;
        }
        $rows = $this->installments($spaceId, $invoiceId);
        if ($rows === [] || array_sum(array_column($rows, 'amountMinor')) !== (int)$invoice['total_minor']
            || $rows[array_key_last($rows)]['dueOn'] !== (string)$invoice['due_on']) {
            throw new DomainException('invoice_terms_outdated');
        }
    }

    /**
     * Decide about the late charges accrued up to today or an earlier day: charge them as a separate receivable, or waive
     * them with a reason. The amount must be the one the person saw.
     *
     * @return array<string,mixed>
     */
    public function decide(int $spaceId, int $invoiceId, string $action, string $on, int $expectedMinor, ?string $reason, ?string $dueOn): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.issue');
        $reason = trim($reason ?? '');
        if (!in_array($action, ['charge', 'waive'], true) || mb_strlen($reason) > 500 || self::badDate($on) || ($dueOn !== null && self::badDate($dueOn))) {
            throw new DomainException('invalid_late_charge');
        }
        if ($action === 'waive' && $reason === '') {
            throw new DomainException('reason_required');
        }
        $today = $this->clock->today($spaceId);
        if ($on > $today) {
            throw new DomainException('late_charge_future');
        }
        $invoice = $this->invoice($spaceId, $invoiceId);
        $this->write(function () use ($spaceId, $invoice, $invoiceId, $action, $on, $expectedMinor, $reason, $dueOn, $today): void {
            $late = $this->read($spaceId, $invoice, $on)['late'] ?? throw new DomainException('late_charges_off');
            $amount = $late['pendingFineMinor'] + $late['pendingInterestMinor'];
            if ($amount === 0) {
                throw new DomainException('late_charge_nothing_due');
            }
            if ($amount !== $expectedMinor) {
                throw new DomainException('late_charge_changed');
            }
            $position = count($late['decisions']) + 1;
            $obligation = null;
            if ($action === 'charge') {
                $obligation = (int)$this->obligations->create($spaceId, 'receivable', mb_substr('Encargos por atraso ' . $invoice['number'], 0, 255),
                    'LATE-' . $invoiceId . '-' . $position, $amount, $today, $dueOn ?? $today, (int)$invoice['contact_id'])['id'];
            }
            // Two people deciding at once meet at the unique position: the second one sees the change.
            $this->writer->insert('lfi_late_charges', ['space_id' => $spaceId, 'invoice_id' => $invoiceId, 'position' => $position, 'action' => $action,
                'through_on' => $on, 'fine_minor' => $late['pendingFineMinor'], 'interest_minor' => $late['pendingInterestMinor'],
                'reason' => $reason === '' ? null : $reason, 'obligation_id' => $obligation, 'created_by' => $this->access->uid(),
                'created_at' => $this->clock->timestamp()]);
            $this->auditInvoice($spaceId, $invoiceId, $action === 'charge' ? 'invoice.late_charged' : 'invoice.late_waived', $reason);
        }, 'late_charge_changed');
        return $this->document($spaceId, $invoiceId, $on);
    }

    /** @param array<string,mixed> $invoice @return array<string,mixed> */
    private function read(int $spaceId, array $invoice, string $on): array {
        $id = (int)$invoice['id'];
        $copy = $this->copy($spaceId, $id);
        $out = ['invoiceId' => $id, 'version' => (int)$invoice['version'], 'on' => $on, 'termId' => null, 'name' => null, 'installments' => [],
            'discount' => null, 'late' => null];
        if ($copy === null) {
            return $out;
        }
        $issued = in_array($invoice['status'], ['issued', 'partially_paid', 'paid'], true);
        $installments = $this->installments($spaceId, $id);
        $payments = $issued ? $this->payments($spaceId, $id) : [];
        $left = array_sum(array_column(array_filter($payments, static fn(array $p): bool => $p['on'] <= $on), 'amountMinor'));
        foreach ($installments as &$row) {
            $row['paidMinor'] = min($left, $row['amountMinor']);
            $left -= $row['paidMinor'];
            $row['overdue'] = $issued && $row['paidMinor'] < $row['amountMinor'] && $row['dueOn'] < $on;
        }
        unset($row);
        $term = $copy['definition'];
        $late = null;
        if ($term['late'] !== null && $invoice['kind'] === 'invoice') {
            $accrued = $issued ? LateCharges::accrued($installments, $payments, $term['late'], $on) : ['fineMinor' => 0, 'interestMinor' => 0, 'installments' => []];
            $decisions = $this->decisions($spaceId, $id);
            $late = $term['late'] + $accrued + [
                'pendingFineMinor' => max(0, $accrued['fineMinor'] - array_sum(array_column($decisions, 'fineMinor'))),
                'pendingInterestMinor' => max(0, $accrued['interestMinor'] - array_sum(array_column($decisions, 'interestMinor'))),
                'decisions' => $decisions];
        }
        return ['termId' => $copy['termId'], 'name' => $copy['name'], 'installments' => $installments,
            'discount' => PaymentTerms::discount($term, (string)$invoice['issue_on'], (int)$invoice['total_minor']), 'late' => $late] + $out;
    }

    /** @return ?array{termId:int,name:string,definition:array<string,mixed>} */
    private function copy(int $spaceId, int $invoiceId): ?array {
        $q = $this->select('lfi_invoice_terms', $spaceId);
        $q->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : ['termId' => (int)$row['term_id'], 'name' => (string)$row['name'],
            'definition' => PaymentTerms::normalize(json_decode((string)$row['definition'], true, 8, JSON_THROW_ON_ERROR))];
    }

    /** @return list<array{position:int,dueOn:string,amountMinor:int}> */
    private function installments(int $spaceId, int $invoiceId): array {
        $q = $this->select('lfi_installments', $spaceId);
        $q->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))->orderBy('position', 'ASC');
        return array_map(static fn(array $r): array => ['position' => (int)$r['position'], 'dueOn' => (string)$r['due_on'],
            'amountMinor' => (int)$r['amount_minor']], $q->executeQuery()->fetchAllAssociative());
    }

    /** @return list<array<string,mixed>> */
    private function decisions(int $spaceId, int $invoiceId): array {
        $q = $this->select('lfi_late_charges', $spaceId);
        $q->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))->orderBy('position', 'ASC');
        return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'action' => (string)$r['action'], 'throughOn' => (string)$r['through_on'],
            'fineMinor' => (int)$r['fine_minor'], 'interestMinor' => (int)$r['interest_minor'], 'reason' => $r['reason'],
            'obligationId' => $r['obligation_id'] === null ? null : (int)$r['obligation_id'], 'actorUid' => (string)$r['created_by'],
            'createdAt' => (int)$r['created_at']], $q->executeQuery()->fetchAllAssociative());
    }

    /** Payments of the document by their own dates. @return list<array{on:string,amountMinor:int}> */
    private function payments(int $spaceId, int $invoiceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('s.paid_on', 's.amount_minor')->from('lfob_settlements', 's')
            ->innerJoin('s', 'lf_invoice_obligation_links', 'l', $q->expr()->andX($q->expr()->eq('l.obligation_id', 's.obligation_id'),
                $q->expr()->eq('l.space_id', 's.space_id')))
            ->where($q->expr()->eq('s.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('l.invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('s.paid_on', 'ASC')->addOrderBy('s.id', 'ASC');
        return array_map(static fn(array $r): array => ['on' => (string)$r['paid_on'], 'amountMinor' => (int)$r['amount_minor']],
            $q->executeQuery()->fetchAllAssociative());
    }

    /** @return array<string,string> name by date */
    private function holidays(int $spaceId): array {
        $q = $this->select('lfi_holidays', $spaceId);
        $q->orderBy('on_date', 'ASC');
        return array_column($q->executeQuery()->fetchAllAssociative(), 'name', 'on_date');
    }

    /** @return array<string,mixed> */
    private function invoice(int $spaceId, int $invoiceId): array {
        return $this->row('lfi_invoices', $spaceId, $invoiceId) ?? throw new DomainException('invoice_not_found');
    }

    /** @return ?array<string,mixed> */
    private function row(string $table, int $spaceId, int $id): ?array {
        $q = $this->select($table, $spaceId);
        $q->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    private function select(string $table, int $spaceId, mixed $columns = '*'): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->select($columns)->from($table)->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q;
    }

    /** @param array<string,scalar> $values @param array<string,scalar> $where */
    private function change(string $table, array $values, array $where): int {
        $q = $this->db->getQueryBuilder();
        $q->update($table);
        foreach ($values as $name => $value) {
            $q->set($name, $q->createNamedParameter($value, self::type($value)));
        }
        foreach ($where as $name => $value) {
            $q->andWhere($q->expr()->eq($name, $q->createNamedParameter($value, self::type($value))));
        }
        return $q->executeStatement();
    }

    /** @param array<string,int> $where */
    private function delete(string $table, array $where): void {
        $q = $this->db->getQueryBuilder();
        $q->delete($table);
        foreach ($where as $name => $value) {
            $q->andWhere($q->expr()->eq($name, $q->createNamedParameter($value, IQueryBuilder::PARAM_INT)));
        }
        $q->executeStatement();
    }

    private static function type(mixed $value): int|string {
        return is_bool($value) ? IQueryBuilder::PARAM_BOOL : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
    }

    private function write(callable $work, string $conflict = 'payment_term_name_conflict'): mixed {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if (($e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION)
                || $e->getMessage() === 'reference_conflict') {
                throw new DomainException($conflict, previous: $e);
            }
            throw $e;
        }
    }

    /** @param array<string,mixed> $definition @return array<string,scalar> */
    private function values(string $name, array $definition, bool $active): array {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80 || preg_match('/\p{Cc}/u', $name) !== 0) {
            throw new DomainException('invalid_payment_term_name');
        }
        return ['name' => $name, 'definition' => json_encode(PaymentTerms::normalize($definition), JSON_THROW_ON_ERROR), 'active' => $active,
            'updated_by' => $this->access->uid(), 'updated_at' => $this->clock->timestamp()];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function term(array $row): array {
        return ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'active' => (bool)$row['active'], 'version' => (int)$row['version']]
            + PaymentTerms::normalize(json_decode((string)$row['definition'], true, 8, JSON_THROW_ON_ERROR));
    }

    private function audit(int $spaceId, string $action, int $id): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => 'payment_term', 'entity_id' => $id, 'occurred_at' => $this->clock->timestamp()]);
    }

    private function auditInvoice(int $spaceId, int $invoiceId, string $action, string $reason = ''): void {
        $this->writer->insert('lfi_audit', ['space_id' => $spaceId, 'invoice_id' => $invoiceId, 'action' => $action, 'actor_uid' => $this->access->uid(),
            'occurred_at' => $this->clock->timestamp(), 'reason' => $reason === '' ? null : $reason]);
    }

    private static function badDate(string $date): bool {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed === false || $parsed->format('Y-m-d') !== $date;
    }
}
