<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccrualPlan;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Accrual basis of sales invoices and bills. From the workspace's start date on, issuing a document
 * recognizes its revenue or expense against a receivable or payable account, and its payments clear
 * that account. A workspace without settings keeps recognizing both at the payment.
 *
 * sync() brings the ledger to the state of one document and may be repeated at any time. It never
 * stops the commercial operation: what cannot be posted (no category, closed period, a user who may
 * not post) is recorded as pending with its reason, for someone who can to post later.
 *
 * Documents issued before the start date stay on the cash basis, unless the settings name an equity account
 * for opening balances: then what was still open the day before the start enters the receivable or payable
 * against that account, because its revenue or expense belongs to years closed elsewhere.
 *
 * lf_accrual_payments keeps, per payment journal, the revenue or expense it realizes: the payment
 * itself only clears the receivable, so cash basis reports read it from there.
 */
final class AccrualPostingService {
    private const MODULE = 'librefinance_invoicing';
    private const PAGE = 100;
    private const ACCOUNTS = ['receivableAccountId' => 'receivable_account_id', 'payableAccountId' => 'payable_account_id',
        'salesTaxAccountId' => 'sales_tax_account_id', 'withheldAssetAccountId' => 'withheld_asset_account_id',
        'withheldDebtAccountId' => 'withheld_debt_account_id', 'openingAccountId' => 'opening_account_id'];
    private const CLASSES = ['receivableAccountId' => 'asset', 'payableAccountId' => 'liability',
        'salesTaxAccountId' => 'liability', 'withheldAssetAccountId' => 'asset', 'withheldDebtAccountId' => 'liability',
        'openingAccountId' => 'equity'];
    private const REQUIRED = ['receivableAccountId', 'payableAccountId'];

    public function __construct(
        private IDBConnection $db,
        private AccessService $access,
        private LedgerService $ledger,
        private CategoryService $categories,
        private JournalClaimService $claims,
        private FiscalPeriodService $periods,
        private WriteService $writer,
        private BusinessClock $clock,
    ) {}

    /** @return array{enabled:bool,startOn:?string,receivableAccountId:?int,payableAccountId:?int,salesTaxAccountId:?int,withheldAssetAccountId:?int,withheldDebtAccountId:?int,openingAccountId:?int,version:int,pending:int} */
    public function settings(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        $row = $this->settingsRow($spaceId);
        $result = ['enabled' => $row !== null, 'startOn' => $row === null ? null : (string)$row['start_on']];
        foreach (self::ACCOUNTS as $field => $column) {
            $result[$field] = ($row[$column] ?? null) === null ? null : (int)$row[$column];
        }
        return $result + ['version' => $row === null ? 0 : (int)$row['version'],
            'pending' => $row === null ? 0 : $this->pendingCount($spaceId, $row)];
    }

