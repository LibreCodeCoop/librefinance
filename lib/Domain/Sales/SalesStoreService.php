<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Sales;

use DomainException;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Security\ISecureRandom;

/**
 * Stores that send daily sales: the account of each payment method, category and total, and the
 * credentials that may send closings of that one store.
 */
final class SalesStoreService {
    private const STORES = 'lf_sales_stores';
    private const TOKENS = 'lf_sales_tokens';
    private const TOKEN_PREFIX = 'lfsales_';
    private const MAX_NAMES = 200;
    private const MAX_TOKENS = 10;
    /** Account classes each part of a closing may use. */
    private const CLASSES = ['methods' => ['asset'], 'categories' => ['revenue'],
        'discounts' => ['revenue', 'expense'], 'cancellations' => ['revenue', 'expense'], 'refunds' => ['revenue', 'expense'],
        'taxes' => ['liability', 'revenue'], 'tips' => ['liability', 'revenue'], 'shipping' => ['revenue', 'liability'],
        'paymentFees' => ['expense'], 'platformFees' => ['expense']];

    public function __construct(
        private AccessService $access,
        private WriteService $writer,
        private IDBConnection $db,
        private BusinessClock $clock,
        private ISecureRandom $random,
    ) {}

    /** @return array{stores:list<array<string,mixed>>} */
    public function list(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::STORES)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('name')->addOrderBy('id');
        $t = $this->db->getQueryBuilder();
        $t->select('id', 'store_id', 'name', 'created_at', 'last_used_at')->from(self::TOKENS)
            ->where($t->expr()->eq('space_id', $t->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($t->expr()->isNull('revoked_at'))->orderBy('id');
        $tokens = [];
        foreach ($t->executeQuery()->fetchAllAssociative() as $row) {
            $tokens[(int)$row['store_id']][] = ['id' => (int)$row['id'], 'name' => (string)$row['name'],
                'createdAt' => (int)$row['created_at'],
                'lastUsedAt' => $row['last_used_at'] === null ? null : (int)$row['last_used_at']];
        }
        return ['stores' => array_map(fn(array $row): array => $this->view($row, $tokens[(int)$row['id']] ?? []),
            $q->executeQuery()->fetchAllAssociative())];
    }

    /**
     * @param array<array-key,mixed> $roles
     * @param array<array-key,mixed> $methods
     * @param array<array-key,mixed> $categories
     * @return array<string,mixed>
     */
    public function create(int $spaceId, string $code, string $name, array $roles, array $methods, array $categories): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        [$code, $name] = [trim($code), $this->name($name, 120)];
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,39}$/D', $code) !== 1) {
            throw new DomainException('invalid_sales_store');
        }
        $mapping = $this->checkedMapping($spaceId, $roles, $methods, $categories);
        $now = $this->clock->timestamp();
        try {
            $this->writer->insert(self::STORES, ['space_id' => $spaceId, 'code' => $code, 'name' => $name, 'active' => 1,
                'mapping_json' => $mapping, 'version' => 1, 'created_by' => $this->access->uid(),
                'created_at' => $now, 'updated_at' => $now]);
        } catch (DbException $e) {
            throw $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION
                ? new DomainException('sales_store_code_conflict', previous: $e) : $e;
        }
        $id = (int)$this->db->lastInsertId('*PREFIX*' . self::STORES);
        $this->audit($spaceId, $id, 'created', $now);
        return $this->view($this->row($spaceId, $id), []);
    }

    /**
     * Save the name and mapping of a store. Its code never changes: the external system knows it.
     *
     * @param array<array-key,mixed> $roles
     * @param array<array-key,mixed> $methods
     * @param array<array-key,mixed> $categories
     * @return array<string,mixed>
     */
    public function update(int $spaceId, int $storeId, int $expectedVersion, string $name, bool $active,
        array $roles, array $methods, array $categories): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $this->row($spaceId, $storeId);
        $name = $this->name($name, 120);
        $mapping = $this->checkedMapping($spaceId, $roles, $methods, $categories);
        $now = $this->clock->timestamp();
        $q = $this->db->getQueryBuilder();
        $changed = $q->update(self::STORES)->set('name', $q->createNamedParameter($name))
            ->set('active', $q->createNamedParameter($active ? 1 : 0, IQueryBuilder::PARAM_INT))
            ->set('mapping_json', $q->createNamedParameter($mapping))
            ->set('version', $q->createNamedParameter($expectedVersion + 1, IQueryBuilder::PARAM_INT))
            ->set('updated_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($storeId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('version', $q->createNamedParameter($expectedVersion, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        if ($changed !== 1) {
            throw new DomainException('concurrent_change');
        }
        $this->audit($spaceId, $storeId, 'updated', $now);
        foreach ($this->list($spaceId)['stores'] as $store) {
            if ($store['id'] === $storeId) {
                return $store;
            }
        }
        throw new DomainException('sales_store_not_found');
    }

    /**
     * A credential for the external system. The secret is in this answer and nowhere else.
     *
     * @return array{id:int,name:string,token:string}
     */
    public function createToken(int $spaceId, int $storeId, string $name): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $this->row($spaceId, $storeId);
        $name = $this->name($name, 80);
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->count('id'))->from(self::TOKENS)
            ->where($q->expr()->eq('store_id', $q->createNamedParameter($storeId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('revoked_at'));
        if ((int)$q->executeQuery()->fetchOne() >= self::MAX_TOKENS) {
            throw new DomainException('sales_token_limit');
        }
        $token = self::TOKEN_PREFIX . $this->random->generate(48, ISecureRandom::CHAR_ALPHANUMERIC);
        $now = $this->clock->timestamp();
        $this->writer->insert(self::TOKENS, ['space_id' => $spaceId, 'store_id' => $storeId, 'name' => $name,
            'token_hash' => hash('sha256', $token), 'created_by' => $this->access->uid(), 'created_at' => $now]);
        $id = (int)$this->db->lastInsertId('*PREFIX*' . self::TOKENS);
        $this->audit($spaceId, $storeId, 'token_created', $now);
        return ['id' => $id, 'name' => $name, 'token' => $token];
    }

    /** @return array{id:int,revoked:bool} */
    public function revokeToken(int $spaceId, int $storeId, int $tokenId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $now = $this->clock->timestamp();
        $q = $this->db->getQueryBuilder();
        $changed = $q->update(self::TOKENS)->set('revoked_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($tokenId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('store_id', $q->createNamedParameter($storeId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('revoked_at'))->executeStatement();
        if ($changed !== 1) {
            throw new DomainException('sales_token_not_found');
        }
        $this->audit($spaceId, $storeId, 'token_revoked', $now);
        return ['id' => $tokenId, 'revoked' => true];
    }

    /**
     * The one store a credential may send closings of. A suspended environment gets the same answer as an unknown credential.
     *
     * @return array{spaceId:int,storeId:int,tokenId:int,code:string}
     */
    public function authenticate(string $token): array {
        $row = false;
        if (preg_match('/^' . self::TOKEN_PREFIX . '[A-Za-z0-9]{48}$/D', $token) === 1) {
            $q = $this->db->getQueryBuilder();
            $q->select('t.id', 't.store_id', 't.space_id', 's.code')->from(self::TOKENS, 't')
                ->innerJoin('t', self::STORES, 's', $q->expr()->andX(
                    $q->expr()->eq('s.id', 't.store_id'), $q->expr()->eq('s.space_id', 't.space_id')))
                ->innerJoin('t', 'lf_spaces', 'w', $q->expr()->eq('w.id', 't.space_id'))
                ->where($q->expr()->eq('t.token_hash', $q->createNamedParameter(hash('sha256', $token))))
                ->andWhere($q->expr()->isNull('t.revoked_at'))
                ->andWhere($q->expr()->eq('s.active', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('w.archived', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)));
            $row = $q->executeQuery()->fetchAssociative();
        }
        if ($row === false || !$this->access->isInService((int)$row['space_id'])) {
            throw new DomainException('sales_token_invalid');
        }
        $this->writer->update(self::TOKENS, ['last_used_at' => $this->clock->timestamp()], ['id' => (int)$row['id']]);
        return ['spaceId' => (int)$row['space_id'], 'storeId' => (int)$row['store_id'],
            'tokenId' => (int)$row['id'], 'code' => (string)$row['code']];
    }

    /** Hold the store until the transaction ends. */
    public function lock(int $spaceId, int $storeId): void {
        $this->writer->update(self::STORES, ['updated_at' => $this->clock->timestamp()], ['id' => $storeId, 'space_id' => $spaceId]);
    }

    /** @return ?array<string,mixed> */
    public function byCode(int $spaceId, string $code): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::STORES)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('code', $q->createNamedParameter($code)))
            ->andWhere($q->expr()->eq('active', $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @return array{roles:array<string,int>,methods:array<string,int>,categories:array<string,int>} */
    public function mapping(int $spaceId, int $storeId): array {
        return json_decode((string)$this->row($spaceId, $storeId)['mapping_json'], true, 8, JSON_THROW_ON_ERROR);
    }

    public function currency(int $spaceId): string {
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return (string)$q->executeQuery()->fetchOne();
    }

    /**
     * @param list<int> $accountIds
     * @return list<int> those that are cash or bank accounts
     */
    public function bankAccounts(int $spaceId, array $accountIds): array {
        return array_keys(array_filter($this->accounts($spaceId, $accountIds), static fn(array $a): bool => (bool)$a['is_bank']));
    }

    /**
     * @param array<array-key,mixed> $roles
     * @param array<array-key,mixed> $methods
     * @param array<array-key,mixed> $categories
     */
    private function checkedMapping(int $spaceId, array $roles, array $methods, array $categories): string {
        $mapping = ['roles' => $roles, 'methods' => $methods, 'categories' => $categories];
        if (array_diff(array_map(strval(...), array_keys($roles)), DailyClosing::ROLES) !== []) {
            throw new DomainException('invalid_sales_mapping');
        }
        $clean = ['roles' => [], 'methods' => [], 'categories' => []];
        foreach ($mapping as $kind => $names) {
            foreach ($names as $name => $accountId) {
                $name = trim((string)$name);
                if (!is_int($accountId) || $accountId < 1 || $name === '' || mb_strlen($name) > 40 || str_contains($name, '|')
                    || isset($clean[$kind][$name])) {
                    throw new DomainException('invalid_sales_mapping');
                }
                $clean[$kind][$name] = $accountId;
            }
            if (count($clean[$kind]) > self::MAX_NAMES) {
                throw new DomainException('invalid_sales_mapping');
            }
        }
        $accounts = $this->accounts($spaceId, array_merge(...array_map(array_values(...), array_values($clean))));
        $currency = $this->currency($spaceId);
        foreach ($clean as $kind => $names) {
            foreach ($names as $name => $accountId) {
                $account = $accounts[$accountId] ?? null;
                if ($account === null || !(bool)$account['active'] || $account['kind'] !== 'leaf' || $account['currency'] !== $currency
                    || !in_array($account['class'], self::CLASSES[$kind === 'roles' ? $name : $kind], true)) {
                    throw new DomainException('sales_account_incompatible');
                }
            }
        }
        return json_encode(array_map(static fn(array $names): object => (object)$names, $clean), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    private function accounts(int $spaceId, array $ids): array {
        $accounts = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'class', 'kind', 'active', 'is_bank', 'currency')->from('lf_accounts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $accounts[(int)$row['id']] = $row;
            }
        }
        return $accounts;
    }

    private function name(string $name, int $max): string {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > $max || preg_match('/[\x00-\x1F]/', $name) === 1) {
            throw new DomainException('invalid_sales_store');
        }
        return $name;
    }

    /** @return array<string,mixed> */
    private function row(int $spaceId, int $storeId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::STORES)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($storeId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: throw new DomainException('sales_store_not_found');
    }

    /**
     * @param array<string,mixed> $row
     * @param list<array<string,mixed>> $tokens
     * @return array<string,mixed>
     */
    private function view(array $row, array $tokens): array {
        $mapping = json_decode((string)$row['mapping_json'], true, 8, JSON_THROW_ON_ERROR);
        return ['id' => (int)$row['id'], 'code' => (string)$row['code'], 'name' => (string)$row['name'],
            'active' => (bool)$row['active'], 'version' => (int)$row['version'],
            // Objects even when empty, so the client always reads a map.
            'roles' => (object)$mapping['roles'], 'methods' => (object)$mapping['methods'],
            'categories' => (object)$mapping['categories'], 'tokens' => $tokens];
    }

    private function audit(int $spaceId, int $storeId, string $action, int $now): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(),
            'action' => 'sales_store.' . $action, 'entity' => 'sales_store', 'entity_id' => $storeId, 'occurred_at' => $now]);
    }
}
