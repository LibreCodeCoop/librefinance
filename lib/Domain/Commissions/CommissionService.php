<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Commissions;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Domain\Obligations\ObligationService;
use OCA\LibreFinance\Domain\Saas\FinancialCapabilities;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\PortalService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Commissions of each salesperson by month (docs/COMMISSIONS.md).
 *
 * An open month is calculated from the invoices and payments of now. Closing it stores every line
 * and creates one payable. A closed month never changes: a sale cancelled or a payment reversed
 * later comes back as a negative line in the next month that is closed.
 */
final class CommissionService {
    private const CLOSINGS = 'lf_commission_closings';
    private const LINES = 'lf_commission_lines';
    private const MAX_INVOICES = 20_000;
    private const CHUNK = 500;

    public function __construct(
        private FinanceApi $finance,
        private CommissionPlanService $plan,
        private ObligationService $obligations,
        private AccessService $access,
        private PortalService $portal,
        private WriteService $writer,
        private IDBConnection $db,
        private BusinessClock $clock,
    ) {}

    /**
     * Commissions of every salesperson in a month.
     *
     * @return array<string,mixed>
     */
    public function month(int $spaceId, string $month): array {
        $this->finance->requireModuleCapability($spaceId, CommissionPlanService::MODULE, 'commissions.read');
        $role = $this->access->requireFinancialCapability($spaceId, 'commissions.read');
        CommissionPlanService::month($month);
        return $this->header($spaceId, $month) + ['canClose' => $month < substr($this->clock->today($spaceId), 0, 7)
            && FinancialCapabilities::allows($role, 'commissions.manage'), 'people' => $this->results($spaceId, $month)];
    }

    /**
     * Commissions of the granted contact in a month, for the portal. Nobody else is in the answer.
     *
     * @return array<string,mixed>
     */
    public function portalMonth(int $spaceId, int $contactId, string $month): array {
        $this->portal->requireGrant($spaceId, $contactId);
        CommissionPlanService::month($month);
        return $this->header($spaceId, $month) + ['canClose' => false, 'people' => array_values(array_filter($this->results($spaceId, $month),
            static fn(array $person): bool => $person['contactId'] === $contactId))];
    }

    /** @return array{month:string,currency:string,currencyPrecision:int} */
    private function header(int $spaceId, string $month): array {
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $currency = (string)$q->executeQuery()->fetchOne();
        return ['month' => $month, 'currency' => $currency, 'currencyPrecision' => CurrencyMetadata::precision($currency)];
    }

    /** @return list<array<string,mixed>> */
    private function results(int $spaceId, string $month): array {
        $results = $this->named($spaceId, $this->closed($spaceId, $month)
            + ($this->isLater($spaceId, $month) ? [] : $this->open($spaceId, $month)), $this->plan->people($spaceId));
        usort($results, static fn(array $a, array $b): int => strcasecmp($a['label'], $b['label']));
        return $results;
    }

