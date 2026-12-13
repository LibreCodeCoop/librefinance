<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\BackgroundJob\GenerateRecurringCommercialDocumentsJob;
use OCA\LibreFinance\Domain\Obligations\RecurrenceSchedule;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * Explicitly approved recurring invoice and bill templates. Occurrence dates
 * come from the shared RecurrenceSchedule, the occurrence identity is the
 * OriginIdentityService key (template, occurrence index) and every draft is
 * created through InvoiceService::create(). Nothing here issues a document,
 * posts a journal entry, creates an allocation or pays anything: balances are
 * untouched by construction.
 */
class RecurringInvoiceTemplateService {
    private const MODULE = 'librefinance_invoicing';
    private const TEMPLATES = 'lfi_rec_templates';
    private const OCCURRENCES = 'lfi_rec_occurrences';
    private const ORIGIN_NS = 'librefinance.recurrence';
    /** A claim older than this is considered abandoned by a crashed worker. */
    private const CLAIM_TTL = 600;
    private const MAX_ATTEMPTS = 5;
    private const PAGE = 50;

    public function __construct(
        private FinanceApi $finance,
        private InvoiceService $invoices,
        private OriginIdentityService $origins,
        private IDBConnection $db,
        private IUserSession $session,
        private IUserManager $users,
        private IJobList $jobs,
    ) {}

