<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * Rules that suggest how to record a statement line. A suggestion is computed when a person opens a pending
 * line and is stored nowhere: recording and matching stay in StatementRecordingService and BankingService, so
 * a rule never posts, matches or changes what was already reviewed.
 */
final class BankRuleService {
    private const MODULE = 'librefinance_banking';
    public const MAX_RULES = 200;
    /** Most recent lines a draft is tried on. */
    public const TEST_LINES = 1000;
    private const TEST_SAMPLE = 20;

    public function __construct(
        private FinanceApi $finance,
        private IDBConnection $db,
        private WriteService $write,
        private IUserSession $session,
    ) {}

    /** @return array{rules:list<array<string,mixed>>} in the order they are tried */
    public function list(int $spaceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        return ['rules' => array_map(self::view(...), $this->rows($spaceId))];
    }

    /** @return array<string,mixed> */
    public function create(int $spaceId, array $input): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.manage');
        $values = $this->values($spaceId, $input);
        if (count($this->rows($spaceId)) >= self::MAX_RULES) {
            throw new DomainException('bank_rule_limit');
        }
        $now = time();
        $this->write->insert('lfb_rules', $values + ['space_id' => $spaceId,
            'created_by' => $this->session->getUser()?->getUID() ?? '', 'created_at' => $now, 'updated_at' => $now]);
        return self::view($this->require($spaceId, (int)$this->db->lastInsertId('*PREFIX*lfb_rules')));
    }

    /** @return array<string,mixed> */
    public function update(int $spaceId, int $ruleId, array $input): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.manage');
        $this->require($spaceId, $ruleId);
        $this->write->update('lfb_rules', $this->values($spaceId, $input) + ['updated_at' => time()],
            ['space_id' => $spaceId, 'id' => $ruleId]);
        return self::view($this->require($spaceId, $ruleId));
    }

    /** @return array{id:int,deleted:bool} */
    public function delete(int $spaceId, int $ruleId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.manage');
        $this->require($spaceId, $ruleId);
        $q = $this->db->getQueryBuilder();
        $q->delete('lfb_rules')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($ruleId, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
        return ['id' => $ruleId, 'deleted' => true];
    }

    /**
     * Try conditions, saved or not, on the most recent lines, with the category each reviewed line really got.
     *
     * @return array{scanned:int,matched:int,lines:list<array<string,mixed>>}
     */
    public function test(int $spaceId, array $input): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        $rule = self::conditions($input);
        $q = $this->db->getQueryBuilder();
        $q->select('t.id', 't.bank_account_id', 't.booking_date', 't.amount_minor', 't.description', 't.counterparty',
            't.status', 'c.name AS category')
            ->from('lfb_transactions', 't')
            ->leftJoin('t', 'lf_journals', 'j', $q->expr()->andX(
                $q->expr()->eq('j.id', 't.matched_journal_id'), $q->expr()->eq('j.space_id', 't.space_id')))
            ->leftJoin('j', 'lf_categories', 'c', $q->expr()->andX(
                $q->expr()->eq('c.id', 'j.category_id'), $q->expr()->eq('c.space_id', 'j.space_id')))
            ->where($q->expr()->eq('t.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('t.booking_date', 'DESC')->addOrderBy('t.id', 'DESC')->setMaxResults(self::TEST_LINES);
        $scanned = $matched = 0;
        $lines = [];
        $result = $q->executeQuery();
        while (($row = $result->fetchAssociative()) !== false) {
            ++$scanned;
            if (!$rule->matches((int)$row['bank_account_id'], (int)$row['amount_minor'], (string)$row['description'],
                (string)$row['counterparty'])) {
                continue;
            }
            if (++$matched <= self::TEST_SAMPLE) {
                $lines[] = ['id' => (int)$row['id'], 'date' => (string)$row['booking_date'],
                    'accountId' => (int)$row['bank_account_id'], 'amountMinor' => (int)$row['amount_minor'],
                    'description' => (string)$row['description'], 'reviewed' => $row['status'] === 'matched',
                    'category' => $row['category'] === null ? null : (string)$row['category']];
            }
        }
        $result->closeCursor();
        return ['scanned' => $scanned, 'matched' => $matched, 'lines' => $lines];
    }

    /**
     * What the first rule that fits this pending line suggests, and which rule that is.
     *
     * @return array{suggestion:?array<string,mixed>}
     */
    public function suggest(int $spaceId, int $transactionId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        $q = $this->db->getQueryBuilder();
        $q->select('bank_account_id', 'amount_minor', 'description', 'counterparty', 'status')->from('lfb_transactions')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)));
        $line = $q->executeQuery()->fetchAssociative();
        if ($line === false) {
            throw new DomainException('bank_transaction_not_found');
        }
        if ($line['status'] !== 'pending') {
            return ['suggestion' => null];
        }
        foreach ($this->rows($spaceId) as $row) {
            if (!(bool)$row['active'] || !self::stored($row)->matches((int)$line['bank_account_id'],
                (int)$line['amount_minor'], (string)$line['description'], (string)$line['counterparty'])) {
                continue;
            }
            $category = $row['category_id'] === null ? null : $this->category($spaceId, (int)$row['category_id']);
            $contact = $row['contact_id'] === null ? null : $this->name($spaceId, 'lf_contacts', (int)$row['contact_id']);
            if ($category === null && $contact === null) {
                continue; // What it suggested no longer exists: the next rule may still help.
            }
            return ['suggestion' => [
                'ruleId' => (int)$row['id'], 'ruleName' => (string)$row['name'],
                'categoryId' => $category === null ? null : (int)$row['category_id'], 'categoryName' => $category,
                'contactId' => $contact === null ? null : (int)$row['contact_id'], 'contactName' => $contact,
                'obligationId' => $contact === null ? null
                    : $this->document($spaceId, (int)$row['contact_id'], (int)$line['amount_minor']),
            ]];
        }
        return ['suggestion' => null];
    }

    /** The only open bill of the contact with exactly this amount left; two of them are for a person to choose. */
    private function document(int $spaceId, int $contactId, int $amountMinor): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lfob_obligations')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter($amountMinor > 0 ? 'receivable' : 'payable')))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(['open', 'partial'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->eq($q->createFunction('amount_minor - paid_minor'),
                $q->createNamedParameter(abs($amountMinor), IQueryBuilder::PARAM_INT)))
            ->setMaxResults(2);
        $found = $q->executeQuery()->fetchAllAssociative();
        return count($found) === 1 ? (int)$found[0]['id'] : null;
    }

    /** @return array<string,scalar|null> */
    private function values(int $spaceId, array $input): array {
        $rule = self::conditions($input);
        $name = trim((string)($input['name'] ?? ''));
        $position = (int)($input['position'] ?? 0);
        if ($name === '' || mb_strlen($name) > 120 || preg_match('/\p{Cc}/u', $name) !== 0
            || $position < 0 || $position > 9999) {
            throw new DomainException('invalid_bank_rule');
        }
        $categoryId = $input['categoryId'] ?? null;
        $contactId = $input['contactId'] ?? null;
        if ($categoryId === null && $contactId === null) {
            throw new DomainException('bank_rule_without_suggestion');
        }
        // Every reference is looked up inside this workspace, so a rule never points outside it.
        if ($rule->accountId !== null) {
            $this->finance->requireBankAccount($spaceId, self::MODULE, $rule->accountId);
        }
        if ($categoryId !== null && $this->category($spaceId, $categoryId) === null) {
            throw new DomainException('category_not_found');
        }
        if ($contactId !== null && $this->name($spaceId, 'lf_contacts', $contactId) === null) {
            throw new DomainException('contact_not_found');
        }
        return ['name' => $name, 'active' => (bool)($input['active'] ?? true), 'position' => $position,
            'match_text' => $rule->text === '' ? null : $rule->text, 'direction' => $rule->direction,
            'bank_account_id' => $rule->accountId, 'amount_min' => $rule->amountMin, 'amount_max' => $rule->amountMax,
            'category_id' => $categoryId, 'contact_id' => $contactId];
    }

    private static function conditions(array $input): BankRule {
        return new BankRule((string)($input['text'] ?? ''), (string)($input['direction'] ?? 'any'),
            $input['bankAccountId'] ?? null, $input['amountMin'] ?? null, $input['amountMax'] ?? null);
    }

    private static function stored(array $row): BankRule {
        $int = static fn(mixed $value): ?int => $value === null ? null : (int)$value;
        return new BankRule((string)$row['match_text'], (string)$row['direction'], $int($row['bank_account_id']),
            $int($row['amount_min']), $int($row['amount_max']));
    }

    private function category(int $spaceId, int $id): ?string {
        return $this->name($spaceId, 'lf_categories', $id, true);
    }

    private function name(int $spaceId, string $table, int $id, bool $activeOnly = false): ?string {
        $q = $this->db->getQueryBuilder();
        $q->select('name')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        if ($activeOnly) {
            $q->andWhere($q->expr()->eq('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        }
        $name = $q->executeQuery()->fetchOne();
        return $name === false ? null : (string)$name;
    }

    /** @return list<array<string,mixed>> */
    private function rows(int $spaceId, ?int $ruleId = null): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfb_rules')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('position', 'ASC')->addOrderBy('id', 'ASC');
        if ($ruleId !== null) {
            $q->andWhere($q->expr()->eq('id', $q->createNamedParameter($ruleId, IQueryBuilder::PARAM_INT)));
        }
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @return array<string,mixed> */
    private function require(int $spaceId, int $ruleId): array {
        return $this->rows($spaceId, $ruleId)[0] ?? throw new DomainException('bank_rule_not_found');
    }

    /** @return array<string,mixed> */
    private static function view(array $row): array {
        $int = static fn(string $column): ?int => $row[$column] === null ? null : (int)$row[$column];
        return ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'active' => (bool)$row['active'],
            'position' => (int)$row['position'], 'text' => (string)$row['match_text'],
            'direction' => (string)$row['direction'], 'bankAccountId' => $int('bank_account_id'),
            'amountMin' => $int('amount_min'), 'amountMax' => $int('amount_max'),
            'categoryId' => $int('category_id'), 'contactId' => $int('contact_id')];
    }
}
