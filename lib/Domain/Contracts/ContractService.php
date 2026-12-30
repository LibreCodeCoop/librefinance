<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Contracts;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\RecurringInvoiceTemplateService;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Customer and supplier contracts linked to one recurring invoice or bill (docs/CONTRACTS.md).
 *
 * Every change appends a version with the whole contract, its author and its date; versions are
 * never updated. The contract never writes a document, a journal entry or a payment: the recurring
 * template does, under its own rules, and one period keeps one occurrence through every amendment.
 */
final class ContractService {
    private const MODULE = 'librefinance_invoicing';
    private const TABLE = 'lfi_contracts';
    private const VERSIONS = 'lfi_contract_versions';
    private const PAGE = 50;
    private const STATUSES = ['draft', 'active', 'suspended', 'ended'];

    public function __construct(
        private FinanceApi $finance,
        private RecurringInvoiceTemplateService $recurring,
        private AccessService $access,
        private WriteService $writer,
        private IDBConnection $db,
        private BusinessClock $clock,
    ) {}

    /** @return array<string,mixed> */
    public function list(int $spaceId, string $status = '', string $kind = '', bool $expiring = false,
        int $afterId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        if (($status !== '' && !in_array($status, self::STATUSES, true))
            || ($kind !== '' && !isset(ContractTerms::KINDS[$kind]))) {
            throw new DomainException('invalid_contract');
        }
        $today = $this->clock->today($spaceId);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(self::PAGE + 1);
        if ($status !== '') {
            $q->andWhere($q->expr()->eq('status', $q->createNamedParameter($status)));
        }
        if ($kind !== '') {
            $q->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)));
        }
        if ($expiring) {
            $q->andWhere($q->expr()->in('status', $q->createNamedParameter(['active', 'suspended'], IQueryBuilder::PARAM_STR_ARRAY)))
                ->andWhere($q->expr()->lte('notice_on', $q->createNamedParameter($today)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE;
        return ['contracts' => $this->present($spaceId, array_slice($rows, 0, self::PAGE), $today),
            'nextAfterId' => $more ? (int)$rows[self::PAGE - 1]['id'] : null];
    }

    /** @return array<string,mixed> */
    public function get(int $spaceId, int $contractId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $row = $this->find($spaceId, $contractId);
        return $this->detail($spaceId, $row);
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function create(int $spaceId, array $in): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $details = ContractTerms::details($in);
        $terms = ContractTerms::billing($in['terms'] ?? null, $details['startsOn'], $details['endsOn']);
        $this->requireParty($spaceId, $details);
        $now = $this->clock->timestamp();
        return $this->atomic(function () use ($spaceId, $details, $terms, $now): int {
            $this->writer->insert(self::TABLE, self::columns($details, $terms) + ['space_id' => $spaceId,
                'status' => 'draft', 'version' => 1, 'created_by' => $this->access->uid(),
                'created_at' => $now, 'updated_at' => $now]);
            $id = (int)$this->db->lastInsertId('*PREFIX*' . self::TABLE);
            $this->record($spaceId, $id, 1, 'created', $details['startsOn'], $now);
            return $id;
        }, $spaceId);
    }

    /**
     * A draft can change in full. Once active, the parties, dates and billing terms only change
     * through an amendment; the title, notes, responsible person and renewal stay editable.
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function update(int $spaceId, int $contractId, int $expectedVersion, array $in): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $row = $this->find($spaceId, $contractId);
        $details = ContractTerms::details($in);
        $draft = $row['status'] === 'draft';
        if ($draft) {
            $terms = ContractTerms::billing($in['terms'] ?? null, $details['startsOn'], $details['endsOn']);
            $this->requireParty($spaceId, $details);
        } else {
            $terms = self::termsOf($row);
            foreach (self::agreed($row) as $key => $value) {
                if ($details[$key] !== $value) {
                    throw new DomainException('contract_terms_locked');
                }
            }
        }
        $now = $this->clock->timestamp();
        return $this->atomic(function () use ($spaceId, $contractId, $expectedVersion, $row, $details, $terms, $now): int {
            $this->change($spaceId, $row, $expectedVersion, self::columns($details, $terms), 'edited',
                $this->clock->today($spaceId), $now);
            return $contractId;
        }, $spaceId);
    }

    /**
     * Dates and amounts the draft would bill once active. Writes nothing.
     *
     * @return array<string,mixed>
     */
    public function previewBilling(int $spaceId, int $contractId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $row = $this->find($spaceId, $contractId);
        self::requireStatus($row, ['draft']);
        $terms = self::termsOf($row);
        if ($terms === null) {
            return ['currency' => $this->finance->currency($spaceId, self::MODULE), 'complete' => true,
                'occurrences' => [], 'totalMinor' => 0];
        }
        $preview = $this->recurring->preview($spaceId, ContractTerms::recurrence(self::detailsOf($row), $terms));
        return ['currency' => $preview['currency'], 'complete' => $preview['complete'],
            'occurrences' => array_map(static fn(array $o): array => ['index' => (int)$o['index'],
                'issueOn' => $o['issueOn'], 'dueOn' => $o['dueOn'], 'totalMinor' => $o['totalMinor']],
                $preview['occurrences']),
            'totalMinor' => $preview['totalMinor']];
    }

    /**
     * Make a draft active: approve exactly the reviewed billing, or take over a recurring template
     * that already bills this party. A contract without billing terms becomes active on its own.
     *
     * @param list<mixed> $approvedIssueOn
     * @param list<mixed> $approvedTotalsMinor
     * @return array<string,mixed>
     */
    public function activate(int $spaceId, int $contractId, int $expectedVersion, array $approvedIssueOn,
        array $approvedTotalsMinor, ?int $templateId = null): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $row = $this->find($spaceId, $contractId);
        self::requireStatus($row, ['draft']);
        $details = self::detailsOf($row);
        $terms = self::termsOf($row);
        $this->requireParty($spaceId, $details);
        $now = $this->clock->timestamp();
        return $this->atomic(function () use ($spaceId, $contractId, $expectedVersion, $approvedIssueOn,
            $approvedTotalsMinor, $templateId, $row, $details, $terms, $now): int {
            $columns = ['status' => 'active'];
            // Take the contract first: a second request finds another version and bills nothing.
            $this->claim($spaceId, $row, $expectedVersion);
            if ($templateId !== null) {
                $template = $this->recurring->attachToContract($spaceId, $templateId, $contractId,
                    ContractTerms::documentKind($details['kind']), $details['contactId']);
                $columns['terms_json'] = self::json(self::termsOfTemplate($template, $details));
            } elseif ($terms !== null) {
                $this->recurring->approve($spaceId, 'contract-' . $contractId . '-' . bin2hex(random_bytes(8)),
                    ContractTerms::recurrence($details, $terms), $approvedIssueOn, $approvedTotalsMinor, $contractId);
            }
            $this->change($spaceId, $row, $expectedVersion, $columns, 'activated', $this->clock->today($spaceId), $now, true);
            return $contractId;
        }, $spaceId);
    }

    /**
     * What an amendment does to the periods still open. Writes nothing.
     *
     * @param array<string,mixed> $in effectiveOn, lines or percent, dueDays, endsOn (with changeEnd)
     * @return array<string,mixed>
     */
    public function previewAmendment(int $spaceId, int $contractId, array $in): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $row = $this->find($spaceId, $contractId);
        $a = $this->amendment($row, $in);
        $template = $this->template($spaceId, $contractId);
        $plan = $template === null || $a['terms'] === null ? ['changes' => [], 'alreadyCreated' => []]
            : $this->recurring->planChange($spaceId, (int)$template['id'], $a['effectiveOn'], $a['terms']['lines'],
                $a['terms']['dueDays'], $a['end']);
        return ['currency' => $this->finance->currency($spaceId, self::MODULE), 'effectiveOn' => $a['effectiveOn'],
            'endsOn' => $a['endsOn'], 'lines' => $a['terms']['lines'] ?? [], 'dueDays' => $a['terms']['dueDays'] ?? 0,
            'changes' => $plan['changes'], 'alreadyCreated' => $plan['alreadyCreated']];
    }

    /**
     * Record an amendment that matches the reviewed preview. Documents already created, issued
     * invoices and posted entries never change.
     *
     * @param array<string,mixed> $in
     * @param list<mixed> $approvedIssueOn
     * @param list<mixed> $approvedTotalsMinor
     * @return array<string,mixed>
     */
    public function amend(int $spaceId, int $contractId, int $expectedVersion, array $in, string $reason,
        array $approvedIssueOn, array $approvedTotalsMinor): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $row = $this->find($spaceId, $contractId);
        $a = $this->amendment($row, $in);
        $reason = self::reason($reason, true);
        $index = trim((string)($in['indexName'] ?? ''));
        if (mb_strlen($index) > 60) {
            throw new DomainException('invalid_contract');
        }
        $now = $this->clock->timestamp();
        return $this->atomic(function () use ($spaceId, $contractId, $expectedVersion, $row, $a, $reason, $index,
            $approvedIssueOn, $approvedTotalsMinor, $now): int {
            $this->claim($spaceId, $row, $expectedVersion);
            $template = $this->template($spaceId, $contractId);
            if ($template !== null && $a['terms'] !== null) {
                $this->recurring->applyChange($spaceId, (int)$template['id'], $a['effectiveOn'], $a['terms']['lines'],
                    $a['terms']['dueDays'], $a['end'], $approvedIssueOn, $approvedTotalsMinor);
            } elseif ($approvedIssueOn !== [] || $approvedTotalsMinor !== []) {
                throw new DomainException('preview_changed');
            }
            $this->change($spaceId, $row, $expectedVersion, ['ends_on' => $a['endsOn'],
                'notice_on' => ContractTerms::noticeOn($a['endsOn'], (int)$row['notice_days']),
                'terms_json' => $a['terms'] === null ? null : self::json($a['terms'])],
                'amended', $a['effectiveOn'], $now, true, $reason, $index === '' ? null : $index, $a['percent']);
            return $contractId;
        }, $spaceId);
    }

    /** @return array<string,mixed> */
    public function suspend(int $spaceId, int $contractId, int $expectedVersion, string $reason): array {
        return $this->transition($spaceId, $contractId, $expectedVersion, $reason, 'suspended');
    }

    /** @return array<string,mixed> */
    public function resume(int $spaceId, int $contractId, int $expectedVersion, string $reason): array {
        return $this->transition($spaceId, $contractId, $expectedVersion, $reason, 'resumed');
    }

    /** @return array<string,mixed> */
    public function end(int $spaceId, int $contractId, int $expectedVersion, string $reason): array {
        return $this->transition($spaceId, $contractId, $expectedVersion, $reason, 'ended');
    }

    /** @return array<string,mixed> */
    private function transition(int $spaceId, int $contractId, int $expectedVersion, string $reason, string $action): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $row = $this->find($spaceId, $contractId);
        self::requireStatus($row, ['suspended' => ['active'], 'resumed' => ['suspended'],
            'ended' => ['draft', 'active', 'suspended']][$action]);
        $reason = self::reason($reason, $action !== 'resumed');
        $today = $this->clock->today($spaceId);
        $now = $this->clock->timestamp();
        return $this->atomic(function () use ($spaceId, $contractId, $expectedVersion, $row, $reason, $action, $today, $now): int {
            $this->claim($spaceId, $row, $expectedVersion);
            $template = $this->template($spaceId, $contractId);
            $columns = ['status' => $action === 'resumed' ? 'active' : $action, 'suspended_on' => null];
            if ($action === 'suspended') {
                $columns['suspended_on'] = $today;
            }
            if ($action === 'ended' && ($row['ends_on'] === null || (string)$row['ends_on'] > $today)) {
                $columns['ends_on'] = max($today, (string)$row['starts_on']);
                $columns['notice_on'] = null;
            }
            if ($template !== null && $template['status'] !== 'stopped') {
                $id = (int)$template['id'];
                if ($action === 'suspended') {
                    $this->recurring->pause($spaceId, $id, true);
                } elseif ($action === 'ended') {
                    $this->recurring->stop($spaceId, $id, true);
                } else {
                    // The days the contract was suspended are not billed afterwards.
                    $this->recurring->skipPeriods($spaceId, $id, (string)$row['suspended_on'], $today);
                    $this->recurring->resume($spaceId, $id, true);
                }
            }
            $this->change($spaceId, $row, $expectedVersion, $columns, $action, $today, $now, true, $reason);
            return $contractId;
        }, $spaceId);
    }

    /**
     * The terms after an amendment.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $in
     * @return array{effectiveOn:string,endsOn:?string,end:array{untilOn:?string}|null,terms:?array<string,mixed>,percent:?string}
     */
    private function amendment(array $row, array $in): array {
        self::requireStatus($row, ['active']);
        $effectiveOn = (string)($in['effectiveOn'] ?? '');
        ContractTerms::assertDate($effectiveOn);
        if ($effectiveOn < (string)$row['starts_on']) {
            throw new DomainException('invalid_contract_period');
        }
        $endsOn = $row['ends_on'] === null ? null : (string)$row['ends_on'];
        $end = null;
        if (($in['changeEnd'] ?? false) === true) {
            [, $endsOn] = ContractTerms::period((string)$row['starts_on'], $in['endsOn'] ?? null);
            if ($endsOn !== null && $endsOn < $effectiveOn) {
                throw new DomainException('invalid_contract_period');
            }
            if ($endsOn !== ($row['ends_on'] === null ? null : (string)$row['ends_on'])) {
                $end = ['untilOn' => $endsOn];
            }
        }
        $terms = self::termsOf($row);
        $percent = trim((string)($in['percent'] ?? ''));
        $lines = $in['lines'] ?? null;
        $changed = $end !== null;
        if ($terms === null) {
            if ($percent !== '' || $lines !== null || isset($in['dueDays'])) {
                throw new DomainException('contract_without_billing');
            }
        } else {
            if ($percent !== '' && $lines !== null) {
                throw new DomainException('invalid_contract');
            }
            $new = $terms;
            if ($percent !== '') {
                $new['lines'] = ContractTerms::adjust($terms['lines'], $percent);
            } elseif ($lines !== null) {
                $new['lines'] = array_values($lines);
                if ($new['lines'] === []) {
                    throw new DomainException('invalid_invoice_lines');
                }
            }
            if (isset($in['dueDays'])) {
                $new['dueDays'] = (int)$in['dueDays'];
            }
            $changed = $changed || $new !== $terms;
            $terms = $new;
        }
        if (!$changed) {
            throw new DomainException('contract_unchanged');
        }
        return ['effectiveOn' => $effectiveOn, 'endsOn' => $endsOn, 'end' => $end, 'terms' => $terms,
            'percent' => $percent === '' ? null : $percent];
    }

    /** @param array<string,mixed> $details */
    private function requireParty(int $spaceId, array $details): void {
        $this->finance->requireActiveContact($spaceId, self::MODULE, (int)$details['contactId'],
            ContractTerms::documentKind((string)$details['kind']));
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $statuses
     */
    private static function requireStatus(array $row, array $statuses): void {
        if (!in_array($row['status'], $statuses, true)) {
            throw new DomainException('contract_status_conflict');
        }
    }

    private static function reason(string $reason, bool $required): ?string {
        $reason = trim($reason);
        if (($required && $reason === '') || mb_strlen($reason) > 500) {
            throw new DomainException('contract_reason_required');
        }
        return $reason === '' ? null : $reason;
    }

    /**
     * @param callable():int $write
     * @return array<string,mixed>
     */
    private function atomic(callable $write, int $spaceId): array {
        $this->db->beginTransaction();
        try {
            $id = $write();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('contract_number_conflict', previous: $e);
            }
            throw $e;
        }
        return $this->detail($spaceId, $this->find($spaceId, $id));
    }

    /**
     * First write of a change: the row lock that puts concurrent changes in line.
     *
     * @param array<string,mixed> $row
     */
    private function claim(int $spaceId, array $row, int $expectedVersion): void {
        $q = $this->db->getQueryBuilder();
        $claimed = $q->update(self::TABLE)
            ->set('version', $q->createNamedParameter($expectedVersion + 1, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('version', $q->createNamedParameter($expectedVersion, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter((string)$row['status'])))
            ->executeStatement();
        if ($claimed !== 1 || (int)$row['version'] !== $expectedVersion) {
            throw new DomainException('concurrent_change');
        }
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,scalar|null> $columns
     */
    private function change(int $spaceId, array $row, int $expectedVersion, array $columns, string $action,
        string $effectiveOn, int $now, bool $claimed = false, ?string $reason = null, ?string $index = null,
        ?string $percent = null): void {
        if (!$claimed) {
            $this->claim($spaceId, $row, $expectedVersion);
        }
        $this->writer->update(self::TABLE, $columns + ['updated_at' => $now],
            ['id' => (int)$row['id'], 'space_id' => $spaceId]);
        $this->record($spaceId, (int)$row['id'], $expectedVersion + 1, $action, $effectiveOn, $now, $reason, $index, $percent);
    }

    /** Append the version: the whole contract as it is now, who changed it and when. */
    private function record(int $spaceId, int $contractId, int $version, string $action, string $effectiveOn, int $now,
        ?string $reason = null, ?string $index = null, ?string $percent = null): void {
        $row = $this->find($spaceId, $contractId);
        $uid = $this->access->uid();
        $this->writer->insert(self::VERSIONS, ['space_id' => $spaceId, 'contract_id' => $contractId,
            'version_no' => $version, 'action' => $action, 'effective_on' => $effectiveOn, 'reason' => $reason,
            'index_name' => $index, 'percent' => $percent,
            'snapshot_json' => self::json(['status' => (string)$row['status'], 'details' => self::detailsOf($row),
                'terms' => self::termsOf($row)]),
            'actor_uid' => $uid, 'created_at' => $now]);
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $uid,
            'action' => 'contract.' . $action, 'entity' => 'contract', 'entity_id' => $contractId, 'occurred_at' => $now]);
    }

    /** @return array<string,mixed> */
    private function find(int $spaceId, int $contractId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('id', $q->createNamedParameter($contractId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? throw new DomainException('contract_not_found') : $row;
    }

    /** @return array<string,mixed>|null */
    private function template(int $spaceId, int $contractId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'status')->from('lfi_rec_templates')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contract_id', $q->createNamedParameter($contractId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /**
     * @param array<string,mixed> $details
     * @param array<string,mixed>|null $terms
     * @return array<string,scalar|null>
     */
    private static function columns(array $details, ?array $terms): array {
        return ['kind' => $details['kind'], 'number' => $details['number'], 'contact_id' => $details['contactId'],
            'title' => $details['title'], 'notes' => $details['notes'], 'responsible' => $details['responsible'],
            'starts_on' => $details['startsOn'], 'ends_on' => $details['endsOn'], 'renewal' => $details['renewal'],
            'notice_days' => $details['noticeDays'],
            'notice_on' => ContractTerms::noticeOn($details['endsOn'], $details['noticeDays']),
            'terms_json' => $terms === null ? null : self::json($terms)];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function agreed(array $row): array {
        return array_intersect_key(self::detailsOf($row), array_flip(['kind', 'number', 'contactId', 'startsOn', 'endsOn']));
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function detailsOf(array $row): array {
        return ['kind' => (string)$row['kind'], 'number' => (string)$row['number'],
            'contactId' => (int)$row['contact_id'], 'title' => (string)$row['title'],
            'notes' => $row['notes'] === null ? null : (string)$row['notes'],
            'responsible' => $row['responsible'] === null ? null : (string)$row['responsible'],
            'startsOn' => (string)$row['starts_on'],
            'endsOn' => $row['ends_on'] === null ? null : (string)$row['ends_on'],
            'renewal' => (string)$row['renewal'], 'noticeDays' => (int)$row['notice_days']];
    }

    /** @param array<string,mixed> $row @return array<string,mixed>|null */
    private static function termsOf(array $row): ?array {
        return $row['terms_json'] === null ? null : json_decode((string)$row['terms_json'], true, 16, JSON_THROW_ON_ERROR);
    }

    /**
     * Terms of a template that already existed. Its open dates must fit the period of the contract.
     *
     * @param array<string,mixed> $template
     * @param array<string,mixed> $details
     * @return array<string,mixed>
     */
    private static function termsOfTemplate(array $template, array $details): array {
        $rule = $template['rule'];
        $dates = array_column(array_filter($template['occurrences'],
            static fn(array $o): bool => $o['status'] !== 'cancelled'), 'issueOn');
        $last = $dates === [] ? $template['startOn'] : max($dates);
        if ($template['startOn'] < $details['startsOn'] || ($details['endsOn'] !== null
            && ($last > $details['endsOn'] || $template['scheduledThrough'] !== null))) {
            throw new DomainException('contract_recurrence_period');
        }
        return ['country' => $template['country'], 'region' => $template['region'], 'lines' => $template['lines'],
            'firstIssueOn' => $template['startOn'], 'frequency' => $rule['frequency'], 'interval' => $rule['interval'],
            'endOfMonth' => $rule['endOfMonth'], 'dueDays' => $template['dueDays'], 'leadDays' => $rule['leadDays'],
            'autoIssue' => $template['autoIssue']];
    }

    private static function json(mixed $value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function detail(int $spaceId, array $row): array {
        $id = (int)$row['id'];
        $contract = $this->present($spaceId, [$row], $this->clock->today($spaceId))[0];
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::VERSIONS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contract_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->orderBy('version_no', 'DESC');
        $versions = array_map(static function (array $v): array {
            $snapshot = json_decode((string)$v['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
            return ['version' => (int)$v['version_no'], 'action' => (string)$v['action'],
                'effectiveOn' => (string)$v['effective_on'], 'reason' => $v['reason'] === null ? null : (string)$v['reason'],
                'indexName' => $v['index_name'] === null ? null : (string)$v['index_name'],
                'percent' => $v['percent'] === null ? null : (string)$v['percent'],
                'author' => (string)$v['actor_uid'], 'createdAt' => (int)$v['created_at'],
                'status' => $snapshot['status'], 'details' => $snapshot['details'], 'terms' => $snapshot['terms']];
        }, $q->executeQuery()->fetchAllAssociative());
        $q = $this->db->getQueryBuilder();
        $q->select('o.occurrence_index', 'o.issue_on', 'o.due_on', 'o.status', 'o.expected_total_minor', 'o.blocked_reason')
            ->addSelect('o.invoice_id', 'i.number', 'i.total_minor', 'i.paid_minor')
            ->selectAlias('i.status', 'document_status')
            ->from('lfi_rec_occurrences', 'o')
            ->innerJoin('o', 'lfi_rec_templates', 't', 't.id = o.template_id')
            ->leftJoin('o', 'lfi_invoices', 'i', 'i.id = o.invoice_id AND i.space_id = o.space_id')
            ->where($q->expr()->eq('t.contract_id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('t.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('o.occurrence_index', 'ASC');
        $periods = array_map(static fn(array $o): array => ['index' => (int)$o['occurrence_index'],
            'issueOn' => (string)$o['issue_on'], 'dueOn' => (string)$o['due_on'], 'status' => (string)$o['status'],
            'agreedMinor' => (int)$o['expected_total_minor'],
            'blockedReason' => $o['blocked_reason'] === null ? null : (string)$o['blocked_reason'],
            'document' => $o['invoice_id'] === null || $o['number'] === null ? null : [
                'id' => (int)$o['invoice_id'], 'number' => (string)$o['number'], 'status' => (string)$o['document_status'],
                'totalMinor' => (int)$o['total_minor'], 'paidMinor' => (int)$o['paid_minor']]],
            $q->executeQuery()->fetchAllAssociative());
        return ['contract' => $contract, 'periods' => $periods, 'versions' => $versions];
    }

    /**
     * Contracts with their totals, read from the linked documents and never stored.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function present(int $spaceId, array $rows, string $today): array {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $totals = $this->totals($spaceId, $ids);
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'name')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter(
                array_values(array_unique(array_map(static fn(array $r): int => (int)$r['contact_id'], $rows))),
                IQueryBuilder::PARAM_INT_ARRAY)));
        $names = array_column($q->executeQuery()->fetchAllAssociative(), 'name', 'id');
        $currency = $this->finance->currency($spaceId, self::MODULE);
        return array_map(static function (array $r) use ($totals, $names, $currency, $today): array {
            $live = in_array($r['status'], ['active', 'suspended'], true);
            $noticeOn = $r['notice_on'] === null ? null : (string)$r['notice_on'];
            return ['id' => (int)$r['id'], 'status' => (string)$r['status'], 'version' => (int)$r['version'],
                'contactName' => (string)($names[(int)$r['contact_id']] ?? ''), 'currency' => $currency,
                'noticeOn' => $noticeOn, 'needsAttention' => $live && $noticeOn !== null && $noticeOn <= $today,
                'expired' => $live && $r['ends_on'] !== null && (string)$r['ends_on'] < $today,
                'suspendedOn' => $r['suspended_on'] === null ? null : (string)$r['suspended_on'],
                'terms' => self::termsOf($r), 'totals' => $totals[(int)$r['id']]] + self::detailsOf($r);
        }, $rows);
    }

    /**
     * agreed: approved total of the periods not cancelled, complete only when the contract has an end.
     * invoiced and paid: issued documents only; drafts are apart and cancelled documents never count.
     *
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    private function totals(int $spaceId, array $ids): array {
        $out = array_fill_keys($ids, ['templateId' => null, 'periodMinor' => null, 'agreedMinor' => 0,
            'agreedThrough' => null, 'invoicedMinor' => 0, 'paidMinor' => 0, 'openMinor' => 0, 'draftMinor' => 0,
            'nextIssueOn' => null]);
        $q = $this->db->getQueryBuilder();
        $q->select('t.id', 't.contract_id', 't.next_index', 't.materialized_through', 't.status', 'o.issue_on',
            'o.expected_total_minor', 'o.invoice_id', 'i.total_minor', 'i.paid_minor')
            ->selectAlias('o.status', 'period_status')->selectAlias('i.status', 'document_status')
            ->from('lfi_rec_templates', 't')
            ->leftJoin('t', 'lfi_rec_occurrences', 'o', 'o.template_id = t.id')
            ->leftJoin('o', 'lfi_invoices', 'i', 'i.id = o.invoice_id AND i.space_id = o.space_id')
            ->where($q->expr()->eq('t.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('t.contract_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('o.occurrence_index', 'ASC');
        $result = $q->executeQuery();
        while (($r = $result->fetchAssociative()) !== false) {
            $sum = &$out[(int)$r['contract_id']];
            $sum['templateId'] = (int)$r['id'];
            if ((int)$r['next_index'] > 0 && $r['status'] !== 'stopped') {
                // Without an end only the periods scheduled so far have an amount.
                $sum['agreedThrough'] = $r['materialized_through'] === null ? null : (string)$r['materialized_through'];
            }
            if ($r['issue_on'] === null || $r['period_status'] === 'cancelled') {
                continue;
            }
            $sum['agreedMinor'] = self::add($sum['agreedMinor'], (int)$r['expected_total_minor']);
            if ($r['invoice_id'] === null) {
                if ($sum['nextIssueOn'] === null) {
                    $sum['nextIssueOn'] = (string)$r['issue_on'];
                    $sum['periodMinor'] = (int)$r['expected_total_minor'];
                }
            } elseif (in_array($r['document_status'], ['issued', 'partially_paid', 'paid'], true)) {
                $sum['invoicedMinor'] = self::add($sum['invoicedMinor'], (int)$r['total_minor']);
                $sum['paidMinor'] = self::add($sum['paidMinor'], (int)$r['paid_minor']);
                $sum['openMinor'] = $sum['invoicedMinor'] - $sum['paidMinor'];
            } elseif ($r['document_status'] === 'draft') {
                $sum['draftMinor'] = self::add($sum['draftMinor'], (int)$r['total_minor']);
            }
        }
        unset($sum);
        $result->closeCursor();
        return $out;
    }

    private static function add(int $a, int $b): int {
        if (($b > 0 && $a > PHP_INT_MAX - $b) || ($b < 0 && $a < PHP_INT_MIN - $b)) {
            throw new DomainException('money_overflow');
        }
        return $a + $b;
    }
}
