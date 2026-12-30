<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Optional credit limit of a customer. Without a limit nothing is checked. The limit, and whether it was exceeded, are shown
 * only to who manages contacts: telling others that a value is too high would let them find the limit by trying.
 */
final class CreditLimitService {
    private const MODULE = 'librefinance_invoicing';
    private const MAX_LIMIT = 100_000_000_000_000;

    public function __construct(
        private FinanceApi $finance,
        private AccessService $access,
        private IDBConnection $db,
        private WriteService $writer,
        private BusinessClock $clock,
    ) {}

    /** What the customer owes now; with a draft invoice of theirs, also what they would owe after it. @return array<string,mixed> */
    public function status(int $spaceId, int $contactId, int $invoiceId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $this->contact($spaceId, $contactId);
        $currency = $this->finance->currency($spaceId, self::MODULE);
        $open = $this->open($spaceId, $contactId, $currency);
        $draft = 0;
        if ($invoiceId > 0) {
            $invoice = $this->invoice($spaceId, $invoiceId, $contactId);
            $draft = $invoice['status'] === 'draft' ? (int)$invoice['total_minor'] : 0;
        }
        $result = ['contactId' => $contactId, 'currency' => $currency] + $open + ['draftMinor' => $draft, 'exposureMinor' => $open['openMinor'] + $draft,
            'visible' => false, 'limit' => null, 'exceeded' => null, 'approvals' => []];
        if (!$this->manages($spaceId)) {
            return $result;
        }
        $limit = $this->limit($spaceId, $contactId);
        return ['visible' => true, 'limit' => $limit, 'exceeded' => $limit !== null && CreditPolicy::exceeded($result['exposureMinor'], $limit['limitMinor']),
            'approvals' => $invoiceId > 0 ? $this->approvals($spaceId, $invoiceId) : []] + $result;
    }

