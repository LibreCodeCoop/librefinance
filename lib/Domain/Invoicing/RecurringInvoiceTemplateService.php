<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\BackgroundJob\GenerateRecurringCommercialDocumentsJob;
use OCA\LibreFinance\Domain\Obligations\RecurrenceRule;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\RecurrenceAlerts;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * Explicitly approved recurring invoice and bill templates. Occurrence dates
 * come from the shared RecurrenceRule, the occurrence identity is the
 * OriginIdentityService key (template, occurrence index) and every draft is
 * created through InvoiceService::create(). Nothing here posts a journal
 * entry, creates an allocation or pays anything. A document is issued only
 * when the approved template asked for automatic issue, on its issue date,
 * through InvoiceService::issue() and the approver's current permission.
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
        private BusinessClock $clock,
        private RecurrenceAlerts $alerts,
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
        $today = $this->clock->today($spaceId);
        if ($spec['startOn'] < $today) {
            // Catching up a few missed dates is the legacy behaviour; long or endless rules
            // and automatic issue would create (and issue) many back-dated documents at once.
            $rule = $spec['rule'];
            if ($spec['autoIssue']) {
                throw new DomainException('auto_issue_past_start');
            }
            if ($rule->limitBy !== 'count' || $rule->count > 24) {
                throw new DomainException('recurrence_start_in_past');
            }
        }
        $window = self::window($spec, 1, $this->firstHorizon($spaceId, $spec['startOn']));
        $rows = [];
        $sum = 0;
        foreach ($window['slots'] as $index => $slot) {
            $t = $this->invoices->previewTotals($spaceId, $slot['issueOn'], $spec['lines'],
                $spec['country'], $spec['region']);
            $rows[] = ['index' => $index, 'issueOn' => $slot['issueOn'], 'dueOn' => $slot['dueOn'],
                'generateOn' => $slot['generateOn'],
                'baseMinor' => (int)$t['baseMinor'], 'taxMinor' => (int)$t['taxMinor'],
                'withheldMinor' => (int)$t['withheldMinor'], 'totalMinor' => (int)$t['totalMinor']];
            $sum += (int)$t['totalMinor'];
        }
        return ['kind' => $spec['kind'], 'currency' => $this->finance->currency($spaceId, self::MODULE),
            'rule' => $spec['rule']->describe(), 'autoIssue' => $spec['autoIssue'],
            'complete' => $window['complete'], 'occurrences' => $rows, 'totalMinor' => $sum];
    }

    /** Occurrences are stored ahead up to the horizon after today (or after a future start). */
    private function firstHorizon(int $spaceId, string $startOn): string {
        return RecurrenceRule::horizon(max($this->clock->today($spaceId), $startOn));
    }

    /**
     * Approval is the only way a template exists. The approver must have
     * reviewed exactly the current preview; a retry with the same request key
     * returns the stored template.
     *
     * @param array<string,mixed> $spec
     * @param list<mixed> $approvedIssueOn
     * @param list<mixed> $approvedTotalsMinor
     * @param ?int $contractId contract that manages the template (ContractService only)
     * @return array<string,mixed>
     */
    public function approve(int $spaceId, string $requestKey, array $spec, array $approvedIssueOn,
        array $approvedTotalsMinor, ?int $contractId = null): array {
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
        $window = self::window($spec, 1, $this->firstHorizon($spaceId, $spec['startOn']));
        $now = time();
        $this->db->beginTransaction();
        try {
            $this->insert(self::TEMPLATES, $spec['rule']->columns() + [
                'space_id' => $spaceId, 'request_key' => $requestKey, 'kind' => $spec['kind'],
                'contact_id' => $spec['contactId'], 'currency' => $preview['currency'],
                'country' => $spec['country'], 'region' => $spec['region'],
                'lines_json' => json_encode($spec['lines'], JSON_THROW_ON_ERROR),
                'number_prefix' => $spec['numberPrefix'], 'start_on' => $spec['startOn'],
                'due_days' => $spec['dueDays'], 'auto_issue' => $spec['autoIssue'] ? 1 : 0,
                'next_index' => $window['complete'] ? 0 : $window['nextIndex'],
                'materialized_through' => $window['complete'] ? null : $window['through'],
                'status' => 'active', 'approved_by' => $uid, 'approved_at' => $now,
                'version' => 0, 'updated_at' => $now,
            ] + ($contractId === null ? [] : ['contract_id' => $contractId]));
            $templateId = (int)$this->db->lastInsertId('*PREFIX*' . self::TEMPLATES);
            foreach ($preview['occurrences'] as $o) {
                $this->insertOccurrence($spaceId, $templateId, (int)$o['index'], $o, (int)$o['totalMinor'], $now);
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
    public function pause(int $spaceId, int $templateId, bool $byContract = false): array {
        return $this->transition($spaceId, $templateId, 'active', 'paused', $byContract);
    }

    /**
     * Resuming is an explicit re-approval by the caller: the resuming user
     * becomes the approver whose current permission is revalidated by every
     * later occurrence, and blocked occurrences are retried.
     *
     * @return array<string,mixed>
     */
    public function resume(int $spaceId, int $templateId, bool $byContract = false): array {
        return $this->transition($spaceId, $templateId, 'paused', 'active', $byContract);
    }

    /** @return array<string,mixed> */
    public function stop(int $spaceId, int $templateId, bool $byContract = false): array {
        return $this->transition($spaceId, $templateId, ['active', 'paused'], 'stopped', $byContract);
    }

    /**
     * @param string|list<string> $from
     * @return array<string,mixed>
     */
    private function transition(int $spaceId, int $templateId, string|array $from, string $to,
        bool $byContract): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $uid = $this->uid();
        $from = (array)$from;
        $current = $this->requireTemplate($spaceId, $templateId);
        if ($current['status'] === $to) {
            // Resume on an active template re-approves and retries blocked occurrences;
            // with nothing blocked it stays an idempotent no-op.
            if ($to !== 'active' || !$this->needsRetry($current)) {
                return $this->present($current);
            }
            $from[] = 'active';
        } elseif (!$byContract && ($current['contract_id'] ?? null) !== null) {
            // Its state follows the contract: suspend, resume or end the contract instead.
            throw new DomainException('recurrence_managed_by_contract');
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
                    ->set('approved_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                    ->set('extend_error', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
            }
            if ($q->executeStatement() !== 1) {
                throw new DomainException('recurrence_stopped');
            }
            if ($to === 'stopped') {
                $this->moveOccurrences($templateId, ['pending', 'blocked', 'claimed'], 'cancelled', $now);
            } elseif ($to === 'active') {
                $this->moveOccurrences($templateId, ['blocked'], 'pending', $now);
                $this->retryFailedIssues($templateId, $now);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->present($this->requireTemplate($spaceId, $templateId));
    }

    /**
     * Give an approved template to a contract with the same party and kind. Only ContractService
     * calls this, inside its transaction.
     *
     * @return array<string,mixed>
     */
    public function attachToContract(int $spaceId, int $templateId, int $contractId, string $kind, int $contactId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $current = $this->requireTemplate($spaceId, $templateId);
        if ($current['status'] !== 'active' || (string)$current['kind'] !== $kind
            || (int)$current['contact_id'] !== $contactId) {
            throw new DomainException('contract_recurrence_mismatch');
        }
        $q = $this->db->getQueryBuilder();
        $linked = $q->update(self::TEMPLATES)
            ->set('contract_id', $q->createNamedParameter($contractId, IQueryBuilder::PARAM_INT))
            ->set('version', $q->createFunction('version + 1'))
            ->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('contract_id'))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('active')))
            ->executeStatement();
        if ($linked !== 1) {
            throw new DomainException('contract_recurrence_mismatch');
        }
        return $this->present($this->requireTemplate($spaceId, $templateId));
    }

    /**
     * What a change of the lines, payment term or end date does to the periods from $effectiveOn on.
     * Read-only. A period that already has a document (or is getting one now) is never touched; it is
     * listed apart. The occurrence index stays the identity of the period, so the change can never
     * produce a second document for it.
     *
     * @param list<array<string,mixed>> $lines
     * @param array{untilOn:?string}|null $end null keeps the end of the rule; untilOn null means no end
     * @return array{changes:list<array<string,mixed>>,alreadyCreated:list<array<string,mixed>>}
     */
    public function planChange(int $spaceId, int $templateId, string $effectiveOn, array $lines, int $dueDays,
        ?array $end): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        self::assertDate($effectiveOn);
        if ($dueDays < 0 || $dueDays > 365) {
            throw new DomainException('invalid_invoice_period');
        }
        $tpl = $this->requireTemplate($spaceId, $templateId);
        if ($tpl['status'] !== 'active') {
            throw new DomainException('recurrence_stopped');
        }
        if ((int)$tpl['next_index'] > 0 && $tpl['materialized_through'] !== null
            && $effectiveOn > (string)$tpl['materialized_through']) {
            // Periods between the stored ones and that date would take the new terms too early.
            throw new DomainException('contract_change_too_far');
        }
        $spec = self::specFromRow($tpl);
        $region = $spec['region'];
        $total = fn(string $issueOn): int => (int)$this->invoices->previewTotals($spaceId, $issueOn, $lines,
            $spec['country'], $region)['totalMinor'];
        $untilOn = $end['untilOn'] ?? null;
        if ($untilOn !== null) {
            self::assertDate($untilOn);
            if ($untilOn < $effectiveOn) {
                throw new DomainException('invalid_contract_period');
            }
        }
        $today = $this->clock->today($spaceId);
        $changes = [];
        $created = [];
        $last = 0;
        foreach ($this->occurrenceRows($templateId) as $o) {
            $issueOn = (string)$o['issue_on'];
            $last = max($last, (int)$o['occurrence_index']);
            $row = ['index' => (int)$o['occurrence_index'], 'issueOn' => $issueOn];
            if (in_array($o['status'], ['created', 'claimed'], true)) {
                if ($issueOn >= $effectiveOn) {
                    $created[] = $row + ['totalMinor' => (int)$o['expected_total_minor'],
                        'invoiceId' => $o['invoice_id'] === null ? null : (int)$o['invoice_id']];
                }
                continue;
            }
            $open = $o['status'] !== 'cancelled';
            if ($open && $untilOn !== null && $issueOn > $untilOn) {
                $changes[] = $row + ['change' => 'cancelled', 'dueOn' => (string)$o['due_on'],
                    'previousTotalMinor' => (int)$o['expected_total_minor'], 'totalMinor' => 0];
                continue;
            }
            // Periods cut by an earlier end date come back when the contract is extended.
            $restored = !$open && $end !== null && $issueOn >= $today && ($untilOn === null || $issueOn <= $untilOn);
            if ($issueOn < $effectiveOn || (!$open && !$restored)) {
                continue;
            }
            $changes[] = $row + ['change' => $open ? 'updated' : 'added',
                'dueOn' => RecurrenceRule::plusDays($issueOn, $dueDays),
                'previousTotalMinor' => $open ? (int)$o['expected_total_minor'] : 0, 'totalMinor' => $total($issueOn)];
        }
        if ($end !== null) {
            $window = self::window(['rule' => self::ruleEnding($spec['rule'], $untilOn), 'dueDays' => $dueDays] + $spec,
                $last + 1, $this->firstHorizon($spaceId, max($effectiveOn, $spec['startOn'])));
            foreach ($window['slots'] as $index => $slot) {
                // An extension bills from now on, never a period that passed without a contract.
                if ($slot['issueOn'] < max($effectiveOn, $today)) {
                    continue;
                }
                $changes[] = ['index' => $index, 'issueOn' => $slot['issueOn'], 'change' => 'added',
                    'dueOn' => $slot['dueOn'], 'previousTotalMinor' => 0, 'totalMinor' => $total($slot['issueOn'])];
            }
        }
        return ['changes' => $changes, 'alreadyCreated' => $created];
    }

    /**
     * Apply exactly the reviewed planChange(). Only ContractService calls this, inside its
     * transaction, so the contract version and the schedule change together or not at all.
     *
     * @param list<array<string,mixed>> $lines
     * @param array{untilOn:?string}|null $end
     * @param list<mixed> $approvedIssueOn
     * @param list<mixed> $approvedTotalsMinor
     * @return array<string,mixed> the applied plan
     */
    public function applyChange(int $spaceId, int $templateId, string $effectiveOn, array $lines, int $dueDays,
        ?array $end, array $approvedIssueOn, array $approvedTotalsMinor): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $uid = $this->uid();
        $tpl = $this->requireTemplate($spaceId, $templateId);
        $plan = $this->planChange($spaceId, $templateId, $effectiveOn, $lines, $dueDays, $end);
        if (array_values($approvedIssueOn) !== array_column($plan['changes'], 'issueOn')
            || array_values($approvedTotalsMinor) !== array_column($plan['changes'], 'totalMinor')) {
            throw new DomainException('preview_changed');
        }
        $now = time();
        $q = $this->db->getQueryBuilder();
        $q->update(self::TEMPLATES)
            ->set('lines_json', $q->createNamedParameter(json_encode($lines, JSON_THROW_ON_ERROR)))
            ->set('due_days', $q->createNamedParameter($dueDays, IQueryBuilder::PARAM_INT))
            ->set('approved_by', $q->createNamedParameter($uid))
            ->set('approved_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->set('version', $q->createFunction('version + 1'))
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('version', $q->createNamedParameter((int)$tpl['version'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('next_index', $q->createNamedParameter((int)$tpl['next_index'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('active')));
        if ($end !== null) {
            $rule = self::ruleEnding(RecurrenceRule::fromRow($tpl), $end['untilOn']);
            $indexes = array_column($this->occurrenceRows($templateId), 'occurrence_index');
            $window = self::window(['rule' => $rule, 'startOn' => (string)$tpl['start_on'], 'dueDays' => $dueDays],
                ($indexes === [] ? 0 : (int)max($indexes)) + 1,
                $this->firstHorizon($spaceId, max($effectiveOn, (string)$tpl['start_on'])));
            $q->set('limit_by', $q->createNamedParameter($rule->limitBy))
                ->set('until_on', $q->createNamedParameter($rule->untilOn,
                    $rule->untilOn === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
                ->set('occurrence_count', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT))
                ->set('next_index', $q->createNamedParameter($window['complete'] ? 0 : $window['nextIndex'], IQueryBuilder::PARAM_INT))
                ->set('materialized_through', $window['complete'] ? $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
                    : $q->createNamedParameter($window['through']));
        }
        if ($q->executeStatement() !== 1) {
            throw new DomainException('preview_changed');
        }
        // Periods before the change (and one being generated right now) keep the lines they were approved with.
        $q = $this->db->getQueryBuilder();
        $q->update(self::OCCURRENCES)
            ->set('lines_json', $q->createNamedParameter((string)$tpl['lines_json']))
            ->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('lines_json'))
            ->andWhere($q->expr()->orX(
                $q->expr()->eq('status', $q->createNamedParameter('claimed')),
                $q->expr()->andX(
                    $q->expr()->in('status', $q->createNamedParameter(['pending', 'blocked'], IQueryBuilder::PARAM_STR_ARRAY)),
                    $q->expr()->lt('issue_on', $q->createNamedParameter($effectiveOn)),
                ),
            ))
            ->executeStatement();
        $stored = array_flip(array_map('intval', array_column($this->occurrenceRows($templateId), 'occurrence_index')));
        foreach ($plan['changes'] as $c) {
            if (!isset($stored[$c['index']])) {
                $this->insertOccurrence($spaceId, $templateId, $c['index'], $c + ['generateOn' =>
                    RecurrenceRule::minusDays($c['issueOn'], (int)($tpl['lead_days'] ?? 0))], $c['totalMinor'], $now);
                continue;
            }
            $q = $this->db->getQueryBuilder();
            $q->update(self::OCCURRENCES)
                ->set('status', $q->createNamedParameter($c['change'] === 'cancelled' ? 'cancelled' : 'pending'))
                ->set('blocked_reason', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT));
            if ($c['change'] !== 'cancelled') {
                $q->set('expected_total_minor', $q->createNamedParameter($c['totalMinor'], IQueryBuilder::PARAM_INT))
                    ->set('due_on', $q->createNamedParameter($c['dueOn']))
                    ->set('lines_json', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                    ->set('attempts', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT));
            }
            $changed = $q->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('occurrence_index', $q->createNamedParameter($c['index'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('status', $q->createNamedParameter(
                    $c['change'] === 'added' ? ['cancelled'] : ['pending', 'blocked'], IQueryBuilder::PARAM_STR_ARRAY)))
                ->andWhere($q->expr()->isNull('invoice_id'))
                ->executeStatement();
            if ($changed !== 1) {
                // A worker took the period between the review and now.
                throw new DomainException('preview_changed');
            }
        }
        return $plan;
    }

    /** Cancel the open periods dated from $from up to the day before $before (a suspended contract). */
    public function skipPeriods(int $spaceId, int $templateId, string $from, string $before): int {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $this->requireTemplate($spaceId, $templateId);
        $q = $this->db->getQueryBuilder();
        return $q->update(self::OCCURRENCES)
            ->set('status', $q->createNamedParameter('cancelled'))
            ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(['pending', 'blocked'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->gte('issue_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lt('issue_on', $q->createNamedParameter($before)))
            ->executeStatement();
    }

    private static function ruleEnding(RecurrenceRule $rule, ?string $untilOn): RecurrenceRule {
        return RecurrenceRule::of($rule->frequency, $rule->interval, $untilOn === null ? 'never' : 'until', 0,
            $untilOn, $rule->endOfMonth, $rule->leadDays);
    }

    /** @return list<array<string,mixed>> */
    private function occurrenceRows(int $templateId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::OCCURRENCES)
            ->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->orderBy('occurrence_index', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @param array<string,mixed> $template */
    private function needsRetry(array $template): bool {
        if (($template['extend_error'] ?? null) !== null) {
            return true;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from(self::OCCURRENCES)
            ->where($q->expr()->eq('template_id', $q->createNamedParameter((int)$template['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->orX(
                $q->expr()->eq('status', $q->createNamedParameter('blocked')),
                $q->expr()->eq('auto_issue_state', $q->createNamedParameter('failed')),
            ))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** A failed automatic issue is tried again, as the re-approving user, after a resume. */
    private function retryFailedIssues(int $templateId, int $now): void {
        $q = $this->db->getQueryBuilder();
        $q->update(self::OCCURRENCES)
            ->set('auto_issue_state', $q->createNamedParameter('pending'))
            ->set('issue_error', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('template_id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('auto_issue_state', $q->createNamedParameter('failed')))
            // An edited draft is for a person to review and issue, never retried automatically.
            ->andWhere($q->expr()->neq('issue_error', $q->createNamedParameter('draft_changed')))
            ->executeStatement();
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
        if ($today !== '') {
            self::assertDate($today);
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
            if ($left >= 1) {
                foreach ($this->generateDueIn($day, $left, $spaceId) as $key => $value) {
                    $summary[$key] += $value;
                }
            }
            $this->issueDue($day, $spaceId);
        }
        return $summary;
    }

    /** @return list<int> */
    private function spacesWithLiveTemplates(): array {
        $q = $this->db->getQueryBuilder();
        $q->selectDistinct('space_id')->from(self::TEMPLATES)
            ->where($q->expr()->eq('status', $q->createNamedParameter('active')))
            ->orderBy('space_id', 'ASC');
        return array_map('intval', array_column($q->executeQuery()->fetchAllAssociative(), 'space_id'));
    }

    /**
     * Store the next occurrences of open-ended or long rules, up to the horizon after $today,
     * with their totals computed now. The guarded next_index update makes concurrent runs harmless.
     */
    private function extendWindows(string $today, ?int $spaceId): void {
        $horizon = RecurrenceRule::horizon($today);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TEMPLATES)
            ->where($q->expr()->eq('status', $q->createNamedParameter('active')))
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
            $actor = $this->users->get((string)$tpl['approved_by']);
            $previous = $this->session->getUser();
            try {
                if ($actor === null || !$actor->isEnabled()) {
                    throw new DomainException('approver_unavailable');
                }
                $this->session->setUser($actor);
                $this->extendTemplate($tpl, $horizon);
            } catch (\Throwable $e) {
                $reason = $e instanceof DomainException ? $e->getMessage() : 'generation_failed';
                $this->markExtendFailed((int)$tpl['id'], $reason);
                $this->alerts->notify('recurrence_extend_failed', 'document', (int)$tpl['space_id'], (int)$tpl['id'], 0,
                    '', $reason, self::label($tpl), [(string)$tpl['approved_by']]);
            } finally {
                $this->session->setUser($previous);
            }
        }
    }

    private function markExtendFailed(int $templateId, string $reason): void {
        $q = $this->db->getQueryBuilder();
        $q->update(self::TEMPLATES)
            ->set('extend_error', $q->createNamedParameter(substr($reason, 0, 64)))
            ->where($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    /** @param array<string,mixed> $tpl */
    private function extendTemplate(array $tpl, string $horizon): void {
        $spaceId = (int)$tpl['space_id'];
        $spec = self::specFromRow($tpl);
        $from = (int)$tpl['next_index'];
        $window = self::window($spec, $from, $horizon);
        $totals = [];
        foreach ($window['slots'] as $index => $slot) {
            $totals[$index] = (int)$this->invoices->previewTotals($spaceId, $slot['issueOn'], $spec['lines'],
                $spec['country'], $spec['region'])['totalMinor'];
        }
        $now = time();
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $claimed = $q->update(self::TEMPLATES)
                ->set('next_index', $q->createNamedParameter($window['complete'] ? 0 : $window['nextIndex'], IQueryBuilder::PARAM_INT))
                ->set('materialized_through', $window['complete'] ? $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
                    : $q->createNamedParameter($window['through']))
                ->where($q->expr()->eq('id', $q->createNamedParameter((int)$tpl['id'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('next_index', $q->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('active')))
                ->executeStatement();
            if ($claimed === 1) {
                foreach ($window['slots'] as $index => $slot) {
                    $this->insertOccurrence($spaceId, (int)$tpl['id'], $index, $slot, $totals[$index], $now);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @param array{issueOn:string,dueOn:string,generateOn?:string} $slot */
    private function insertOccurrence(int $spaceId, int $templateId, int $index, array $slot, int $totalMinor, int $now): void {
        $this->insert(self::OCCURRENCES, [
            'space_id' => $spaceId, 'template_id' => $templateId, 'occurrence_index' => $index,
            'issue_on' => $slot['issueOn'], 'due_on' => $slot['dueOn'],
            'generate_on' => $slot['generateOn'] ?? $slot['issueOn'],
            'expected_total_minor' => $totalMinor, 'status' => 'pending', 'attempts' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** @return array{processed:int,created:int,blocked:int,skipped:int,failed:int} */
    private function generateDueIn(string $today, int $limit, ?int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('o.id', 'o.attempts')
            ->from(self::OCCURRENCES, 'o')
            ->innerJoin('o', self::TEMPLATES, 't', 't.id = o.template_id')
            // generate_on is the issue date minus the template's lead days.
            ->where($q->expr()->orX(
                $q->expr()->lte('o.generate_on', $q->createNamedParameter($today)),
                $q->expr()->andX($q->expr()->isNull('o.generate_on'),
                    $q->expr()->lte('o.issue_on', $q->createNamedParameter($today))),
            ))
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
        if ($spaceId !== null) {
            $q->andWhere($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        }
        $summary = ['processed' => 0, 'created' => 0, 'blocked' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            ++$summary['processed'];
            try {
                $outcome = $this->generateOccurrence((int)$row['id'], (int)$row['attempts'], $today);
            } catch (\Throwable $e) {
                $outcome = 'failed';
            }
            ++$summary[$outcome];
            if ($outcome === 'blocked') {
                $this->notifyOccurrence('recurrence_blocked', (int)$row['id']);
            }
        }
        return $summary;
    }

    /**
     * Issue, on their issue date, the drafts of templates approved with automatic issue.
     * Failures keep the draft and are reported; a draft already issued or removed by a
     * person is left alone.
     */
    private function issueDue(string $today, ?int $spaceId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('o.id')->from(self::OCCURRENCES, 'o')
            ->innerJoin('o', self::TEMPLATES, 't', 't.id = o.template_id')
            ->where($q->expr()->eq('o.status', $q->createNamedParameter('created')))
            ->andWhere($q->expr()->orX(
                $q->expr()->eq('o.auto_issue_state', $q->createNamedParameter('pending')),
                $q->expr()->andX(
                    $q->expr()->eq('o.auto_issue_state', $q->createNamedParameter('issuing')),
                    $q->expr()->lt('o.updated_at', $q->createNamedParameter(time() - self::CLAIM_TTL, IQueryBuilder::PARAM_INT)),
                ),
            ))
            ->andWhere($q->expr()->lte('o.issue_on', $q->createNamedParameter($today)))
            ->andWhere($q->expr()->eq('t.status', $q->createNamedParameter('active')))
            ->orderBy('o.issue_on', 'ASC')->addOrderBy('o.id', 'ASC')
            ->setMaxResults(50);
        if ($spaceId !== null) {
            $q->andWhere($q->expr()->eq('o.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        }
        foreach (array_column($q->executeQuery()->fetchAllAssociative(), 'id') as $id) {
            $this->issueOccurrence((int)$id);
        }
    }

    private function issueOccurrence(int $occurrenceId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::OCCURRENCES)
            ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)));
        $occ = $q->executeQuery()->fetchAssociative();
        $tpl = $occ === false ? null : $this->findTemplate((int)$occ['template_id']);
        if ($occ === false || $tpl === null || $occ['invoice_id'] === null) {
            return;
        }
        // Claim: only one worker moves the row out of pending, or takes over a claim
        // abandoned by a worker that died (issuing again is harmless: an issued draft is skipped).
        $now = time();
        $q = $this->db->getQueryBuilder();
        $claimed = $q->update(self::OCCURRENCES)
            ->set('auto_issue_state', $q->createNamedParameter('issuing'))
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('updated_at', $q->createNamedParameter((int)$occ['updated_at'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->orX(
                $q->expr()->eq('auto_issue_state', $q->createNamedParameter('pending')),
                $q->expr()->andX(
                    $q->expr()->eq('auto_issue_state', $q->createNamedParameter('issuing')),
                    $q->expr()->lt('updated_at', $q->createNamedParameter($now - self::CLAIM_TTL, IQueryBuilder::PARAM_INT)),
                ),
            ))
            ->executeStatement();
        if ($claimed !== 1) {
            return;
        }
        // A pause or stop that committed after the selection wins.
        $live = $this->findTemplate((int)$tpl['id']);
        if ($live === null || $live['status'] !== 'active') {
            $q = $this->db->getQueryBuilder();
            $q->update(self::OCCURRENCES)
                ->set('auto_issue_state', $q->createNamedParameter($live !== null && $live['status'] === 'paused' ? 'pending' : 'skipped'))
                ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            return;
        }
        $tpl = $live;
        $state = 'issued';
        $error = null;
        $actor = $this->users->get((string)$tpl['approved_by']);
        $previous = $this->session->getUser();
        try {
            if ($actor === null || !$actor->isEnabled()) {
                throw new DomainException('approver_unavailable');
            }
            $this->session->setUser($actor);
            $this->invoices->issue((int)$occ['space_id'], (int)$occ['invoice_id'],
                $occ['draft_version'] === null ? null : (int)$occ['draft_version']);
        } catch (DomainException $e) {
            if (in_array($e->getMessage(), ['invoice_not_draft', 'invoice_not_found'], true)) {
                // A person issued, cancelled or removed the draft meanwhile: nothing to do.
                $state = 'skipped';
            } elseif ($e->getMessage() === 'invoice_concurrent_change') {
                // Someone edited the draft after it was generated: a person must review and issue it.
                $state = 'failed';
                $error = 'draft_changed';
            } else {
                $state = 'failed';
                $error = $e->getMessage();
            }
        } catch (\Throwable $e) {
            $state = 'failed';
            $error = 'issue_failed';
        } finally {
            $this->session->setUser($previous);
        }
        $q = $this->db->getQueryBuilder();
        $q->update(self::OCCURRENCES)
            ->set('auto_issue_state', $q->createNamedParameter($state))
            ->set('issue_error', $error === null ? $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
                : $q->createNamedParameter(substr($error, 0, 64)))
            ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        if ($state === 'failed') {
            $this->notifyOccurrence('recurrence_issue_failed', $occurrenceId);
        }
    }

    /** @param 'recurrence_blocked'|'recurrence_issue_failed' $subject */
    private function notifyOccurrence(string $subject, int $occurrenceId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::OCCURRENCES)
            ->where($q->expr()->eq('id', $q->createNamedParameter($occurrenceId, IQueryBuilder::PARAM_INT)));
        $occ = $q->executeQuery()->fetchAssociative();
        $tpl = $occ === false ? null : $this->findTemplate((int)$occ['template_id']);
        if ($occ === false || $tpl === null) {
            return;
        }
        $reason = $subject === 'recurrence_issue_failed' ? (string)$occ['issue_error'] : (string)$occ['blocked_reason'];
        $this->alerts->notify($subject, 'document', (int)$occ['space_id'], (int)$tpl['id'], $occurrenceId,
            (string)$occ['issue_on'], $reason, self::label($tpl), [(string)$tpl['approved_by']]);
    }

    /** @param array<string,mixed> $tpl */
    private static function label(array $tpl): string {
        $lines = json_decode((string)$tpl['lines_json'], true) ?: [];
        $first = is_array($lines[0] ?? null) ? trim((string)($lines[0]['description'] ?? '')) : '';
        return $first !== '' ? $first : sprintf('%s-%d', (string)$tpl['number_prefix'], (int)$tpl['id']);
    }

    /** @return 'created'|'blocked'|'skipped'|'failed' */
    private function generateOccurrence(int $occurrenceId, int $seenAttempts, string $today): string {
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
            return $this->createDraft($occ, $tpl, (string)$tpl['approved_by'], $today);
        } finally {
            $this->session->setUser($previous);
        }
    }

    /**
     * @param array<string,mixed> $occ
     * @param array<string,mixed> $tpl
     * @return 'created'|'blocked'|'failed'|'skipped'
     */
    private function createDraft(array $occ, array $tpl, string $approver, string $today): string {
        $spaceId = (int)$occ['space_id'];
        $id = (int)$occ['id'];
        try {
            // Revalidate the approver's current permission, party, currency and taxes.
            $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
            if ((string)$tpl['currency'] !== $this->finance->currency($spaceId, self::MODULE)) {
                throw new DomainException('currency_mismatch');
            }
            // A period approved before the template changed keeps its own lines.
            $lines = json_decode((string)($occ['lines_json'] ?? $tpl['lines_json']), true, 16, JSON_THROW_ON_ERROR);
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
            $q->update(self::OCCURRENCES)
                ->set('status', $q->createNamedParameter('created'))
                ->set('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT))
                ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT));
            if ((int)($tpl['auto_issue'] ?? 0) === 1) {
                // Issued by issueDue() on (or after) the issue date, never before it, and only
                // while the draft is still the version generated here.
                $v = $this->db->getQueryBuilder();
                $v->select('version')->from('lfi_invoices')
                    ->where($v->expr()->eq('id', $v->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
                $q->set('auto_issue_state', $q->createNamedParameter('pending'))
                    ->set('draft_version', $q->createNamedParameter((int)$v->executeQuery()->fetchOne(), IQueryBuilder::PARAM_INT));
            }
            $done = $q->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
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
    public static function schedule(array $spec, ?string $through = null): array {
        return array_values(self::window($spec, 1, $through)['slots']);
    }

    /**
     * Slots of the rule from $fromIndex up to $through (index 1 is the start date).
     *
     * @param array<string,mixed> $spec
     * @return array{slots:array<int,array{issueOn:string,dueOn:string,generateOn:string}>,complete:bool,nextIndex:int,through:?string}
     */
    public static function window(array $spec, int $fromIndex, ?string $through): array {
        /** @var RecurrenceRule $rule */
        $rule = $spec['rule'];
        $series = $rule->series($spec['startOn'], $fromIndex, $through);
        $slots = [];
        foreach ($series['dates'] as $index => $d) {
            $slots[$index] = ['issueOn' => $d, 'dueOn' => RecurrenceRule::plusDays($d, (int)$spec['dueDays']),
                'generateOn' => RecurrenceRule::minusDays($d, $rule->leadDays)];
        }
        $covered = $through;
        if (!$series['complete'] && count($series['dates']) >= RecurrenceRule::MAX_BATCH) {
            $covered = (string)end($series['dates']);
        }
        return ['slots' => $slots, 'complete' => $series['complete'], 'nextIndex' => $series['nextIndex'],
            'through' => $covered];
    }

    /**
     * @param array<string,mixed> $row stored template
     * @return array<string,mixed>
     */
    private static function specFromRow(array $row): array {
        return ['rule' => RecurrenceRule::fromRow($row), 'startOn' => (string)$row['start_on'],
            'dueDays' => (int)$row['due_days'],
            'lines' => json_decode((string)$row['lines_json'], true, 16, JSON_THROW_ON_ERROR),
            'country' => (string)$row['country'], 'region' => $row['region'] === null ? null : (string)$row['region']];
    }

    /**
     * @param array<string,mixed> $in
     * @return array{kind:string,contactId:int,country:string,region:?string,lines:array,numberPrefix:string,startOn:string,count:int,stepMonths:int,endOfMonth:string,dueDays:int,rule:RecurrenceRule,autoIssue:bool}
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
        // An already normalized specification carries its rule object.
        $rule = ($in['rule'] ?? null) instanceof RecurrenceRule ? $in['rule'] : null;
        $ruled = $rule !== null;
        foreach (['frequency', 'interval', 'limitBy', 'untilOn', 'leadDays'] as $key) {
            $ruled = $ruled || (isset($in[$key]) && $in[$key] !== '' && $in[$key] !== 0);
        }
        if (!$ruled && ($count < 1 || $count > 24 || $step < 1 || $step > 12)) {
            // Legacy calls (count + stepMonths only) keep their original limits.
            throw new DomainException('invalid_recurrence');
        }
        $rule ??= $ruled ? RecurrenceRule::fromInput($in) : RecurrenceRule::monthly($count, $step, $eom);
        if ($rule->untilOn !== null && $rule->untilOn < $startOn) {
            throw new DomainException('invalid_recurrence');
        }
        if ($dueDays < 0 || $dueDays > 365) {
            throw new DomainException('invalid_invoice_period');
        }
        $region = isset($in['region']) && trim((string)$in['region']) !== '' ? strtoupper(trim((string)$in['region'])) : null;
        $spec = ['kind' => $kind, 'contactId' => (int)($in['contactId'] ?? 0),
            'country' => strtoupper(trim((string)($in['country'] ?? ''))), 'region' => $region,
            'lines' => is_array($in['lines'] ?? null) ? array_values($in['lines']) : [],
            'numberPrefix' => $prefix, 'startOn' => $startOn, 'count' => $rule->count,
            'stepMonths' => $rule->frequency === 'monthly' ? $rule->interval : 1,
            'endOfMonth' => $rule->endOfMonth, 'dueDays' => $dueDays, 'rule' => $rule,
            'autoIssue' => filter_var($in['autoIssue'] ?? false, FILTER_VALIDATE_BOOLEAN)];
        // Reject unavailable days up front (reject mode), before any preview: the first two years
        // cover every month end and a leap day of a yearly rule.
        $rule->series($startOn, 1, null, 25);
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
            'generateOn' => (string)($o['generate_on'] ?? $o['issue_on']),
            'autoIssueState' => $o['auto_issue_state'] === null ? null : (string)$o['auto_issue_state'],
            'issueError' => $o['issue_error'] === null ? null : (string)$o['issue_error'],
        ], $q->executeQuery()->fetchAllAssociative());
        return ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'contactId' => (int)$r['contact_id'],
            'currency' => (string)$r['currency'], 'country' => (string)$r['country'],
            'region' => $r['region'] === null ? null : (string)$r['region'],
            'lines' => json_decode((string)$r['lines_json'], true, 16, JSON_THROW_ON_ERROR),
            'numberPrefix' => (string)$r['number_prefix'], 'startOn' => (string)$r['start_on'],
            'count' => (int)$r['occurrence_count'], 'stepMonths' => (int)$r['step_months'],
            'endOfMonth' => (string)$r['end_of_month'], 'dueDays' => (int)$r['due_days'],
            'rule' => RecurrenceRule::fromRow($r)->describe(), 'autoIssue' => (int)($r['auto_issue'] ?? 0) === 1,
            'scheduledThrough' => $r['materialized_through'] === null ? null : (string)$r['materialized_through'],
            'extendError' => ($r['extend_error'] ?? null) === null ? null : (string)$r['extend_error'],
            'status' => (string)$r['status'], 'approvedBy' => (string)$r['approved_by'],
            'approvedAt' => (int)$r['approved_at'], 'version' => (int)$r['version'],
            'contractId' => ($r['contract_id'] ?? null) === null ? null : (int)$r['contract_id'],
            'occurrences' => $occurrences];
    }
}
