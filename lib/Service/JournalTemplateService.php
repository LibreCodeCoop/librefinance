<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\JournalEntryLines;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Entries of several lines typed by a person, and the templates that fill them in.
 *
 * A template is only a starting point: using it posts nothing, and changing or deleting it never touches an
 * entry made from it. The ledger checks accounts, period, balance and permission of every entry.
 */
final class JournalTemplateService {
    private const MAX_TEMPLATES = 200;

    public function __construct(
        private AccessService $access,
        private LedgerService $ledger,
        private WriteService $write,
        private IDBConnection $db,
    ) {}

    /**
     * @param array<array-key,mixed> $lines
     * @param array<string,mixed> $customFields
     * @return array{id:int,replayed:bool}
     */
    public function post(int $spaceId, string $date, string $memo, array $lines, string $operationKey, ?int $categoryId,
        array $customFields = []): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $posted = $this->ledger->postJournal($spaceId, $date, $memo, $operationKey, JournalEntryLines::legs($lines), $categoryId, $customFields);
        return ['id' => (int)$posted['id'], 'replayed' => (bool)($posted['replayed'] ?? false)];
    }

    /** @return array{templates:list<array<string,mixed>>} */
    public function list(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfj_templates')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('name', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults(self::MAX_TEMPLATES);
        return ['templates' => array_map(self::present(...), $q->executeQuery()->fetchAllAssociative())];
    }

    /**
     * @param array<array-key,mixed> $lines
     * @return array<string,mixed>
     */
    public function create(int $spaceId, string $name, string $memo, array $lines): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $values = $this->values($spaceId, $name, $memo, $lines);
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->count('*'))->from('lfj_templates')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if ((int)$q->executeQuery()->fetchOne() >= self::MAX_TEMPLATES) {
            throw new DomainException('entry_template_limit');
        }
        $this->write->insert('lfj_templates', $values + ['space_id' => $spaceId, 'revision' => 1]);
        return $this->find($spaceId, (int)$this->db->lastInsertId('*PREFIX*lfj_templates'));
    }

    /**
     * @param array<array-key,mixed> $lines
     * @return array<string,mixed>
     */
    public function update(int $spaceId, int $templateId, int $expectedRevision, string $name, string $memo, array $lines): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $this->find($spaceId, $templateId);
        $values = $this->values($spaceId, $name, $memo, $lines);
        $q = $this->db->getQueryBuilder();
        $q->update('lfj_templates')->set('revision', $q->createNamedParameter($expectedRevision + 1, IQueryBuilder::PARAM_INT));
        foreach ($values as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, match (true) {
                $value === null => IQueryBuilder::PARAM_NULL, is_int($value) => IQueryBuilder::PARAM_INT, default => IQueryBuilder::PARAM_STR,
            }));
        }
        $this->onlyRevision($q, $spaceId, $templateId, $expectedRevision);
        return $this->find($spaceId, $templateId);
    }

    /** @return array{id:int,deleted:bool} */
    public function delete(int $spaceId, int $templateId, int $expectedRevision): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $this->find($spaceId, $templateId);
        $q = $this->db->getQueryBuilder();
        $q->delete('lfj_templates');
        $this->onlyRevision($q, $spaceId, $templateId, $expectedRevision);
        return ['id' => $templateId, 'deleted' => true];
    }

    private function onlyRevision(IQueryBuilder $q, int $spaceId, int $templateId, int $expectedRevision): void {
        $q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('revision', $q->createNamedParameter($expectedRevision, IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() !== 1) {
            throw new DomainException('concurrent_change');
        }
    }

    /**
     * @param array<array-key,mixed> $lines
     * @return array<string,mixed>
     */
    private function values(int $spaceId, string $name, string $memo, array $lines): array {
        $name = trim($name);
        $memo = trim($memo);
        foreach ([[$name, 120, 'invalid_name'], [$memo, 255, 'invalid_memo']] as [$text, $max, $error]) {
            if (preg_match('//u', $text) !== 1 || mb_strlen($text) > $max || preg_match('/[\x00-\x1F\x7F]/', $text) === 1) {
                throw new DomainException($error);
            }
        }
        if ($name === '') {
            throw new DomainException('invalid_name');
        }
        $lines = JournalEntryLines::template($lines);
        $ids = array_values(array_unique(array_column($lines, 'accountId')));
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->count('*'))->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        if ((int)$q->executeQuery()->fetchOne() !== count($ids)) {
            throw new DomainException('account_not_found');
        }
        return ['name' => $name, 'memo' => $memo === '' ? null : $memo, 'entry_lines' => json_encode($lines, JSON_THROW_ON_ERROR),
            'updated_by' => $this->access->uid(), 'updated_at' => time()];
    }

    /** @return array<string,mixed> */
    private function find(int $spaceId, int $templateId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfj_templates')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)));
        return self::present($q->executeQuery()->fetchAssociative() ?: throw new DomainException('entry_template_not_found'));
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function present(array $row): array {
        return ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'memo' => (string)$row['memo'],
            'lines' => json_decode((string)$row['entry_lines'], true, 8, JSON_THROW_ON_ERROR), 'revision' => (int)$row['revision']];
    }
}