    /**
     * Read-only preview of dates and exact amounts. Writes nothing.
     *
     * @param array<string,mixed> $spec
     * @return array<string,mixed>
     */
    public function preview(int $spaceId, array $spec): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $spec = self::normalize($spec);
        $this->finance->requireActiveContact($spaceId, self::MODULE, $spec['contactId']);
        $rows = [];
        $sum = 0;
        foreach (self::schedule($spec) as $i => $slot) {
            $t = $this->invoices->previewTotals($spaceId, $slot['issueOn'], $spec['lines'],
                $spec['country'], $spec['region']);
            $rows[] = ['index' => $i + 1, 'issueOn' => $slot['issueOn'], 'dueOn' => $slot['dueOn'],
                'baseMinor' => (int)$t['baseMinor'], 'taxMinor' => (int)$t['taxMinor'],
                'withheldMinor' => (int)$t['withheldMinor'], 'totalMinor' => (int)$t['totalMinor']];
            $sum += (int)$t['totalMinor'];
        }
        return ['kind' => $spec['kind'], 'currency' => $this->finance->currency($spaceId, self::MODULE),
            'occurrences' => $rows, 'totalMinor' => $sum];
    }

    /**
     * Approval is the only way a template exists. The approver must have
     * reviewed exactly the current preview; a retry with the same request key
     * returns the stored template.
     *
     * @param array<string,mixed> $spec
     * @param list<mixed> $approvedIssueOn
     * @param list<mixed> $approvedTotalsMinor
     * @return array<string,mixed>
     */
    public function approve(int $spaceId, string $requestKey, array $spec, array $approvedIssueOn,
        array $approvedTotalsMinor): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        if (!preg_match('/^[A-Za-z0-9._:-]{8,64}$/D', $requestKey)) {
            throw new DomainException('invalid_request_key');
        }
        $uid = $this->uid();
        // A retry of a stored approval resolves before any mutable input (party, taxes) is revalidated.
        $existing = $this->findByRequestKey($spaceId, $requestKey);
        if ($existing !== null) {
            return $this->present($existing);
        }
        $spec = self::normalize($spec);
        $preview = $this->preview($spaceId, $spec);
        $issue = array_map(static fn(array $o): string => $o['issueOn'], $preview['occurrences']);
        $totals = array_map(static fn(array $o): int => $o['totalMinor'], $preview['occurrences']);
        if (array_values($approvedIssueOn) !== $issue || array_values($approvedTotalsMinor) !== $totals) {
            throw new DomainException('preview_changed');
        }
        $now = time();
        $this->db->beginTransaction();
        try {
            $this->insert(self::TEMPLATES, [
                'space_id' => $spaceId, 'request_key' => $requestKey, 'kind' => $spec['kind'],
                'contact_id' => $spec['contactId'], 'currency' => $preview['currency'],
                'country' => $spec['country'], 'region' => $spec['region'],
                'lines_json' => json_encode($spec['lines'], JSON_THROW_ON_ERROR),
                'number_prefix' => $spec['numberPrefix'], 'start_on' => $spec['startOn'],
                'occurrence_count' => $spec['count'], 'step_months' => $spec['stepMonths'],
                'end_of_month' => $spec['endOfMonth'], 'due_days' => $spec['dueDays'],
                'status' => 'active', 'approved_by' => $uid, 'approved_at' => $now,
                'version' => 0, 'updated_at' => $now,
            ]);
            $templateId = (int)$this->db->lastInsertId('*PREFIX*' . self::TEMPLATES);
            foreach ($preview['occurrences'] as $o) {
                $this->insert(self::OCCURRENCES, [
                    'space_id' => $spaceId, 'template_id' => $templateId, 'occurrence_index' => $o['index'],
                    'issue_on' => $o['issueOn'], 'due_on' => $o['dueOn'],
                    'expected_total_minor' => $o['totalMinor'], 'status' => 'pending', 'attempts' => 0,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                $winner = $this->findByRequestKey($spaceId, $requestKey);
                if ($winner !== null) {
                    return $this->present($winner);
                }
            }
            throw $e;
        }
        $this->jobs->add(GenerateRecurringCommercialDocumentsJob::class);
        return $this->present($this->requireTemplate($spaceId, $templateId));
    }

    /** @return array<string,mixed> */
    public function list(int $spaceId, int $afterId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TEMPLATES)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(self::PAGE + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        $out = array_map(fn(array $r): array => $this->present($r), $rows);
        return ['templates' => $out, 'nextAfterId' => $more ? (int)end($out)['id'] : null];
    }

    /** @return array<string,mixed> */
    public function pause(int $spaceId, int $templateId): array {
        return $this->transition($spaceId, $templateId, 'active', 'paused');
    }

    /**
     * Resuming is an explicit re-approval by the caller: the resuming user
     * becomes the approver whose current permission is revalidated by every
     * later occurrence, and blocked occurrences are retried.
     *
     * @return array<string,mixed>
     */
    public function resume(int $spaceId, int $templateId): array {
        return $this->transition($spaceId, $templateId, 'paused', 'active');
    }

    /** @return array<string,mixed> */
    public function stop(int $spaceId, int $templateId): array {
        return $this->transition($spaceId, $templateId, ['active', 'paused'], 'stopped');
    }

    /**
     * @param string|list<string> $from
     * @return array<string,mixed>
     */
    private function transition(int $spaceId, int $templateId, string|array $from, string $to): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $uid = $this->uid();
        $from = (array)$from;
        $current = $this->requireTemplate($spaceId, $templateId);
        if ($current['status'] === $to) {
            // Resume on an active template re-approves and retries blocked occurrences;
            // with nothing blocked it stays an idempotent no-op.
            if ($to !== 'active' || !$this->hasBlocked($templateId)) {
                return $this->present($current);
            }
            $from[] = 'active';
        }
        if ($current['status'] === 'stopped' || !in_array($current['status'], $from, true)) {
            throw new DomainException('recurrence_stopped');
        }
        $now = time();
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->update(self::TEMPLATES)
                ->set('status', $q->createNamedParameter($to))
                ->set('version', $q->createFunction('version + 1'))
                ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('status', $q->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));
            if ($to === 'active') {
                $q->set('approved_by', $q->createNamedParameter($uid))
                    ->set('approved_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT));
            }
            if ($q->executeStatement() !== 1) {
                throw new DomainException('recurrence_stopped');
            }
            if ($to === 'stopped') {
                $this->moveOccurrences($templateId, ['pending', 'blocked', 'claimed'], 'cancelled', $now);
            } elseif ($to === 'active') {
                $this->moveOccurrences($templateId, ['blocked'], 'pending', $now);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->present($this->requireTemplate($spaceId, $templateId));
    }

    private function hasBlocked(int $templateId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from(self::OCCURRENCES)
            ->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('blocked')))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** @param list<string> $from */
    private function moveOccurrences(int $templateId, array $from, string $to, int $now): void {
        $q = $this->db->getQueryBuilder();
        $q->update(self::OCCURRENCES)
            ->set('status', $q->createNamedParameter($to))
            ->set('blocked_reason', $q->createNamedParameter(null))
            ->set('attempts', $to === 'pending' ? $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)
                : $q->createFunction('attempts'))
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)))
            ->executeStatement();
    }

    /**
     * Background entry point: create the drafts of pending occurrences whose
     * issue date has arrived, oldest first, at most $limit per call. Late runs
     * catch up; the unique (template, index) key and the conditional claim make
     * retries and concurrent workers harmless.
     *
     * @return array{processed:int,created:int,blocked:int,skipped:int,failed:int}
     */
    public function generateDue(string $today = '', int $limit = 50): array {
        $today = $today === '' ? gmdate('Y-m-d') : $today;
        self::assertDate($today);
        if ($limit < 1 || $limit > 100) {
            throw new DomainException('invalid_batch');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('o.id', 'o.attempts')
            ->from(self::OCCURRENCES, 'o')
            ->innerJoin('o', self::TEMPLATES, 't', 't.id = o.template_id')
            ->where($q->expr()->lte('o.issue_on', $q->createNamedParameter($today)))
            ->andWhere($q->expr()->eq('t.status', $q->createNamedParameter('active')))
            ->andWhere($q->expr()->orX(
                $q->expr()->eq('o.status', $q->createNamedParameter('pending')),
                $q->expr()->andX(
                    $q->expr()->eq('o.status', $q->createNamedParameter('claimed')),
                    $q->expr()->lt('o.updated_at', $q->createNamedParameter(time() - self::CLAIM_TTL, IQueryBuilder::PARAM_INT)),
                ),
            ))
            ->orderBy('o.issue_on', 'ASC')->addOrderBy('o.id', 'ASC')
            ->setMaxResults($limit);
        $summary = ['processed' => 0, 'created' => 0, 'blocked' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            ++$summary['processed'];
            try {
                $outcome = $this->generateOccurrence((int)$row['id'], (int)$row['attempts']);
            } catch (\Throwable $e) {
                $outcome = 'failed';
            }
            ++$summary[$outcome];
        }
        return $summary;
    }

    /** @return 'created'|'blocked'|'skipped'|'failed' */
    private function generateOccurrence(int $occurrenceId, int $seenAttempts): string {
        $now = time();
        $q = $this->db->getQueryBuilder();
        $claimed = $q->update(self::OCCURRENCES)
            ->set('status', $q->createNamedParameter('claimed'))
            ->set('attempts', $q->createFunction('attempts + 1'))
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('attempts', $q->createNamedParameter($seenAttempts, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->orX(
                $q->expr()->eq('status', $q->createNamedParameter('pending')),
                $q->expr()->andX(
                    $q->expr()->eq('status', $q->createNamedParameter('claimed')),
                    $q->expr()->lt('updated_at', $q->createNamedParameter($now - self::CLAIM_TTL, IQueryBuilder::PARAM_INT)),
                ),
            ))
            ->executeStatement();
        if ($claimed !== 1) {
            return 'skipped';
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::OCCURRENCES)
            ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)));
        $occ = $q->executeQuery()->fetchAssociative();
        $tpl = $occ === false ? null : $this->findTemplate((int)$occ['template_id']);
        if ($occ === false || $tpl === null || $tpl['status'] !== 'active') {
            $this->release($occurrenceId);
            return 'skipped';
        }
        $actor = $this->users->get((string)$tpl['approved_by']);
        if ($actor === null || !$actor->isEnabled()) {
            return $this->block($occurrenceId, 'approver_unavailable');
        }
        $previous = $this->session->getUser();
        $this->session->setUser($actor);
        try {
            return $this->createDraft($occ, $tpl, (string)$tpl['approved_by']);
        } finally {
            $this->session->setUser($previous);
        }
    }

    /**
     * @param array<string,mixed> $occ
     * @param array<string,mixed> $tpl
     * @return 'created'|'blocked'|'failed'|'skipped'
     */
    private function createDraft(array $occ, array $tpl, string $approver): string {
        $spaceId = (int)$occ['space_id'];
        $id = (int)$occ['id'];
        try {
            // Revalidate the approver's current permission, party, currency and taxes.
            $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
            if ((string)$tpl['currency'] !== $this->finance->currency($spaceId, self::MODULE)) {
                throw new DomainException('currency_mismatch');
            }
            $lines = json_decode((string)$tpl['lines_json'], true, 16, JSON_THROW_ON_ERROR);
            $totals = $this->invoices->previewTotals($spaceId, (string)$occ['issue_on'], $lines,
                (string)$tpl['country'], $tpl['region'] === null ? null : (string)$tpl['region']);
            if ((int)$totals['totalMinor'] !== (int)$occ['expected_total_minor']) {
                throw new DomainException('amount_changed');
            }
            // A Stop or pause that committed after the claim wins: no draft is written for it.
            $live = $this->findTemplate((int)$tpl['id']);
            $q = $this->db->getQueryBuilder();
            $q->select('status')->from(self::OCCURRENCES)
                ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
            if ($live === null || $live['status'] !== 'active' || $q->executeQuery()->fetchOne() !== 'claimed') {
                $this->release($id);
                return 'skipped';
            }
            $key = $this->key((int)$tpl['id'], (int)$occ['occurrence_index'], (string)$tpl['kind']);
            $invoiceId = $this->identityInvoice($spaceId, $key);
            if ($invoiceId === null) {
                $number = sprintf('%s-%d-%d', $tpl['number_prefix'], (int)$tpl['id'], (int)$occ['occurrence_index']);
                try {
                    $created = $this->invoices->create($spaceId, $number, (string)$tpl['kind'],
                        (int)$tpl['contact_id'], (string)$occ['issue_on'], (string)$occ['due_on'], $lines,
                        (string)$tpl['country'], $tpl['region'] === null ? null : (string)$tpl['region']);
                    $invoiceId = (int)$created['id'];
                } catch (DomainException $e) {
                    if ($e->getMessage() !== 'invoice_number_conflict') {
                        throw $e;
                    }
                    // A crashed earlier attempt may have created this exact draft before
                    // recording the identity: adopt it. Anything else is a real conflict.
                    $invoiceId = $this->adoptable($spaceId, $number, $occ, $tpl, $lines, $approver);
                    if ($invoiceId === null) {
                        throw $e;
                    }
                }
                $this->origins->record($spaceId, $invoiceId, $key['sourceNamespace'], $key['sourceCompany'],
                    $key['resource'], $key['sourceRecordId']);
            }
            $q = $this->db->getQueryBuilder();
            $done = $q->update(self::OCCURRENCES)
                ->set('status', $q->createNamedParameter('created'))
                ->set('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT))
                ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('claimed')))
                ->executeStatement();
            // A Stop that cancelled this claimed date meanwhile keeps the already generated draft.
            return $done === 1 ? 'created' : 'skipped';
        } catch (DomainException $e) {
            return $this->block($id, $e->getMessage());
        } catch (\Throwable $e) {
            if ((int)$occ['attempts'] >= self::MAX_ATTEMPTS) {
                return $this->block($id, 'generation_failed');
            }
            $this->release($id);
            return 'failed';
        }
    }

    /** @return array{sourceNamespace:string,sourceCompany:string,resource:string,sourceRecordId:string} */
    private function key(int $templateId, int $index, string $kind): array {
        return OriginIdentityService::normalize(self::ORIGIN_NS, 'template-' . $templateId, $kind, 'occurrence-' . $index);
    }

    /** @param array{sourceNamespace:string,sourceCompany:string,resource:string,sourceRecordId:string} $key */
    private function identityInvoice(int $spaceId, array $key): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('invoice_id')->from('lfi_origin_identities')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_namespace', $q->createNamedParameter($key['sourceNamespace'])))
            ->andWhere($q->expr()->eq('source_company', $q->createNamedParameter($key['sourceCompany'])))
            ->andWhere($q->expr()->eq('resource', $q->createNamedParameter($key['resource'])))
            ->andWhere($q->expr()->eq('source_record_id', $q->createNamedParameter($key['sourceRecordId'])));
        $id = $q->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /**
     * Crash recovery only: a draft that matches the occurrence exactly (number, kind, approver,
     * party, dates, total, currency, jurisdiction and every stored line) and carries no origin
     * identity at all. Any other document that happens to use the number is a real conflict and
     * is never adopted. Multi-component tax lines cannot be compared exactly, so they never adopt.
     *
     * @param array<string,mixed> $occ
     * @param array<string,mixed> $tpl
     * @param list<array<string,mixed>> $lines
     */
    private function adoptable(int $spaceId, string $number, array $occ, array $tpl, array $lines,
        string $approver): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('number', $q->createNamedParameter($number)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter((string)$tpl['kind'])))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('draft')))
            ->andWhere($q->expr()->eq('created_by', $q->createNamedParameter($approver)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter((int)$tpl['contact_id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('currency', $q->createNamedParameter((string)$tpl['currency'])))
            ->andWhere($q->expr()->eq('country', $q->createNamedParameter((string)$tpl['country'])))
            ->andWhere($q->expr()->eq('issue_on', $q->createNamedParameter((string)$occ['issue_on'])))
            ->andWhere($q->expr()->eq('due_on', $q->createNamedParameter((string)$occ['due_on'])))
            ->andWhere($q->expr()->eq('total_minor', $q->createNamedParameter((int)$occ['expected_total_minor'], IQueryBuilder::PARAM_INT)));
        if ($tpl['region'] === null) {
            $q->andWhere($q->expr()->isNull('region'));
        } else {
            $q->andWhere($q->expr()->eq('region', $q->createNamedParameter((string)$tpl['region'])));
        }
        $id = $q->executeQuery()->fetchOne();
        if ($id === false) {
            return null;
        }
        $expected = [];
        foreach ($lines as $line) {
            if (isset($line['taxRuleIds']) || isset($line['discountMinor'])) {
                return null;
            }
            $expected[] = [trim((string)$line['description']), (int)$line['quantity'],
                (int)$line['unitPriceMinor'], isset($line['taxRuleId']) ? (int)$line['taxRuleId'] : null];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('description', 'quantity', 'unit_price_minor', 'tax_rule_id')->from('lfi_invoice_lines')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter((int)$id, IQueryBuilder::PARAM_INT)))
            ->orderBy('line_no', 'ASC');
        $stored = array_map(static fn(array $r): array => [(string)$r['description'], (int)$r['quantity'],
            (int)$r['unit_price_minor'], $r['tax_rule_id'] === null ? null : (int)$r['tax_rule_id']],
            $q->executeQuery()->fetchAllAssociative());
        if ($stored !== $expected) {
            return null;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lfi_origin_identities')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter((int)$id, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchOne() === false ? (int)$id : null;
    }

    private function release(int $occurrenceId): void {
        $q = $this->db->getQueryBuilder();
        $q->update(self::OCCURRENCES)
            ->set('status', $q->createNamedParameter('pending'))
            ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('claimed')))
            ->executeStatement();
    }

    /** @return 'blocked'|'skipped' */
    private function block(int $occurrenceId, string $reason): string {
        $q = $this->db->getQueryBuilder();
        $changed = $q->update(self::OCCURRENCES)
            ->set('status', $q->createNamedParameter('blocked'))
            ->set('blocked_reason', $q->createNamedParameter(substr($reason, 0, 64)))
            ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('claimed')))
            ->executeStatement();
        return $changed === 1 ? 'blocked' : 'skipped';
    }

    /**
     * @param array<string,mixed> $spec
     * @return list<array{issueOn:string,dueOn:string}>
     */
    public static function schedule(array $spec): array {
        $issue = [$spec['startOn']];
        if ($spec['count'] > 1) {
            $issue = array_merge($issue, RecurrenceSchedule::dates($spec['startOn'], $spec['count'] - 1,
                $spec['stepMonths'], $spec['endOfMonth']));
        }
        return array_map(static fn(string $d): array => ['issueOn' => $d,
            'dueOn' => (new \DateTimeImmutable($d . ' UTC'))->modify('+' . $spec['dueDays'] . ' days')->format('Y-m-d')], $issue);
    }

    /**
     * @param array<string,mixed> $in
     * @return array{kind:string,contactId:int,country:string,region:?string,lines:array,numberPrefix:string,startOn:string,count:int,stepMonths:int,endOfMonth:string,dueDays:int}
     */
    public static function normalize(array $in): array {
        $kind = (string)($in['kind'] ?? '');
        if (!in_array($kind, ['invoice', 'bill'], true)) {
            throw new DomainException('invalid_invoice_kind');
        }
        $prefix = strtoupper(trim((string)($in['numberPrefix'] ?? 'REC')));
        if (!preg_match('/^[A-Z0-9]{1,16}$/D', $prefix)) {
            throw new DomainException('invalid_invoice_number');
        }
        $startOn = (string)($in['startOn'] ?? '');
        self::assertDate($startOn);
        $count = (int)($in['count'] ?? 0);
        $step = (int)($in['stepMonths'] ?? 1);
        $dueDays = (int)($in['dueDays'] ?? 0);
        $eom = (string)($in['endOfMonth'] ?? 'clamp');
        if ($count < 1 || $count > 24 || $step < 1 || $step > 12 || !in_array($eom, ['clamp', 'reject'], true)) {
            throw new DomainException('invalid_recurrence');
        }
        if ($dueDays < 0 || $dueDays > 365) {
            throw new DomainException('invalid_invoice_period');
        }
        $region = isset($in['region']) && trim((string)$in['region']) !== '' ? strtoupper(trim((string)$in['region'])) : null;
        $spec = ['kind' => $kind, 'contactId' => (int)($in['contactId'] ?? 0),
            'country' => strtoupper(trim((string)($in['country'] ?? ''))), 'region' => $region,
            'lines' => is_array($in['lines'] ?? null) ? array_values($in['lines']) : [],
            'numberPrefix' => $prefix, 'startOn' => $startOn, 'count' => $count, 'stepMonths' => $step,
            'endOfMonth' => $eom, 'dueDays' => $dueDays];
        // Reject unavailable days up front (reject mode), before any preview.
        self::schedule($spec);
        return $spec;
    }

    private static function assertDate(string $value): void {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$parsed || $parsed->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
    }

    /** @param array<string,mixed> $values */
    private function insert(string $table, array $values): void {
        $q = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $column => $value) {
            $params[$column] = $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
        }
        $q->insert($table)->values($params)->executeStatement();
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }

    /** @return array<string,mixed>|null */
    private function findTemplate(int $templateId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TEMPLATES)
            ->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private function findByRequestKey(int $spaceId, string $key): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TEMPLATES)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('request_key', $q->createNamedParameter($key)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed> */
    private function requireTemplate(int $spaceId, int $templateId): array {
        $row = $this->findTemplate($templateId);
        if ($row === null || (int)$row['space_id'] !== $spaceId) {
            throw new DomainException('recurring_template_not_found');
        }
        return $row;
    }

    /**
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private function present(array $r): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::OCCURRENCES)
            ->where($q->expr()->eq('template_id', $q->createNamedParameter((int)$r['id'], IQueryBuilder::PARAM_INT)))
            ->orderBy('occurrence_index', 'ASC');
        $occurrences = array_map(static fn(array $o): array => [
            'index' => (int)$o['occurrence_index'], 'issueOn' => (string)$o['issue_on'],
            'dueOn' => (string)$o['due_on'], 'status' => (string)$o['status'],
            'invoiceId' => $o['invoice_id'] === null ? null : (int)$o['invoice_id'],
            'blockedReason' => $o['blocked_reason'] === null ? null : (string)$o['blocked_reason'],
            'expectedTotalMinor' => (int)$o['expected_total_minor'],
        ], $q->executeQuery()->fetchAllAssociative());
        return ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'contactId' => (int)$r['contact_id'],
            'currency' => (string)$r['currency'], 'country' => (string)$r['country'],
            'region' => $r['region'] === null ? null : (string)$r['region'],
            'lines' => json_decode((string)$r['lines_json'], true, 16, JSON_THROW_ON_ERROR),
            'numberPrefix' => (string)$r['number_prefix'], 'startOn' => (string)$r['start_on'],
            'count' => (int)$r['occurrence_count'], 'stepMonths' => (int)$r['step_months'],
            'endOfMonth' => (string)$r['end_of_month'], 'dueDays' => (int)$r['due_days'],
            'status' => (string)$r['status'], 'approvedBy' => (string)$r['approved_by'],
            'approvedAt' => (int)$r['approved_at'], 'version' => (int)$r['version'],
            'occurrences' => $occurrences];
    }
}