    /** Set or, with null, remove the limit of a customer. @return array<string,mixed> */
    public function save(int $spaceId, int $contactId, ?int $limitMinor, string $mode): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'contacts.manage');
        $this->contact($spaceId, $contactId);
        if (!in_array($mode, CreditPolicy::MODES, true) || ($limitMinor !== null && ($limitMinor < 0 || $limitMinor > self::MAX_LIMIT))) {
            throw new DomainException('invalid_credit_limit');
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->delete('lfi_credit_limits')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))->executeStatement();
            if ($limitMinor !== null) {
                $this->writer->insert('lfi_credit_limits', ['space_id' => $spaceId, 'contact_id' => $contactId, 'limit_minor' => $limitMinor, 'mode' => $mode,
                    'checks' => 0, 'updated_by' => $this->access->uid(), 'updated_at' => $this->clock->timestamp()]);
            }
            $this->audit($spaceId, $limitMinor === null ? 'credit_limit.removed' : 'credit_limit.saved', 'contact', $contactId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->status($spaceId, $contactId);
    }

    /** Accept a draft sale above the limit, for what the approver saw. @return array<string,mixed> */
    public function approve(int $spaceId, int $contactId, int $invoiceId, int $exposureMinor, string $reason): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'contacts.manage');
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new DomainException('reason_required');
        }
        $status = $this->status($spaceId, $contactId, $invoiceId);
        if ($this->invoice($spaceId, $invoiceId, $contactId)['status'] !== 'draft') {
            throw new DomainException('invoice_not_draft');
        }
        if ($status['exceeded'] !== true) {
            throw new DomainException('credit_not_exceeded');
        }
        if ($status['exposureMinor'] !== $exposureMinor) {
            throw new DomainException('credit_exposure_changed');
        }
        $this->db->beginTransaction();
        try {
            $this->writer->insert('lfi_credit_approvals', ['space_id' => $spaceId, 'invoice_id' => $invoiceId, 'exposure_minor' => $exposureMinor,
                'limit_minor' => $status['limit']['limitMinor'], 'reason' => $reason, 'approved_by' => $this->access->uid(), 'approved_at' => $this->clock->timestamp()]);
            $this->audit($spaceId, 'credit_limit.exception_approved', 'invoice', $invoiceId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->status($spaceId, $contactId, $invoiceId);
    }

    /**
     * The last check of a sale, inside the transaction that issues it. InvoiceService has already checked access.
     *
     * @param array<string,mixed> $invoice stored row
     */
    public function assertWithinLimit(int $spaceId, array $invoice): void {
        if ($invoice['kind'] !== 'invoice') {
            return;
        }
        // Writing the row makes two sales to the same customer wait for each other, so both cannot use the same room.
        $contactId = (int)$invoice['contact_id'];
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_credit_limits')->set('checks', $q->createFunction($q->getColumnName('checks') . ' + 1'))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() === 0) {
            return;
        }
        $limit = $this->limit($spaceId, $contactId);
        $exposure = $this->open($spaceId, $contactId, (string)$invoice['currency'])['openMinor'] + (int)$invoice['total_minor'];
        if (!CreditPolicy::allows($exposure, $limit['limitMinor'], $limit['mode'], array_column($this->approvals($spaceId, (int)$invoice['id']), 'exposureMinor'))) {
            throw new DomainException('credit_limit_exceeded');
        }
        if (CreditPolicy::exceeded($exposure, $limit['limitMinor'])) {
            $this->audit($spaceId, 'credit_limit.exceeded', 'invoice', (int)$invoice['id']);
        }
    }

    private function manages(int $spaceId): bool {
        try {
            $this->finance->requireModuleCapability($spaceId, self::MODULE, 'contacts.manage');
            return true;
        } catch (DomainException $e) {
            if ($e->getMessage() === 'permission_denied') {
                return false;
            }
            throw $e;
        }
    }

    /** @return ?array{limitMinor:int,mode:string} */
    private function limit(int $spaceId, int $contactId): ?array {
        $q = $this->query('lfi_credit_limits', 'l', $spaceId);
        // Merged contacts may leave two limits; the lower one is the careful choice.
        $q->select('l.limit_minor', 'l.mode')->andWhere($q->expr()->eq('l.contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->orderBy('l.limit_minor', 'ASC')->addOrderBy('l.mode', 'ASC')->setMaxResults(1);
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : ['limitMinor' => (int)$row['limit_minor'], 'mode' => (string)$row['mode']];
    }

    /** @return array{openMinor:int,overdueMinor:int} */
    private function open(int $spaceId, int $contactId, string $currency): array {
        $sum = function (bool $overdue) use ($spaceId, $contactId, $currency): int {
            $q = $this->query('lfob_obligations', 'o', $spaceId);
            $q->selectAlias($q->func()->sum('o.amount_minor'), 'amount')->selectAlias($q->func()->sum('o.paid_minor'), 'paid')
                ->andWhere($q->expr()->eq('o.contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('o.kind', $q->createNamedParameter('receivable')))
                ->andWhere($q->expr()->eq('o.currency', $q->createNamedParameter($currency)))
                ->andWhere($q->expr()->in('o.status', $q->createNamedParameter(['open', 'partial'], IQueryBuilder::PARAM_STR_ARRAY)));
            if ($overdue) {
                $q->andWhere($q->expr()->lt('o.due_on', $q->createNamedParameter($this->clock->today($spaceId))));
            }
            $row = $q->executeQuery()->fetchAssociative();
            return (int)$row['amount'] - (int)$row['paid'];
        };
        return ['openMinor' => $sum(false), 'overdueMinor' => $sum(true)];
    }

    /** @return list<array{exposureMinor:int,limitMinor:int,reason:string,approvedBy:string,approvedAt:int}> */
    private function approvals(int $spaceId, int $invoiceId): array {
        $q = $this->query('lfi_credit_approvals', 'a', $spaceId);
        $q->select('a.*')->andWhere($q->expr()->eq('a.invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))->orderBy('a.id', 'ASC');
        return array_map(static fn(array $r): array => ['exposureMinor' => (int)$r['exposure_minor'], 'limitMinor' => (int)$r['limit_minor'], 'reason' => (string)$r['reason'],
            'approvedBy' => (string)$r['approved_by'], 'approvedAt' => (int)$r['approved_at']], $q->executeQuery()->fetchAllAssociative());
    }

    /** @return array<string,mixed> */
    private function invoice(int $spaceId, int $invoiceId, int $contactId): array {
        $q = $this->query('lfi_invoices', 'i', $spaceId);
        $q->select('i.status', 'i.total_minor')->andWhere($q->expr()->eq('i.id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('i.contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('i.kind', $q->createNamedParameter('invoice')));
        return $q->executeQuery()->fetchAssociative() ?: throw new DomainException('invoice_not_found');
    }

    private function contact(int $spaceId, int $contactId): void {
        $q = $this->query('lf_contacts', 'c', $spaceId);
        $q->select('c.id')->andWhere($q->expr()->eq('c.id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException('contact_not_found');
        }
    }

    private function query(string $table, string $alias, int $spaceId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->from($table, $alias)->where($q->expr()->eq($alias . '.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q;
    }

    private function audit(int $spaceId, string $action, string $entity, int $id): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => $entity, 'entity_id' => $id, 'occurred_at' => $this->clock->timestamp()]);
    }
}