    /**
     * Close a month of one salesperson with the lines that were seen, and create the payable.
     *
     * @param string $value JSON of the field value
     * @return array<string,mixed> the month
     */
    public function close(int $spaceId, string $month, string $value, string $previewHash, string $dueOn): array {
        $this->finance->requireModuleCapability($spaceId, CommissionPlanService::MODULE, 'commissions.manage');
        CommissionPlanService::month($month);
        $today = $this->clock->today($spaceId);
        if ($month >= substr($today, 0, 7)) {
            throw new DomainException('commission_month_open');
        }
        $this->db->beginTransaction();
        try {
            $this->plan->lock($spaceId);
            $people = $this->plan->people($spaceId);
            if (isset($this->closed($spaceId, $month)[$value]) || $this->isLater($spaceId, $month, $value)) {
                throw new DomainException('commission_month_closed');
            }
            $open = $this->open($spaceId, $month);
            $person = $this->named($spaceId, array_intersect_key($open, [$value => true]), $people)[$value]
                ?? throw new DomainException('commission_nothing_to_close');
            if (!hash_equals($person['previewHash'], $previewHash)) {
                throw new DomainException('commission_preview_changed');
            }
            $now = $this->clock->timestamp();
            $this->writer->insert(self::CLOSINGS, ['space_id' => $spaceId, 'month' => $month, 'value_json' => $value,
                'value_hash' => hash('sha256', $value), 'label' => $person['label'], 'contact_id' => $person['contactId'],
                'carry_in_minor' => $person['carryInMinor'], 'lines_minor' => $person['linesMinor'],
                'closed_by' => $this->access->uid(), 'closed_at' => $now]);
            $closingId = (int)$this->db->lastInsertId('*PREFIX*' . self::CLOSINGS);
            foreach ($person['lines'] as $line) {
                $this->writer->insert(self::LINES, ['space_id' => $spaceId, 'closing_id' => $closingId, 'kind' => $line['kind'],
                    'source' => $line['source'], 'source_on' => $line['sourceOn'], 'invoice_id' => $line['invoiceId'],
                    'invoice_number' => $line['invoiceNumber'], 'line_no' => $line['lineNo'], 'product' => $line['product'],
                    'rule_id' => $line['ruleId'], 'basis' => $line['basis'], 'rate_bps' => $line['rateBps'],
                    'base_minor' => $line['baseMinor'], 'commission_minor' => $line['commissionMinor']]);
            }
            if ($person['payableMinor'] > 0) {
                if ($person['contactId'] === null) {
                    throw new DomainException('commission_person_required');
                }
                $payable = $this->obligations->create($spaceId, 'payable', 'Comissão ' . $month,
                    'COMISSAO-' . $month . '-' . $closingId, $person['payableMinor'], $today, $dueOn, $person['contactId']);
                $this->writer->update(self::CLOSINGS, ['obligation_id' => (int)$payable['id']], ['id' => $closingId]);
            }
            $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => 'commission.closed',
                'entity' => 'commission_closing', 'entity_id' => $closingId, 'occurred_at' => $now]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION
                ? new DomainException('commission_month_closed', previous: $e) : $e;
        }
        return $this->month($spaceId, $month);
    }

    /**
     * What each salesperson would get now, by the JSON of the field value.
     *
     * @return array<string,array<string,mixed>>
     */
    private function open(int $spaceId, string $month): array {
        $rules = $this->plan->rules($spaceId);
        $fieldId = $this->plan->fieldId($spaceId);
        $results = [];
        foreach ($this->carried($spaceId) as $value => $carry) {
            $results[$value] = ['carryInMinor' => $carry, 'lines' => []];
        }
        $recorded = $this->recorded($spaceId);
        // An item that was already commissioned keeps its basis, even if its salesperson changes later.
        $bases = [];
        foreach ($recorded as $line) {
            $bases[$line['invoiceId'] . '|' . $line['lineNo']] = $line['basis'];
        }
        if ($rules !== [] && $fieldId !== null) {
            $invoices = $this->invoices($spaceId, $fieldId, min(array_column($rules, 'startsMonth')) . '-01', $month . '-31');
            $payments = $this->payments($spaceId, $month . '-31');
            foreach ($this->items($spaceId, array_keys($invoices)) as $item) {
                $invoice = $invoices[$item['invoiceId']];
                $rule = CommissionRules::choose($rules, $invoice['value'], $item['product'], $invoice['issueOn']);
                if ($rule === null) {
                    continue;
                }
                $rule['basis'] = $bases[$item['invoiceId'] . '|' . $item['lineNo']] ?? $rule['basis'];
                $sources = $rule['basis'] === 'invoiced' ? ['inv:' . $item['invoiceId'] => [$invoice['issueOn'], $item['baseMinor']]] : [];
                foreach ($rule['basis'] === 'received' && $invoice['totalMinor'] > 0 ? $payments[$item['invoiceId']] ?? [] : [] as $payment) {
                    $sources['pay:' . $payment['id']] = [$payment['paidOn'],
                        CommissionRules::share($item['baseMinor'], $payment['amountMinor'], $invoice['totalMinor'])];
                }
                foreach ($sources as $source => [$on, $base]) {
                    // Commissioned before, maybe to another salesperson: never twice.
                    if (isset($recorded[$source . '|' . $item['lineNo']])) {
                        continue;
                    }
                    $value = CommissionPlanService::json($invoice['value']);
                    $results[$value] ??= ['carryInMinor' => 0, 'lines' => []];
                    $results[$value]['lines'][] = ['kind' => 'sale', 'source' => $source, 'sourceOn' => $on, 'invoiceId' => $item['invoiceId'],
                        'invoiceNumber' => $invoice['number'], 'lineNo' => $item['lineNo'], 'product' => $item['product'], 'ruleId' => $rule['id'],
                        'basis' => $rule['basis'], 'rateBps' => $rule['rateBps'], 'baseMinor' => $base,
                        'commissionMinor' => CommissionRules::commission($base, $rule['rateBps'])];
                }
            }
        }
        foreach ($this->undone($spaceId, $recorded) as $line) {
            $value = $line['value'];
            unset($line['value'], $line['taken']);
            $results[$value] ??= ['carryInMinor' => 0, 'lines' => []];
            $results[$value]['lines'][] = ['kind' => 'adjustment', 'baseMinor' => -$line['baseMinor'],
                'commissionMinor' => -$line['commissionMinor']] + $line;
        }
        $results = array_filter($results, static fn(array $r): bool => $r['lines'] !== [] || $r['carryInMinor'] !== 0);
        return array_map(static function (array $result): array {
            usort($result['lines'], static fn(array $a, array $b): int => [$a['sourceOn'], $a['invoiceNumber'], $a['lineNo'], $a['source']]
                <=> [$b['sourceOn'], $b['invoiceNumber'], $b['lineNo'], $b['source']]);
            return $result + ['status' => 'open', 'closingId' => null, 'linesMinor' => array_sum(array_column($result['lines'], 'commissionMinor')),
                'obligationId' => null, 'closedContactId' => null];
        }, $results);
    }

    /** @return array<string,array<string,mixed>> closed results of a month, by the JSON of the field value */
    private function closed(int $spaceId, string $month): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::CLOSINGS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('month', $q->createNamedParameter($month)));
        $results = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $l = $this->db->getQueryBuilder();
            $l->select('*')->from(self::LINES)
                ->where($l->expr()->eq('closing_id', $l->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))->orderBy('id');
            $results[(string)$row['value_json']] = ['status' => 'closed', 'closingId' => (int)$row['id'], 'label' => (string)$row['label'],
                'carryInMinor' => (int)$row['carry_in_minor'], 'linesMinor' => (int)$row['lines_minor'],
                'obligationId' => $row['obligation_id'] === null ? null : (int)$row['obligation_id'],
                'closedContactId' => $row['contact_id'] === null ? null : (int)$row['contact_id'],
                'lines' => array_map(self::line(...), $l->executeQuery()->fetchAllAssociative())];
        }
        return $results;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function line(array $row): array {
        return ['kind' => (string)$row['kind'], 'source' => (string)$row['source'], 'sourceOn' => (string)$row['source_on'],
            'invoiceId' => (int)$row['invoice_id'], 'invoiceNumber' => (string)$row['invoice_number'], 'lineNo' => (int)$row['line_no'],
            'product' => (string)$row['product'], 'ruleId' => (int)$row['rule_id'], 'basis' => (string)$row['basis'],
            'rateBps' => (int)$row['rate_bps'], 'baseMinor' => (int)$row['base_minor'], 'commissionMinor' => (int)$row['commission_minor']];
    }

    /**
     * Every sale line of closed months, by source and item, and whether it was already taken back.
     *
     * @return array<string,array<string,mixed>>
     */
    private function recorded(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('l.*', 'c.value_json')->from(self::LINES, 'l')->innerJoin('l', self::CLOSINGS, 'c', 'c.id = l.closing_id')
            ->where($q->expr()->eq('l.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->orderBy('l.id');
        $recorded = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $key = $row['source'] . '|' . $row['line_no'];
            if ($row['kind'] === 'sale') {
                $recorded[$key] = self::line($row) + ['value' => (string)$row['value_json'], 'taken' => false];
            } else {
                $recorded[$key]['taken'] = true;
            }
        }
        return $recorded;
    }

    /**
     * Closed sales whose invoice was cancelled or whose payment was reversed since.
     *
     * @param array<string,array<string,mixed>> $recorded
     * @return list<array<string,mixed>>
     */
    private function undone(int $spaceId, array $recorded): array {
        $waiting = array_filter($recorded, static fn(array $line): bool => !$line['taken']);
        $ids = ['inv' => [], 'pay' => []];
        foreach ($waiting as $line) {
            [$type, $id] = explode(':', $line['source']);
            $ids[$type][(int)$id] = true;
        }
        $live = [];
        foreach (['inv' => 'lfi_invoices', 'pay' => 'lfi_allocations'] as $type => $table) {
            foreach (array_chunk(array_keys($ids[$type]), self::CHUNK) as $chunk) {
                $q = $this->db->getQueryBuilder();
                $q->select('id')->from($table)
                    ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->in('id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
                if ($type === 'inv') {
                    $q->andWhere($q->expr()->in('status', $q->createNamedParameter(['issued', 'partially_paid', 'paid'], IQueryBuilder::PARAM_STR_ARRAY)));
                }
                foreach ($q->executeQuery()->fetchFirstColumn() as $id) {
                    $live[$type . ':' . $id] = true;
                }
            }
        }
        return array_values(array_filter($waiting, static fn(array $line): bool => !isset($live[$line['source']])));
    }

    /** @return array<string,int> negative results nobody was paid for, by salesperson, until a later closing absorbs them */
    private function carried(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('value_json', 'carry_in_minor', 'lines_minor')->from(self::CLOSINGS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->orderBy('month');
        $carried = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            // The last closing decides: it already took the balance of the ones before it.
            $carried[(string)$row['value_json']] = min(0, (int)$row['carry_in_minor'] + (int)$row['lines_minor']);
        }
        return $carried;
    }

    /** Whether a later month was closed, of this salesperson or of anyone. */
    private function isLater(int $spaceId, string $month, ?string $value = null): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from(self::CLOSINGS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('month', $q->createNamedParameter($month)))->setMaxResults(1);
        if ($value !== null) {
            $q->andWhere($q->expr()->eq('value_hash', $q->createNamedParameter(hash('sha256', $value))));
        }
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** @return array<int,array{number:string,issueOn:string,totalMinor:int,value:string|int}> */
    private function invoices(int $spaceId, int $fieldId, string $from, string $through): array {
        $q = $this->db->getQueryBuilder();
        $q->select('i.id', 'i.number', 'i.issue_on', 'i.total_minor', 'v.value_json')->from('lfi_invoices', 'i')
            ->innerJoin('i', 'lf_spaces', 's', $q->expr()->andX($q->expr()->eq('s.id', 'i.space_id'), $q->expr()->eq('s.currency', 'i.currency')))
            ->innerJoin('i', 'lf_custom_values', 'v', $q->expr()->andX(
                $q->expr()->eq('v.entity_id', 'i.id'), $q->expr()->eq('v.space_id', 'i.space_id'),
                $q->expr()->eq('v.entity_kind', $q->createNamedParameter('invoice')),
                $q->expr()->eq('v.field_id', $q->createNamedParameter($fieldId, IQueryBuilder::PARAM_INT))))
            ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('i.kind', $q->createNamedParameter('invoice')))
            ->andWhere($q->expr()->in('i.status', $q->createNamedParameter(['issued', 'partially_paid', 'paid'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->gte('i.issue_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('i.issue_on', $q->createNamedParameter($through)))
            ->orderBy('i.id')->setMaxResults(self::MAX_INVOICES + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        if (count($rows) > self::MAX_INVOICES) {
            throw new DomainException('report_scope_too_large');
        }
        $invoices = [];
        foreach ($rows as $row) {
            $value = json_decode((string)$row['value_json'], true);
            if (is_int($value) || (is_string($value) && $value !== '')) {
                $invoices[(int)$row['id']] = ['number' => (string)$row['number'], 'issueOn' => (string)$row['issue_on'],
                    'totalMinor' => (int)$row['total_minor'], 'value' => $value];
            }
        }
        return $invoices;
    }

    /**
     * @param list<int> $invoiceIds
     * @return iterable<array{invoiceId:int,lineNo:int,product:string,baseMinor:int}>
     */
    private function items(int $spaceId, array $invoiceIds): iterable {
        foreach (array_chunk($invoiceIds, self::CHUNK) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('invoice_id', 'line_no', 'description', 'base_minor')->from('lfi_invoice_lines')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('invoice_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($q->expr()->gt('base_minor', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
                ->orderBy('invoice_id')->addOrderBy('line_no');
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                yield ['invoiceId' => (int)$row['invoice_id'], 'lineNo' => (int)$row['line_no'],
                    'product' => (string)$row['description'], 'baseMinor' => (int)$row['base_minor']];
            }
        }
    }

    /** @return array<int,list<array{id:int,paidOn:string,amountMinor:int}>> live payments by invoice */
    private function payments(int $spaceId, string $through): array {
        $q = $this->db->getQueryBuilder();
        $q->select('a.id', 'a.invoice_id', 'a.amount_minor', 'j.effective_on')->from('lfi_allocations', 'a')
            ->innerJoin('a', 'lf_journals', 'j', $q->expr()->andX(
                $q->expr()->eq('j.id', 'a.journal_id'), $q->expr()->eq('j.space_id', 'a.space_id')))
            ->where($q->expr()->eq('a.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($through)))->orderBy('a.id');
        $payments = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $payments[(int)$row['invoice_id']][] = ['id' => (int)$row['id'], 'paidOn' => (string)$row['effective_on'],
                'amountMinor' => (int)$row['amount_minor']];
        }
        return $payments;
    }

    /**
     * Name each result, and add who is paid, the amount and the hash the closing must repeat.
     *
     * @param array<string,array<string,mixed>> $results
     * @param array<string,array{value:string|int,contactId:?int}> $people
     * @return array<string,array<string,mixed>>
     */
    private function named(int $spaceId, array $results, array $people): array {
        $contacts = [];
        foreach ($results as $json => &$result) {
            // A JSON of digits becomes an integer key.
            $json = (string)$json;
            $value = json_decode($json, true);
            $contact = $result['closedContactId'] ?? $people[$json]['contactId'] ?? (is_int($value) ? $value : null);
            $sum = $result['carryInMinor'] + $result['linesMinor'];
            $result = ['value' => $value, 'contactId' => $contact, 'payableMinor' => max(0, $sum), 'carryOutMinor' => min(0, $sum)] + $result;
            unset($result['closedContactId']);
            $contacts = [...$contacts, ...array_filter([$contact, is_int($value) ? $value : null])];
        }
        unset($result);
        $names = [];
        foreach (array_chunk(array_values(array_unique($contacts)), self::CHUNK) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'name')->from('lf_contacts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $names += array_column($q->executeQuery()->fetchAllAssociative(), 'name', 'id');
        }
        foreach ($results as &$result) {
            $result['label'] ??= is_int($result['value']) ? (string)($names[$result['value']] ?? '#' . $result['value']) : $result['value'];
            $result['contactName'] = $result['contactId'] === null ? null : ($names[$result['contactId']] ?? null);
            $result['previewHash'] = $result['status'] === 'closed' ? '' : hash('sha256',
                json_encode([$result['contactId'], $result['carryInMinor'], $result['lines']], JSON_THROW_ON_ERROR));
        }
        return $results;
    }
}
