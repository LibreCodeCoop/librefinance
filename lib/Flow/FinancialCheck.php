<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Flow;

use OCA\LibreFinance\PublicAPI\Events\FinancialEvent;
use OCP\IL10N;
use OCP\WorkflowEngine\ICheck;
use OCP\WorkflowEngine\IEntity;
use OCP\WorkflowEngine\IEntityCheck;

/** A condition of a Flow rule about one field of the event: one value, or several separated by commas. */
abstract class FinancialCheck implements ICheck, IEntityCheck {
    private ?FinancialEvent $event = null;

    public function __construct(private IL10N $l) {}

    abstract protected function field(FinancialEvent $event): string;

    abstract protected function accepts(string $value): bool;

    public function setEntitySubject(IEntity $entity, $subject): void {
        $this->event = $subject instanceof FinancialEvent ? $subject : null;
    }

    public function executeCheck($operator, $value): bool {
        // Without an event there is nothing to compare: the rule does not run, whatever the operator.
        return $this->event !== null
            && in_array($this->field($this->event), self::values((string)$value), true) === ($operator === 'is');
    }

    public function validateCheck($operator, $value): void {
        $values = self::values((string)$value);
        if (!in_array($operator, ['is', '!is'], true) || $values === []
            || array_filter($values, fn(string $v): bool => !$this->accepts($v)) !== []) {
            throw new \UnexpectedValueException($this->l->t('The given value is invalid'));
        }
    }

    public function supportedEntities(): array {
        return [FinancialRecord::class];
    }

    public function isAvailableForScope(int $scope): bool {
        return true;
    }

    /** @return list<string> */
    private static function values(string $value): array {
        return array_values(array_filter(array_map(trim(...), explode(',', $value)), static fn(string $v): bool => $v !== ''));
    }
}