    /**
     * @param array<string,?int> $accounts by the names of ACCOUNTS
     * @return array<string,mixed> the stored settings
     */
    public function saveSettings(int $spaceId, string $startOn, array $accounts, int $expectedVersion): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $startOn);
        if ($date === false || $date->format('Y-m-d') !== $startOn) {
            throw new DomainException('invalid_date');
        }
        $this->db->beginTransaction();
        try {
            $values = [];
            foreach (self::ACCOUNTS as $field => $column) {
                $id = $accounts[$field] ?? null;
                if ($id === null) {
                    if (in_array($field, self::REQUIRED, true)) {
                        throw new DomainException('accrual_account_required');
                    }
                } elseif (!$this->usable($spaceId, $id, self::CLASSES[$field])) {
                    throw new DomainException('accrual_account_incompatible');
                }
                $values[$column] = $id;
            }
            $row = $this->settingsRow($spaceId);
            if (($row === null ? 0 : (int)$row['version']) !== $expectedVersion) {
                throw new DomainException('concurrent_change');
            }
            if ($row !== null && (string)$row['start_on'] !== $startOn && $this->hasPosted($spaceId)) {
                // Documents between the two dates would be recognized twice or never.
                throw new DomainException('accrual_start_in_use');
            }
            $values += ['start_on' => $startOn, 'version' => $expectedVersion + 1,
                'updated_by' => $this->access->uid(), 'updated_at' => time()];
            if ($row === null) {
                $this->writer->insert('lf_accrual_settings', ['space_id' => $spaceId] + $values);
            } else {
                $q = $this->db->getQueryBuilder();
                $q->update('lf_accrual_settings')
                    ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('version', $q->createNamedParameter($expectedVersion, IQueryBuilder::PARAM_INT)));
                foreach ($values as $column => $value) {
                    $q->set($column, $q->createNamedParameter($value));
                }
                if ($q->executeStatement() !== 1) {
                    throw new DomainException('concurrent_change');
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION
                ? new DomainException('concurrent_change', previous: $e) : $e;
        }
        return $this->settings($spaceId);
    }

    /**
     * Go back to recognizing at the payment. Only while nothing was posted.
     *
     * @return array<string,mixed>
     */
    public function removeSettings(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $this->db->beginTransaction();
        try {
            if ($this->hasPosted($spaceId)) {
                throw new DomainException('accrual_start_in_use');
            }
            foreach (['lf_accrual_settings', 'lf_accruals'] as $table) {
                $q = $this->db->getQueryBuilder();
                $q->delete($table)
                    ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->settings($spaceId);
    }

    /**
     * Documents that the ledger does not reflect yet, the oldest first.
     *
     * @return array{items:list<array<string,mixed>>,nextAfterId:?int}
     */
    public function pending(int $spaceId, int $afterId = 0): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        $this->access->requireFinancialCapability($spaceId, 'invoice.read');
        $settings = $this->settingsRow($spaceId);
        if ($settings === null) {
            return ['items' => [], 'nextAfterId' => null];
        }
        $q = $this->pendingQuery($spaceId, $settings);
        $q->select('i.id', 'i.number', 'i.kind', 'i.status', 'i.issue_on', 'i.total_minor', 'i.currency', 'i.category_id',
            'x.reason')->selectAlias('c.name', 'contact_name')
            ->leftJoin('i', 'lf_contacts', 'c', 'c.id = i.contact_id AND c.space_id = i.space_id')
            ->andWhere($q->expr()->gt('i.id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('i.id', 'ASC')->setMaxResults(self::PAGE + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE;
        $items = array_map(static fn(array $r): array => ['invoiceId' => (int)$r['id'], 'number' => (string)$r['number'],
            'kind' => (string)$r['kind'], 'status' => (string)$r['status'], 'issueOn' => (string)$r['issue_on'],
            'totalMinor' => (int)$r['total_minor'], 'currency' => (string)$r['currency'],
            'contactName' => $r['contact_name'] === null ? null : (string)$r['contact_name'],
            'categoryId' => $r['category_id'] === null ? null : (int)$r['category_id'],
            'reason' => $r['reason'] === null ? 'not_posted' : (string)$r['reason']], array_slice($rows, 0, self::PAGE));
        return ['items' => $items, 'nextAfterId' => $more ? end($items)['invoiceId'] : null];
    }

    /**
     * Pending documents that belong to the books up to a date: issued by then or, for an opening
     * balance, entering them the day before the accrual start. The caller authorizes the actor.
     *
     * @return array{count:int,items:list<array{invoiceId:int,number:string,issueOn:string,reason:string}>}
     */
    public function pendingThrough(int $spaceId, string $endsOn, int $limit): array {
        $settings = $this->settingsRow($spaceId);
        if ($settings === null) {
            return ['count' => 0, 'items' => []];
        }
        $start = (string)$settings['start_on'];
        $openingOn = (new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
        $query = function () use ($spaceId, $settings, $endsOn, $start, $openingOn): IQueryBuilder {
            $q = $this->pendingQuery($spaceId, $settings);
            $q->andWhere($q->expr()->lte('i.issue_on', $q->createNamedParameter($endsOn)));
            if ($endsOn < $openingOn) {
                $q->andWhere($q->expr()->gte('i.issue_on', $q->createNamedParameter($start)));
            }
            return $q;
        };
        $q = $query();
        $q->select($q->func()->count('i.id'));
        $count = (int)$q->executeQuery()->fetchOne();
        if ($count === 0) {
            return ['count' => 0, 'items' => []];
        }
        $q = $query();
        $q->select('i.id', 'i.number', 'i.issue_on', 'x.reason')->orderBy('i.id', 'ASC')->setMaxResults($limit);
        return ['count' => $count, 'items' => array_map(static fn(array $r): array => ['invoiceId' => (int)$r['id'],
            'number' => (string)$r['number'], 'issueOn' => (string)$r['issue_on'],
            'reason' => $r['reason'] === null ? 'not_posted' : (string)$r['reason']], $q->executeQuery()->fetchAllAssociative())];
    }

    /**
     * Post what is pending, one page per call.
     *
     * @return array{posted:int,failed:list<array{invoiceId:int,reason:string}>,nextAfterId:?int}
     */
    public function postPending(int $spaceId, int $afterId = 0): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $page = $this->pending($spaceId, $afterId);
        $posted = 0;
        $failed = [];
        foreach ($page['items'] as $item) {
            $reason = $this->sync($spaceId, $item['invoiceId']);
            if ($reason === null) {
                ++$posted;
            } else {
                $failed[] = ['invoiceId' => $item['invoiceId'], 'reason' => $reason];
            }
        }
        return ['posted' => $posted, 'failed' => $failed, 'nextAfterId' => $page['nextAfterId']];
    }

    /** @return array{journalId:?int,reason:?string,opening:bool}|null null when the document is outside accrual posting */
    public function stateOf(int $spaceId, int $invoiceId): ?array {
        $row = $this->row($spaceId, $invoiceId);
        return $row === null ? null : ['journalId' => $row['journal_id'], 'reason' => $row['reason'],
            'opening' => $this->isOpening($this->invoice($spaceId, $invoiceId), $this->settingsRow($spaceId))];
    }

    /** The receivable or payable account that payments of this document clear; null without an accrual. */
    public function controlAccount(int $spaceId, int $invoiceId): ?int {
        $row = $this->row($spaceId, $invoiceId);
        return $row === null || $row['journal_id'] === null ? null : $row['control_account_id'];
    }

    /**
     * Bring the ledger to the state of one document. Returns why it could not, or null.
     *
     * Inside a caller's transaction a refused posting would undo the caller's work, so what can be known
     * in advance is checked first and only an unforeseen failure reaches the caller.
     */
    public function sync(int $spaceId, int $invoiceId): ?string {
        $settings = $this->settingsRow($spaceId);
        if ($settings === null) {
            return null;
        }
        $nested = $this->db->inTransaction();
        try {
            $plan = $this->plan($spaceId, $invoiceId, $settings);
            if ($plan === null) {
                return null;
            }
        } catch (DomainException $e) {
            return $this->markPending($spaceId, $invoiceId, $e->getMessage());
        }
        $this->db->beginTransaction();
        try {
            $this->apply($spaceId, $invoiceId, $plan);
            $this->db->commit();
            return null;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($nested) {
                throw $e;
            }
            if ($e instanceof DomainException) {
                return $this->markPending($spaceId, $invoiceId, $e->getMessage());
            }
            if ($e instanceof DbException) {
                return $this->markPending($spaceId, $invoiceId, 'account_reference_busy');
            }
            throw $e;
        }
    }

    /**
     * A payment was linked to the document, in the caller's transaction. When its journal posted the money
     * to a result account (recorded before the document was linked), a transfer moves it to the receivable
     * or payable, because the document already recognized that revenue or expense.
     */
    public function paymentLinked(int $spaceId, int $invoiceId, int $journalId, int $amountMinor): void {
        $row = $this->row($spaceId, $invoiceId);
        if ($row === null || $row['journal_id'] === null) {
            return;
        }
        $this->clear($spaceId, $invoiceId, $row, $journalId, $amountMinor);
    }

    /** A payment was reversed, in the caller's transaction. */
    public function paymentReversed(int $spaceId, int $invoiceId, int $journalId, int $reversalJournalId, int $amountMinor): void {
        $q = $this->db->getQueryBuilder();
        $q->select('transfer_journal_id', 'result_account_id', 'category_id', 'realized_minor')->from('lf_accrual_payments')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $payment = $q->executeQuery()->fetchAssociative();
        if ($payment === false) {
            // Received before the document entered the opening balance: it is open again for that amount.
            $row = $this->row($spaceId, $invoiceId);
            if ($row !== null && $row['journal_id'] !== null) {
                $this->clear($spaceId, $invoiceId, $row, $reversalJournalId, -$amountMinor);
            }
            return;
        }
        $transfer = $payment['transfer_journal_id'] === null ? null
            : (int)$this->ledger->reverse($spaceId, (int)$payment['transfer_journal_id'], [self::MODULE])['id'];
        $this->writer->insert('lf_accrual_payments', ['space_id' => $spaceId, 'invoice_id' => $invoiceId,
            'journal_id' => $reversalJournalId, 'transfer_journal_id' => $transfer,
            'result_account_id' => (int)$payment['result_account_id'],
            'category_id' => $payment['category_id'] === null ? null : (int)$payment['category_id'],
            'realized_minor' => -(int)$payment['realized_minor']]);
    }

    /**
     * A movement was unlinked from the document and stays in the ledger, in the caller's transaction. The
     * transfer that moved it to the receivable or payable is reversed, so the movement is again the revenue or
     * expense it was recorded as. Money posted straight to the receivable or payable has nothing to go back to.
     */
    public function paymentUnlinked(int $spaceId, int $invoiceId, int $journalId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'transfer_journal_id')->from('lf_accrual_payments')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $payment = $q->executeQuery()->fetchAssociative();
        if ($payment === false) {
            if (($this->row($spaceId, $invoiceId)['journal_id'] ?? null) !== null) {
                throw new DomainException('payment_unlink_unavailable');
            }
            return;
        }
        if ($payment['transfer_journal_id'] === null) {
            throw new DomainException('payment_unlink_unavailable');
        }
        $this->ledger->reverse($spaceId, (int)$payment['transfer_journal_id'], [self::MODULE]);
        $d = $this->db->getQueryBuilder();
        $d->delete('lf_accrual_payments')
            ->where($d->expr()->eq('id', $d->createNamedParameter((int)$payment['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($d->expr()->eq('space_id', $d->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    /**
     * Refuse a credit on a document that still waits for its posting: recognized later, it would not know
     * what the credit had already settled.
     */
    public function requireNotWaiting(int $spaceId, int $invoiceId): void {
        $settings = $this->settingsRow($spaceId);
        if ($settings === null || $this->controlAccount($spaceId, $invoiceId) !== null) {
            return;
        }
        try {
            $waiting = $this->plan($spaceId, $invoiceId, $settings) !== null;
        } catch (DomainException $e) {
            throw new DomainException('accrual_not_posted', previous: $e);
        }
        if ($waiting) {
            throw new DomainException('accrual_not_posted');
        }
    }

    /**
     * Undo the revenue or expense that a credit note takes back, in the caller's transaction: the exact
     * inverse of the document's own legs, for the credited part. What is credited stays in the receivable or
     * payable until it settles a document or is refunded.
     *
     * Null when the document is on the cash basis: nothing of it was posted, so there is nothing to undo.
     *
     * @param array{subtotal_minor:int,tax_minor:int,withheld_minor:int,total_minor:int} $credited
     * @return array{journalId:int,controlAccountId:int}|null
     */
    public function creditIssued(int $spaceId, int $invoiceId, int $creditId, array $credited, string $date, string $memo): ?array {
        $row = $this->row($spaceId, $invoiceId);
        if ($row === null || $row['journal_id'] === null) {
            return null;
        }
        $settings = $this->settingsRow($spaceId) ?? throw new DomainException('accrual_not_posted');
        $invoice = $this->invoice($spaceId, $invoiceId) ?? throw new DomainException('invoice_not_found');
        $opening = $this->isOpening($invoice, $settings);
        $openingId = self::id($settings['opening_account_id']);
        if ($opening && $openingId === null) {
            throw new DomainException('accrual_not_posted');
        }
        // An older document entered with its total only: its revenue, expense and taxes are not in these books.
        $signed = $invoice['kind'] === 'invoice' ? $credited['total_minor'] : -$credited['total_minor'];
        $legs = $opening ? [AccrualPlan::leg((int)$openingId, $signed), AccrualPlan::leg($row['control_account_id'], -$signed)]
            : array_map(static fn(array $leg): array => AccrualPlan::leg($leg['accountId'], -$leg['functionalMinor']),
            AccrualPlan::legs($credited + ['kind' => $invoice['kind']], $row['result_account_id'], [
                // The account the document was posted to, even if the settings name another one now.
                'receivable' => $row['control_account_id'], 'payable' => $row['control_account_id'],
                'salesTax' => self::id($settings['sales_tax_account_id']),
                'withheldAsset' => self::id($settings['withheld_asset_account_id']),
                'withheldDebt' => self::id($settings['withheld_debt_account_id'])]));
        $result = AccrualPlan::result($credited + ['kind' => $invoice['kind']]);
        $journal = $this->ledger->postJournal($spaceId, $date, $memo, 'credit:' . $creditId . ':issue', $legs,
            $opening || $result === 0 ? null : $row['category_id']);
        if (($journal['replayed'] ?? false) === true) {
            throw new DomainException('idempotency_conflict');
        }
        return ['journalId' => (int)$journal['id'], 'controlAccountId' => $row['control_account_id']];
    }

    /**
     * Money of a credit note went back, in the caller's transaction: on the cash basis that part of the
     * document's revenue or expense is undone on the day of the refund.
     */
    public function creditRefunded(int $spaceId, int $invoiceId, int $journalId, int $resultMinor): void {
        $row = $this->row($spaceId, $invoiceId);
        if ($row === null || $row['journal_id'] === null || $resultMinor === 0) {
            return;
        }
        $kind = ($this->invoice($spaceId, $invoiceId) ?? throw new DomainException('invoice_not_found'))['kind'];
        $this->writer->insert('lf_accrual_payments', ['space_id' => $spaceId, 'invoice_id' => $invoiceId,
            'journal_id' => $journalId, 'transfer_journal_id' => null, 'result_account_id' => $row['result_account_id'],
            'category_id' => $row['category_id'], 'realized_minor' => $kind === 'invoice' ? $resultMinor : -$resultMinor]);
    }

    /**
     * An advance settled a document, in the caller's transaction. Its money was not revenue or expense when it
     * moved, so on the cash basis it becomes that on the day it is applied.
     */
    public function advanceApplied(int $spaceId, int $invoiceId, int $journalId, int $amountMinor, int $accountId): void {
        $row = $this->row($spaceId, $invoiceId);
        $invoice = $this->invoice($spaceId, $invoiceId) ?? throw new DomainException('invoice_not_found');
        $accrued = $row !== null && $row['journal_id'] !== null;
        $this->writer->insert('lf_accrual_payments', ['space_id' => $spaceId, 'invoice_id' => $invoiceId,
            'journal_id' => $journalId, 'transfer_journal_id' => null,
            'result_account_id' => $accrued ? $row['result_account_id'] : $accountId,
            'category_id' => $accrued ? $row['category_id'] : self::id($invoice['category_id']),
            'realized_minor' => $accrued ? $this->realized($spaceId, $invoiceId, $row['result_minor'], $invoice, $amountMinor)
                : ($invoice['kind'] === 'invoice' ? -$amountMinor : $amountMinor)]);
    }

    /** @return array{0:int,1:int} what advances in force settled of a document and what it realized */
    private function advances(int $spaceId, int $invoiceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('u.amount_minor', 'p.realized_minor')->from('lfi_credit_uses', 'u')
            ->innerJoin('u', 'lf_accrual_payments', 'p', 'p.journal_id = u.journal_id AND p.space_id = u.space_id')
            ->where($q->expr()->eq('u.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('u.invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('u.kind', $q->createNamedParameter('application')))
            ->andWhere($q->expr()->isNull('u.reversed_at'));
        $rows = $q->executeQuery()->fetchAllAssociative();
        return [array_sum(array_map('intval', array_column($rows, 'amount_minor'))),
            array_sum(array_map(static fn(array $r): int => abs((int)$r['realized_minor']), $rows))];
    }

    /** A refund or the use of an advance was reversed, in the caller's transaction. */
    public function creditUseReversed(int $spaceId, int $journalId, int $reversalJournalId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('invoice_id', 'result_account_id', 'category_id', 'realized_minor')->from('lf_accrual_payments')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $refund = $q->executeQuery()->fetchAssociative();
        if ($refund !== false) {
            $this->writer->insert('lf_accrual_payments', ['space_id' => $spaceId, 'invoice_id' => (int)$refund['invoice_id'],
                'journal_id' => $reversalJournalId, 'transfer_journal_id' => null,
                'result_account_id' => (int)$refund['result_account_id'], 'category_id' => self::id($refund['category_id']),
                'realized_minor' => -(int)$refund['realized_minor']]);
        }
    }

    /** Whether a credit note in force undid part of this document in the ledger. */
    public function hasPostedCredit(int $spaceId, int $invoiceId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lfi_credits')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('issued')))
            ->andWhere($q->expr()->isNotNull('journal_id'))->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** Credit that settled this document without money, up to a day (exclusive) or since it (inclusive). */
    private function creditApplied(int $spaceId, int $invoiceId, string $day, bool $before): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->createFunction('COALESCE(SUM(amount_minor), 0)'))->from('lfi_credit_uses')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter('application')))
            ->andWhere($q->expr()->isNull('reversed_at'))
            ->andWhere($before ? $q->expr()->lt('used_on', $q->createNamedParameter($day))
                : $q->expr()->gte('used_on', $q->createNamedParameter($day)));
        return (int)$q->executeQuery()->fetchOne();
    }

    /** How many times this movement was already unlinked from the document: each link posts under its own key. */
    private function unlinkedBefore(int $spaceId, int $invoiceId, int $journalId): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->count('id'))->from('lfi_allocation_reversals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    }

    /**
     * What is missing in the ledger for this document; null when nothing is. Throws the pending reason.
     *
     * @param array<string,mixed> $settings
     * @return ?array<string,mixed>
     */
    private function plan(int $spaceId, int $invoiceId, array $settings): ?array {
        $invoice = $this->invoice($spaceId, $invoiceId);
        if ($invoice === null) {
            return null;
        }
        $row = $this->row($spaceId, $invoiceId);
        $posted = $row !== null && $row['journal_id'] !== null;
        if (!in_array($invoice['status'], ['issued', 'partially_paid', 'paid'], true)) {
            if (!$posted) {
                return $row === null || $row['reason'] === null ? null : ['action' => 'settled', 'invoice' => $invoice, 'row' => $row];
            }
            $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
            $this->requireOpen($spaceId, $this->clock->today($spaceId));
            return ['action' => 'undo', 'invoice' => $invoice, 'row' => $row, 'opening' => $this->isOpening($invoice, $settings),
                'date' => $this->clock->today($spaceId)];
        }
        $opening = $this->isOpening($invoice, $settings);
        $open = $opening ? $this->openBefore($spaceId, $invoiceId, $invoice, (string)$settings['start_on']) : 0;
        if (!$posted && $opening && ($settings['opening_account_id'] === null || $open <= 0)) {
            return null;
        }
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        if (!$opening && $invoice['historical_paid'] > 0) {
            // Part of the money was settled in another system, without a journal here to clear it.
            throw new DomainException('historical_payment');
        }
        if ($invoice['category_id'] === null) {
            throw new DomainException('category_missing');
        }
        $resultId = $this->categories->resolveForPosting($spaceId, $invoice['category_id']);
        $unlinked = $this->unclearedPayments($spaceId, $invoiceId, $opening ? (string)$settings['start_on'] : '');
        if ($posted) {
            if ($row['category_id'] === $invoice['category_id'] && $row['result_account_id'] === $resultId) {
                return $unlinked === [] && $row['reason'] === null ? null
                    : ['action' => 'settled', 'invoice' => $invoice, 'row' => $row, 'payments' => $unlinked];
            }
            if ($this->hasPostedCredit($spaceId, $invoiceId)) {
                // The credit note took its part back from the former account.
                throw new DomainException('invoice_has_credit_notes');
            }
            $day = $invoice['issue_on'];
            // The revenue or expense of an opening balance is not in these books: only its label changes.
            if (!$opening && $this->isClosed($spaceId, $day)) {
                $day = $this->clock->today($spaceId);
                $this->requireOpen($spaceId, $day);
            }
            return ['action' => 'move', 'invoice' => $invoice, 'row' => $row, 'resultId' => $resultId, 'date' => $day,
                'opening' => $opening, 'payments' => $unlinked];
        }
        if ($this->creditApplied($spaceId, $invoiceId, $opening ? (string)$settings['start_on'] : '', false) > 0) {
            // Settled by a credit while it was on the cash basis: void or undo it first, then repeat it.
            throw new DomainException('invoice_has_credit_notes');
        }
        $controlId = (int)$settings[$invoice['kind'] === 'invoice' ? 'receivable_account_id' : 'payable_account_id'];
        $signed = $invoice['kind'] === 'invoice' ? $open : -$open;
        $legs = $opening
            ? [AccrualPlan::leg($controlId, $signed), AccrualPlan::leg((int)$settings['opening_account_id'], -$signed)]
            : AccrualPlan::legs($invoice, $resultId, [
                'receivable' => (int)$settings['receivable_account_id'], 'payable' => (int)$settings['payable_account_id'],
                'salesTax' => self::id($settings['sales_tax_account_id']),
                'withheldAsset' => self::id($settings['withheld_asset_account_id']),
                'withheldDebt' => self::id($settings['withheld_debt_account_id'])]);
        foreach ($legs as $leg) {
            if (!$this->usable($spaceId, $leg['accountId'])) {
                throw new DomainException('accrual_account_incompatible');
            }
        }
        $day = $invoice['issue_on'];
        if ($opening) {
            $day = (new \DateTimeImmutable((string)$settings['start_on']))->modify('-1 day')->format('Y-m-d');
            array_push($unlinked, ...$this->reopened($spaceId, $invoiceId, (string)$settings['start_on']));
        }
        $this->requireOpen($spaceId, $day);
        return ['action' => 'post', 'date' => $day, 'opening' => $opening, 'invoice' => $invoice, 'row' => $row,
            'resultId' => $resultId, 'legs' => $legs, 'controlId' => $controlId, 'payments' => $unlinked];
    }

    /** @param array<string,mixed> $plan */
    private function apply(int $spaceId, int $invoiceId, array $plan): void {
        $invoice = $plan['invoice'];
        $row = $plan['row'];
        $revision = $row === null ? 0 : $row['revision'];
        // Keys have at least 12 characters, whatever the size of the identifiers.
        $key = 'accrual:document:' . $invoiceId . ':' . ($revision + 1);
        $state = ['reason' => null];
        if ($plan['action'] === 'undo') {
            $this->ledger->reverse($spaceId, $row['journal_id'], [self::MODULE]);
            // A category change moved the amount afterwards: undo those journals too.
            foreach ($this->moves($spaceId, $invoiceId) as $journalId) {
                $this->ledger->reverse($spaceId, $journalId, [self::MODULE]);
            }
            if ($plan['opening']) {
                $this->undoReopened($spaceId, $invoiceId, $invoice, $row, $plan['date'], $key . ':reopened');
            }
            $state += ['journal_id' => null, 'result_minor' => 0, 'revision' => $revision + 1];
        } elseif ($plan['action'] === 'post') {
            $journalId = $this->post($spaceId, $invoiceId, $plan['date'], self::memo($invoice), $key, $plan['legs'],
                $plan['opening'] ? null : $invoice['category_id']);
            $state += ['journal_id' => $journalId, 'control_account_id' => $plan['controlId'],
                'result_account_id' => $plan['resultId'], 'category_id' => $invoice['category_id'],
                'result_minor' => AccrualPlan::result($invoice), 'revision' => $revision + 1];
        } elseif ($plan['action'] === 'move') {
            if (!$plan['opening'] && $row['result_account_id'] !== $plan['resultId']) {
                $amount = AccrualPlan::result($invoice);
                $signed = $invoice['kind'] === 'invoice' ? $amount : -$amount;
                $this->post($spaceId, $invoiceId, $plan['date'], self::memo($invoice), $key . ':move', [
                    AccrualPlan::leg($row['result_account_id'], $signed), AccrualPlan::leg($plan['resultId'], -$signed),
                ], $invoice['category_id']);
            }
            $state += ['result_account_id' => $plan['resultId'], 'category_id' => $invoice['category_id'],
                'revision' => $revision + 1];
            $q = $this->db->getQueryBuilder();
            $q->update('lf_accrual_payments')
                ->set('result_account_id', $q->createNamedParameter($plan['resultId'], IQueryBuilder::PARAM_INT))
                ->set('category_id', $q->createNamedParameter($invoice['category_id'], IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
        }
        // After the periods and accounts, like InvoiceService::allocate(): a payment, cancellation or
        // category change committed since the plan was made has another version.
        $q = $this->db->getQueryBuilder();
        $locked = $q->update('lfi_invoices')->set('id', 'id')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('version', $q->createNamedParameter($invoice['version'], IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        if ($locked !== 1) {
            throw new DomainException('invoice_concurrent_change');
        }
        $this->store($spaceId, $invoiceId, $state, $row);
        if (($plan['payments'] ?? []) !== []) {
            $current = $this->row($spaceId, $invoiceId);
            foreach ($plan['payments'] as $payment) {
                $this->clear($spaceId, $invoiceId, $current, $payment['journalId'], $payment['amountMinor']);
            }
        }
    }

    /** @param array<string,mixed> $row */
    private function clear(int $spaceId, int $invoiceId, array $row, int $journalId, int $amountMinor): void {
        $q = $this->db->getQueryBuilder();
        $q->select('p.account_id', 'p.amount_minor', 'a.is_bank', 'j.effective_on', 'j.memo')->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->orderBy('p.id', 'ASC');
        $postings = $q->executeQuery()->fetchAllAssociative();
        $invoice = $this->invoice($spaceId, $invoiceId) ?? throw new DomainException('invoice_not_found');
        // The leg opposite to the bank: a receipt credits it, a payment debits it.
        $expected = $invoice['kind'] === 'invoice' ? -$amountMinor : $amountMinor;
        $counter = array_values(array_filter($postings, static fn(array $p): bool => !(bool)$p['is_bank']
            && ((int)$p['amount_minor'] <=> 0) === ($expected <=> 0) && abs((int)$p['amount_minor']) >= abs($amountMinor)));
        $transfer = null;
        $realized = 0;
        if (array_filter($counter, static fn(array $p): bool => (int)$p['account_id'] === $row['control_account_id']) !== []) {
            $realized = $this->realized($spaceId, $invoiceId, $row['result_minor'], $invoice, $amountMinor);
        } elseif (count($counter) === 1) {
            $again = $this->unlinkedBefore($spaceId, $invoiceId, $journalId);
            $transfer = $this->post($spaceId, $invoiceId, (string)$counter[0]['effective_on'], (string)$counter[0]['memo'],
                'accrual:' . $invoiceId . ':pay:' . $journalId . ($again > 0 ? ':' . $again : ''), [
                    AccrualPlan::leg((int)$counter[0]['account_id'], -$expected),
                    AccrualPlan::leg($row['control_account_id'], $expected),
                ], null);
        } else {
            throw new DomainException('accrual_payment_unclear');
        }
        $this->writer->insert('lf_accrual_payments', ['space_id' => $spaceId, 'invoice_id' => $invoiceId,
            'journal_id' => $journalId, 'transfer_journal_id' => $transfer, 'result_account_id' => $row['result_account_id'],
            'category_id' => $row['category_id'], 'realized_minor' => $realized]);
    }

    /**
     * Share of the document's revenue or expense in this payment, signed like a posting. The shares are
     * taken from the running total, so together they are exactly the document's result.
     *
     * @param array<string,mixed> $invoice
     */
    private function realized(int $spaceId, int $invoiceId, int $resultMinor, array $invoice, int $amountMinor): int {
        if ($amountMinor < 0) {
            $share = AccrualPlan::share($resultMinor, -$amountMinor, $invoice['total_minor']);
            return $invoice['kind'] === 'invoice' ? $share : -$share;
        }
        [$before, $sum] = $this->advances($spaceId, $invoiceId);
        foreach ($this->payments($spaceId, $invoiceId) as $payment) {
            if ($payment['transferJournalId'] === null && $payment['cleared']) {
                $before += $payment['amountMinor'];
                $sum += abs($payment['realizedMinor']);
            }
        }
        $share = AccrualPlan::share($resultMinor, $before + $amountMinor, $invoice['total_minor']) - $sum;
        return $invoice['kind'] === 'invoice' ? -$share : $share;
    }

    /** @param list<array<string,mixed>> $legs */
    private function post(int $spaceId, int $invoiceId, string $date, string $memo, string $key, array $legs,
        ?int $categoryId): int {
        $journal = $this->ledger->postJournal($spaceId, $date, $memo, $key, $legs, $categoryId);
        if (($journal['replayed'] ?? false) === true) {
            throw new DomainException('idempotency_conflict');
        }
        // Undone only together with the document, never by itself from the journal.
        $this->claims->claim($spaceId, (int)$journal['id'], self::MODULE, 'accrual:' . $invoiceId);
        return (int)$journal['id'];
    }

    private static function memo(array $invoice): string {
        return mb_substr(($invoice['kind'] === 'invoice' ? 'Venda ' : 'Compra ') . $invoice['number'], 0, 255);
    }

    private function markPending(int $spaceId, int $invoiceId, string $reason): string {
        $this->store($spaceId, $invoiceId, ['reason' => mb_substr($reason, 0, 64)], $this->row($spaceId, $invoiceId));
        return $reason;
    }

    /**
     * @param array<string,?int|?string> $values
     * @param ?array<string,mixed> $row
     */
    private function store(int $spaceId, int $invoiceId, array $values, ?array $row): void {
        $values['updated_at'] = time();
        if ($row === null) {
            $this->writer->insert('lf_accruals', ['space_id' => $spaceId, 'invoice_id' => $invoiceId] + $values);
            return;
        }
        $q = $this->db->getQueryBuilder();
        $q->update('lf_accruals')
            ->where($q->expr()->eq('id', $q->createNamedParameter($row['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('revision', $q->createNamedParameter($row['revision'], IQueryBuilder::PARAM_INT)));
        foreach ($values as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL
                : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)));
        }
        if ($q->executeStatement() !== 1) {
            throw new DomainException('invoice_concurrent_change');
        }
    }

    /** @return ?array{id:int,journal_id:?int,control_account_id:?int,result_account_id:?int,category_id:?int,result_minor:int,revision:int,reason:?string} */
    private function row(int $spaceId, int $invoiceId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_accruals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : ['id' => (int)$row['id'], 'journal_id' => self::id($row['journal_id']),
            'control_account_id' => self::id($row['control_account_id']),
            'result_account_id' => self::id($row['result_account_id']), 'category_id' => self::id($row['category_id']),
            'result_minor' => (int)$row['result_minor'], 'revision' => (int)$row['revision'],
            'reason' => $row['reason'] === null ? null : (string)$row['reason']];
    }

    /** @return ?array{number:string,kind:string,status:string,issue_on:string,category_id:?int,subtotal_minor:int,tax_minor:int,withheld_minor:int,total_minor:int,version:int,historical_paid:int} */
    private function invoice(int $spaceId, int $invoiceId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('i.number', 'i.kind', 'i.status', 'i.issue_on', 'i.category_id', 'i.subtotal_minor', 'i.tax_minor',
            'i.withheld_minor', 'i.total_minor', 'i.version', 'o.source_paid_minor')->from('lfi_invoices', 'i')
            ->leftJoin('i', 'lfi_bill_origins', 'o', 'o.invoice_id = i.id AND o.space_id = i.space_id')
            ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('i.id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : ['number' => (string)$row['number'], 'kind' => (string)$row['kind'],
            'status' => (string)$row['status'], 'issue_on' => (string)$row['issue_on'],
            'category_id' => self::id($row['category_id']), 'subtotal_minor' => (int)$row['subtotal_minor'],
            'tax_minor' => (int)$row['tax_minor'], 'withheld_minor' => (int)$row['withheld_minor'],
            'total_minor' => (int)$row['total_minor'], 'version' => (int)$row['version'],
            'historical_paid' => (int)$row['source_paid_minor']];
    }

    /** @return list<array{journalId:int,amountMinor:int,cleared:bool,paidOn:string,transferJournalId:?int,realizedMinor:int}> */
    private function payments(int $spaceId, int $invoiceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('l.journal_id', 'l.amount_minor', 'p.id', 'p.transfer_journal_id', 'p.realized_minor', 'j.effective_on')
            ->from('lfi_allocations', 'l')
            ->innerJoin('l', 'lf_journals', 'j', 'j.id = l.journal_id AND j.space_id = l.space_id')
            ->leftJoin('l', 'lf_accrual_payments', 'p', 'p.journal_id = l.journal_id AND p.space_id = l.space_id')
            ->where($q->expr()->eq('l.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('l.invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('l.id', 'ASC');
        return array_map(static fn(array $r): array => ['journalId' => (int)$r['journal_id'],
            'amountMinor' => (int)$r['amount_minor'], 'cleared' => $r['id'] !== null,
            'paidOn' => (string)$r['effective_on'],
            'transferJournalId' => self::id($r['transfer_journal_id']), 'realizedMinor' => (int)$r['realized_minor']],
            $q->executeQuery()->fetchAllAssociative());
    }

    /** @return list<array{journalId:int,amountMinor:int,cleared:bool,paidOn:string,transferJournalId:?int,realizedMinor:int}> */
    private function unclearedPayments(int $spaceId, int $invoiceId, string $from): array {
        return array_values(array_filter($this->payments($spaceId, $invoiceId),
            static fn(array $p): bool => !$p['cleared'] && $p['paidOn'] >= $from));
    }

    /** @param array<string,mixed> $invoice what was still open the day before the start date */
    private function openBefore(int $spaceId, int $invoiceId, array $invoice, string $startOn): int {
        $open = $invoice['total_minor'] - $invoice['historical_paid'];
        foreach ($this->payments($spaceId, $invoiceId) as $payment) {
            $open -= $payment['paidOn'] < $startOn ? $payment['amountMinor'] : 0;
        }
        $open -= $this->creditApplied($spaceId, $invoiceId, $startOn, true);
        foreach ($this->reopened($spaceId, $invoiceId, $startOn) as $reversal) {
            $open += $reversal['amountMinor'];
        }
        return $open;
    }

    /** @return list<array{journalId:int,amountMinor:int}> reversals, since the start, of payments made before it */
    private function reopened(int $spaceId, int $invoiceId, string $startOn): array {
        $q = $this->db->getQueryBuilder();
        $q->select('v.reversal_journal_id', 'v.amount_minor')->from('lfi_allocation_reversals', 'v')
            ->innerJoin('v', 'lf_journals', 'j', 'j.id = v.journal_id AND j.space_id = v.space_id')
            ->innerJoin('v', 'lf_journals', 'r', 'r.id = v.reversal_journal_id AND r.space_id = v.space_id')
            ->where($q->expr()->eq('v.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('v.invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lt('j.effective_on', $q->createNamedParameter($startOn)))
            ->andWhere($q->expr()->gte('r.effective_on', $q->createNamedParameter($startOn)))
            ->orderBy('v.id', 'ASC');
        return array_map(static fn(array $r): array => ['journalId' => (int)$r['reversal_journal_id'],
            'amountMinor' => -(int)$r['amount_minor']], $q->executeQuery()->fetchAllAssociative());
    }

    /**
     * A cancelled document has no payment in force, so what its opening journal did not hold was reopened by
     * reversed payments. Take that out too, against the same opening account.
     *
     * @param array<string,mixed> $invoice
     * @param array<string,mixed> $row
     */
    private function undoReopened(int $spaceId, int $invoiceId, array $invoice, array $row, string $date, string $key): void {
        $q = $this->db->getQueryBuilder();
        $q->select('account_id', 'amount_minor')->from('lf_postings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($row['journal_id'], IQueryBuilder::PARAM_INT)));
        $held = array_map('intval', array_column($q->executeQuery()->fetchAllAssociative(), 'amount_minor', 'account_id'));
        $rest = ($invoice['kind'] === 'invoice' ? $invoice['total_minor'] : -$invoice['total_minor'])
            - $held[$row['control_account_id']];
        if ($rest === 0) {
            return;
        }
        $accounts = array_diff(array_keys($held), [$row['control_account_id']]);
        $this->post($spaceId, $invoiceId, $date, self::memo($invoice), $key, [
            AccrualPlan::leg($row['control_account_id'], -$rest), AccrualPlan::leg((int)reset($accounts), $rest),
        ], null);
    }

    /**
     * @param ?array<string,mixed> $invoice
     * @param ?array<string,mixed> $settings
     */
    private function isOpening(?array $invoice, ?array $settings): bool {
        return $invoice !== null && $settings !== null && $invoice['issue_on'] < (string)$settings['start_on'];
    }

    /** @return list<int> journals of category changes that are still in force */
    private function moves(int $spaceId, int $invoiceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('j.id')->from('lf_journals', 'j')
            ->leftJoin('j', 'lf_journals', 'r', 'r.reversed_journal_id = j.id AND r.space_id = j.space_id')
            ->where($q->expr()->eq('j.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->like('j.external_key', $q->createNamedParameter('accrual:document:' . $invoiceId . ':%:move')))
            ->andWhere($q->expr()->isNull('r.id'))->orderBy('j.id', 'ASC');
        return array_map('intval', $q->executeQuery()->fetchFirstColumn());
    }

    /** @param array<string,mixed> $settings */
    private function pendingQuery(int $spaceId, array $settings): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $start = $q->createNamedParameter((string)$settings['start_on']);
        $since = $q->expr()->gte('i.issue_on', $start);
        if ($settings['opening_account_id'] !== null) {
            // Older documents wait too when something was open the day before the start; see openBefore().
            $paid = ' INNER JOIN *PREFIX*lf_journals j ON j.id = l.journal_id AND j.space_id = l.space_id';
            $of = ' WHERE l.invoice_id = i.id AND l.space_id = i.space_id AND j.effective_on < ' . $start;
            $since = $q->expr()->orX($since, 'i.total_minor'
                . ' > COALESCE((SELECT SUM(o.source_paid_minor) FROM *PREFIX*lfi_bill_origins o'
                . ' WHERE o.invoice_id = i.id AND o.space_id = i.space_id), 0)'
                . ' + COALESCE((SELECT SUM(l.amount_minor) FROM *PREFIX*lfi_allocations l' . $paid . $of . '), 0)'
                . ' + COALESCE((SELECT SUM(l.amount_minor) FROM *PREFIX*lfi_allocation_reversals l' . $paid
                . ' INNER JOIN *PREFIX*lf_journals r ON r.id = l.reversal_journal_id AND r.space_id = l.space_id'
                . $of . ' AND r.effective_on >= ' . $start . '), 0)'
                . ' + COALESCE((SELECT SUM(u.amount_minor) FROM *PREFIX*lfi_credit_uses u'
                . ' WHERE u.invoice_id = i.id AND u.space_id = i.space_id AND u.reversed_at IS NULL AND u.kind = '
                . $q->createNamedParameter('application') . ' AND u.used_on < ' . $start . '), 0)');
        }
        $q->from('lfi_invoices', 'i')
            ->leftJoin('i', 'lf_accruals', 'x', 'x.invoice_id = i.id AND x.space_id = i.space_id')
            ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->orX($q->expr()->isNotNull('x.reason'), $q->expr()->andX(
                $q->expr()->isNull('x.journal_id'),
                $since,
                $q->expr()->in('i.status', $q->createNamedParameter(['issued', 'partially_paid', 'paid'],
                    IQueryBuilder::PARAM_STR_ARRAY)))));
        return $q;
    }

    /** @param array<string,mixed> $settings */
    private function pendingCount(int $spaceId, array $settings): int {
        $q = $this->pendingQuery($spaceId, $settings);
        $q->select($q->func()->count('i.id'));
        return (int)$q->executeQuery()->fetchOne();
    }

    private function hasPosted(int $spaceId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_accruals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNotNull('journal_id'))->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** @return ?array<string,mixed> */
    private function settingsRow(int $spaceId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_accrual_settings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    private function usable(int $spaceId, int $accountId, ?string $class = null): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('a.class', 'a.active', 'a.kind', 'a.is_bank', 'a.currency')->selectAlias('s.currency', 'book_currency')
            ->from('lf_accounts', 'a')->innerJoin('a', 'lf_spaces', 's', 's.id = a.space_id')
            ->where($q->expr()->eq('a.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        $a = $q->executeQuery()->fetchAssociative();
        return $a !== false && (bool)$a['active'] && $a['kind'] === 'leaf' && !(bool)$a['is_bank']
            && $a['currency'] === $a['book_currency'] && ($class === null || $a['class'] === $class);
    }

    private function isClosed(int $spaceId, string $date): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_fiscal_periods')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lte('starts_on', $q->createNamedParameter($date)))
            ->andWhere($q->expr()->gte('ends_on', $q->createNamedParameter($date)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('closed')))->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    private function requireOpen(int $spaceId, string $date): void {
        if ($this->isClosed($spaceId, $date)) {
            throw new DomainException('fiscal_period_closed');
        }
    }

    private static function id(mixed $value): ?int {
        return $value === null ? null : (int)$value;
    }
}
