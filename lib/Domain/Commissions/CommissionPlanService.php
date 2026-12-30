<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Commissions;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\CustomFieldService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * How commissions are calculated: the invoice field that says who sold, the percentage rules and,
 * for each salesperson, the contact that is paid.
 */
final class CommissionPlanService {
    public const MODULE = 'librefinance_invoicing';
    private const SETTINGS = 'lf_commission_settings';
    private const PEOPLE = 'lf_commission_people';
    private const RULES = 'lf_commission_rules';
    private const MAX_RULES = 500;

    public function __construct(
        private FinanceApi $finance,
        private AccessService $access,
        private CustomFieldService $fields,
        private WriteService $writer,
        private IDBConnection $db,
        private BusinessClock $clock,
    ) {}

    /** @return array<string,mixed> */
    public function get(int $spaceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'commissions.read');
        $field = $this->field($spaceId);
        return ['fieldId' => $field['id'] ?? null, 'fieldLabel' => $field['label'] ?? null, 'fieldType' => $field['type'] ?? null,
            'options' => $field['options'] ?? [], 'lastClosedMonth' => $this->lastClosedMonth($spaceId),
            'rules' => $this->rules($spaceId),
            'people' => array_values($this->people($spaceId))];
    }

    /**
     * Choose the field. Closed months name their salespeople by it, so it stays after the first closing.
     *
     * @return array<string,mixed>
     */
    public function chooseField(int $spaceId, int $fieldId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'commissions.manage');
        if ($this->lastClosedMonth($spaceId) !== null && $this->fieldId($spaceId) !== $fieldId) {
            throw new DomainException('commission_field_in_use');
        }
        $this->requireField($spaceId, $fieldId);
        $values = ['field_id' => $fieldId, 'updated_by' => $this->access->uid(), 'updated_at' => $this->clock->timestamp()];
        if ($this->fieldId($spaceId) === null) {
            $this->writer->insert(self::SETTINGS, ['space_id' => $spaceId] + $values);
        } else {
            $this->writer->update(self::SETTINGS, $values, ['space_id' => $spaceId]);
        }
        $this->audit($spaceId, $fieldId, 'field_chosen');
        return $this->get($spaceId);
    }

    /**
     * @param string $value JSON of the field value that names the salesperson
     * @return array<string,mixed>
     */
    public function savePerson(int $spaceId, string $value, ?int $contactId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'commissions.manage');
        $typed = $this->value($spaceId, $value);
        if ($contactId !== null) {
            $this->finance->requireActiveContact($spaceId, self::MODULE, $contactId);
        }
        $json = self::json($typed);
        $values = ['contact_id' => $contactId, 'updated_by' => $this->access->uid(), 'updated_at' => $this->clock->timestamp()];
        $key = ['space_id' => $spaceId, 'value_hash' => hash('sha256', $json)];
        if (isset($this->people($spaceId)[$json])) {
            $this->writer->update(self::PEOPLE, $values, $key);
        } else {
            $this->writer->insert(self::PEOPLE, $key + ['value_json' => $json] + $values);
        }
        $this->audit($spaceId, 0, 'person_saved');
        return $this->get($spaceId);
    }

    /** @return array<string,mixed> */
    public function addRule(int $spaceId, ?string $value, ?string $product, string $basis, int $rateBps, string $startsMonth): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'commissions.manage');
        $typed = $value === null ? null : $this->value($spaceId, $value);
        $product = trim($product ?? '') === '' ? null : trim((string)$product);
        if (!in_array($basis, ['invoiced', 'received'], true) || ($product !== null && mb_strlen($product) > 255)) {
            throw new DomainException('invalid_commission_rule');
        }
        if ($this->fieldId($spaceId) === null) {
            throw new DomainException('commission_field_required');
        }
        CommissionRules::commission(0, $rateBps);
        self::month($startsMonth);
        $this->db->beginTransaction();
        try {
            $this->lock($spaceId);
            $this->requireOpen($spaceId, $startsMonth);
            if (count($this->rules($spaceId)) >= self::MAX_RULES) {
                throw new DomainException('commission_rule_limit');
            }
            $this->writer->insert(self::RULES, ['space_id' => $spaceId, 'value_json' => $typed === null ? null : self::json($typed),
                'product' => $product, 'basis' => $basis, 'rate_bps' => $rateBps, 'starts_month' => $startsMonth,
                'created_by' => $this->access->uid(), 'created_at' => $this->clock->timestamp()]);
            $this->audit($spaceId, (int)$this->db->lastInsertId('*PREFIX*' . self::RULES), 'rule_added');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->get($spaceId);
    }

    /**
     * Stop a rule after a month. It keeps deciding about invoices issued until then.
     *
     * @return array<string,mixed>
     */
    public function endRule(int $spaceId, int $ruleId, string $endsMonth): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'commissions.manage');
        self::month($endsMonth);
        $this->db->beginTransaction();
        try {
            $this->lock($spaceId);
            $rule = array_column($this->rules($spaceId), null, 'id')[$ruleId] ?? throw new DomainException('commission_rule_not_found');
            // Ending it inside a closed month, or reviving it there, would change what was already paid.
            $this->requireOpen($spaceId, self::next($endsMonth));
            if ($rule['endsMonth'] !== null) {
                throw new DomainException('commission_rule_ended');
            }
            $this->writer->update(self::RULES, ['ends_month' => $endsMonth], ['id' => $ruleId, 'space_id' => $spaceId]);
            $this->audit($spaceId, $ruleId, 'rule_ended');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->get($spaceId);
    }

    /** Hold the plan of the workspace until the transaction ends. */
    public function lock(int $spaceId): void {
        $this->writer->update(self::SETTINGS, ['updated_at' => $this->clock->timestamp()], ['space_id' => $spaceId]);
    }

    public function fieldId(int $spaceId): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('field_id')->from(self::SETTINGS)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $id = $q->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /** @return list<array{id:int,value:string|int|null,product:?string,basis:string,rateBps:int,startsMonth:string,endsMonth:?string}> */
    public function rules(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::RULES)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->orderBy('id');
        return array_map(static fn(array $row): array => ['id' => (int)$row['id'],
            'value' => $row['value_json'] === null ? null : json_decode((string)$row['value_json'], true),
            'product' => $row['product'] === null ? null : (string)$row['product'], 'basis' => (string)$row['basis'],
            'rateBps' => (int)$row['rate_bps'], 'startsMonth' => (string)$row['starts_month'],
            'endsMonth' => $row['ends_month'] === null ? null : (string)$row['ends_month']], $q->executeQuery()->fetchAllAssociative());
    }

    /** @return array<string,array{value:string|int,contactId:?int}> by the JSON of the value */
    public function people(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('value_json', 'contact_id')->from(self::PEOPLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->orderBy('id');
        $people = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $people[(string)$row['value_json']] = ['value' => json_decode((string)$row['value_json'], true),
                'contactId' => $row['contact_id'] === null ? null : (int)$row['contact_id']];
        }
        return $people;
    }

    public function lastClosedMonth(int $spaceId): ?string {
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->max('month'))->from('lf_commission_closings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $month = $q->executeQuery()->fetchOne();
        return $month === false || $month === null ? null : (string)$month;
    }

    public static function json(string|int $value): string {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    public static function month(string $month): void {
        if (preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D', $month) !== 1) {
            throw new DomainException('invalid_month');
        }
    }

    public static function next(string $month): string {
        return (new \DateTimeImmutable($month . '-01'))->modify('+1 month')->format('Y-m');
    }

    private function requireOpen(int $spaceId, string $month): void {
        $closed = $this->lastClosedMonth($spaceId);
        if ($closed !== null && $month <= $closed) {
            throw new DomainException('commission_month_closed');
        }
    }

    /** The value in the type of the chosen field. */
    private function value(int $spaceId, string $json): string|int {
        $field = $this->field($spaceId) ?? throw new DomainException('commission_field_required');
        $value = json_decode($json, true);
        if ($field['type'] === 'contact' ? !is_int($value) || $value < 1 : !is_string($value) || trim($value) === '' || mb_strlen($value) > 80) {
            throw new DomainException('invalid_commission_person');
        }
        return $value;
    }

    /** @return ?array<string,mixed> */
    private function field(int $spaceId): ?array {
        $id = $this->fieldId($spaceId);
        foreach ($id === null ? [] : $this->fields->list($spaceId, 'invoice')['fields'] as $field) {
            if ($field['id'] === $id) {
                return $field;
            }
        }
        return null;
    }

    private function requireField(int $spaceId, int $fieldId): void {
        foreach ($this->fields->list($spaceId, 'invoice')['fields'] as $field) {
            if ($field['id'] === $fieldId && $field['active'] && in_array($field['type'], ['select', 'contact'], true)) {
                return;
            }
        }
        throw new DomainException('custom_field_not_found');
    }

    private function audit(int $spaceId, int $entityId, string $action): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => 'commission.' . $action,
            'entity' => 'commission_plan', 'entity_id' => $entityId, 'occurred_at' => $this->clock->timestamp()]);
    }
}
