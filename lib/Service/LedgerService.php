<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccountHierarchy;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCP\DB\Exception as DatabaseException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class LedgerService {
    private const MAX_MINOR = 9000000000000;

    public function __construct(private IDBConnection $db,
        private WriteService $writer, private AccessService $access,
        private JournalClaimService $claims, private CategoryService $categories,
        private CustomFieldService $customFields,
        private PaymentMethodService $paymentMethods,
        private AccountReferenceGuard $accountGuard) {}

    /**
     * Bank identifiers are structured for future connectors, not login secrets.
     * All details are optional because cashboxes and international banking
     * formats do not share one mandatory identifier.
     * @return array<string,string|null>
     */
    private static function normalizeBankDetails(array $values, bool $isBank): array {
        if (!$isBank && $values !== []) {
            throw new DomainException('bank_details_not_applicable');
        }
        $names = [
            'institutionName' => ['institution_name', 150],
            'institutionCode' => ['institution_code', 40],
            'branchNumber' => ['branch_number', 40],
            'accountNumber' => ['account_number', 70],
            'accountType' => ['account_type', 32],
            'iban' => ['iban', 34],
            'swiftBic' => ['swift_bic', 11],
        ];
        foreach ($values as $key => $value) {
            if (!isset($names[$key]) || !is_string($value)) {
                throw new DomainException('invalid_bank_details');
            }
        }
        $result = [];
        foreach ($names as $key => [$column, $limit]) {
            if (!array_key_exists($key, $values)) continue;
            $value = trim($values[$key]);
            if (mb_strlen($value) > $limit || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                throw new DomainException('invalid_bank_details');
            }
            if ($key === 'iban' && $value !== '' && !preg_match('/^[A-Z0-9]{5,34}$/i', $value)) {
                throw new DomainException('invalid_bank_details');
            }
            if ($key === 'swiftBic' && $value !== '' && !preg_match('/^[A-Z0-9]{8}([A-Z0-9]{3})?$/i', $value)) {
                throw new DomainException('invalid_bank_details');
            }
            $result[$column] = $value === '' ? null : $value;
        }
        return $result;
    }

    /** @return array<int, array<string, mixed>> */
    public function accounts(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        $qb = $this->db->getQueryBuilder();
        // One statement: account rows and per-account balances share a single
        // snapshot, so a rollup never mixes two committed tree states.
        $spaceParam = $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT);
        $qb->select('a.id', 'a.code', 'a.name', 'a.class', 'a.currency', 'a.is_bank', 'a.active', 'a.institution_name',
            'a.institution_code', 'a.branch_number', 'a.account_number', 'a.account_type', 'a.iban', 'a.swift_bic',
            'a.logo_version', 'a.kind', 'a.parent_id')
            ->from('lf_accounts', 'a')
            ->where($qb->expr()->eq('a.space_id', $spaceParam))
            ->orderBy('a.code', 'ASC');
        $postings = $qb->getTableName('lf_postings');
        $sqlite = $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE;
        if ($sqlite) {
            // SQLite raises "integer overflow" for SUM() before PHP sees a row, and TOTAL()
            // is floating point. Sum exact base-1e9 high/low parts instead (SQLite integer
            // division and modulo truncate toward zero, so both parts share the sign); each
            // part sum stays far inside the 64-bit range. Same statement, same snapshot.
            $qb->selectAlias($qb->createFunction('(SELECT COALESCE(SUM(p.amount_minor / 1000000000), 0) FROM ' . $postings . ' p'
                . ' WHERE p.account_id = a.id AND p.space_id = ' . $spaceParam . ')'), 'bal_hi')
                ->selectAlias($qb->createFunction('(SELECT COALESCE(SUM(p.amount_minor % 1000000000), 0) FROM ' . $postings . ' p'
                    . ' WHERE p.account_id = a.id AND p.space_id = ' . $spaceParam . ')'), 'bal_lo');
        } else {
            $qb->selectAlias($qb->createFunction('(SELECT COALESCE(SUM(p.amount_minor), 0) FROM ' . $postings . ' p'
                . ' WHERE p.account_id = a.id AND p.space_id = ' . $spaceParam . ')'), 'balance_minor');
        }
        $accounts = $qb->executeQuery()->fetchAllAssociative();
        if ($sqlite) {
            foreach ($accounts as &$row) {
                $h = (int)$row['bal_hi'];
                $l = (int)$row['bal_lo'];
                unset($row['bal_hi'], $row['bal_lo']);
                $h += intdiv($l, 1000000000);
                $l -= intdiv($l, 1000000000) * 1000000000;
                if ($h > 0 && $l < 0) {
                    $h--;
                    $l += 1000000000;
                } elseif ($h < 0 && $l > 0) {
                    $h++;
                    $l -= 1000000000;
                }
                // Exact decimal text; the shared normalization below narrows it to an
                // integer when in range and keeps exact parts otherwise.
                $row['balance_minor'] = (($h < 0 || $l < 0) ? '-' : '')
                    . ($h === 0 ? (string)abs($l) : (string)abs($h) . str_pad((string)abs($l), 9, '0', STR_PAD_LEFT));
            }
            unset($row);
        }
        /** @var array<int, array{int,int}> $overParts exact [high, low] base-1e9 parts of out-of-range leaf balances */
        $overParts = [];
        foreach ($accounts as &$account) {
            $account['id'] = (int)$account['id'];
            $account['is_bank'] = (bool)$account['is_bank'];
            $account['active'] = (bool)$account['active'];
            $account['kind'] = (string)($account['kind'] ?? '') === AccountHierarchy::KIND_GROUP
                ? AccountHierarchy::KIND_GROUP : AccountHierarchy::KIND_LEAF;
            $account['parent_id'] = $account['parent_id'] === null ? null : (int)$account['parent_id'];
            // A leaf balance outside the PHP integer range (PostgreSQL SUM returns an
            // exact numeric) stays exact in split parts for the rollups. The legacy
            // integer field then carries PHP_INT_MAX/PHP_INT_MIN explicitly, and the
            // row's rollup_minor is null with the exact decimal in rollup_minor_exact.
            if (!is_int($account['balance_minor'])) {
                $rawBalance = (string)$account['balance_minor'];
                if (!preg_match('/^([+-]?)0*(\d+?)(?:\.0+)?$/', $rawBalance, $m)) {
                    throw new DomainException('balance_overflow');
                }
                $digits = $m[2];
                $negative = $m[1] === '-' && $digits !== '0';
                $normalized = ($negative ? '-' : '') . $digits;
                if ($normalized === (string)(int)$normalized) {
                    $account['balance_minor'] = (int)$normalized;
                } else {
                    if (strlen($digits) > 27) {
                        throw new DomainException('balance_overflow');
                    }
                    $sign = $negative ? -1 : 1;
                    $overParts[$account['id']] = [
                        $sign * (strlen($digits) > 9 ? (int)substr($digits, 0, -9) : 0),
                        $sign * (int)substr($digits, -9),
                    ];
                    $account['balance_minor'] = $negative ? PHP_INT_MIN : PHP_INT_MAX;
                }
            }
            $account = [...$account, ...CurrencyMetadata::readMetadata((string)$account['currency'])];
        }
        unset($account);
        // Group rollups: only postable leaves contribute, each once per ancestor,
        // so a parent and its children are never double counted. Exact integers.
        $parentOf = [];
        foreach ($accounts as $account) {
            $parentOf[$account['id']] = $account['parent_id'];
        }
        // Exact accumulation: each balance is split into a high and low part in base
        // 1e9, so intermediate sums never overflow; the range is checked only on the
        // completed total (an offsetting later leaf must not cause a false overflow).
        $base = 1000000000;
        $high = [];
        $low = [];
        $addParts = static function (array &$high, array &$low, int $id, int $h, int $l): void {
            $high[$id] += $h;
            $low[$id] += $l;
        };
        foreach ($accounts as $account) {
            $high[$account['id']] = 0;
            $low[$account['id']] = 0;
        }
        foreach ($accounts as $account) {
            if ($account['kind'] !== AccountHierarchy::KIND_LEAF) {
                continue;
            }
            if (isset($overParts[$account['id']])) {
                [$bh, $bl] = $overParts[$account['id']];
            } else {
                $bh = intdiv($account['balance_minor'], $base);
                $bl = $account['balance_minor'] - $bh * $base;
            }
            $addParts($high, $low, $account['id'], $bh, $bl);
            if ($bh === 0 && $bl === 0) {
                continue;
            }
            $seen = [$account['id'] => true];
            $cursor = $account['parent_id'];
            while ($cursor !== null && array_key_exists($cursor, $parentOf)) {
                if (isset($seen[$cursor])) {
                    break;
                }
                $seen[$cursor] = true;
                $addParts($high, $low, $cursor, $bh, $bl);
                $cursor = $parentOf[$cursor];
            }
        }
        $rollups = [];
        foreach ($accounts as $account) {
            $h = $high[$account['id']];
            $l = $low[$account['id']];
            $h += intdiv($l, $base);
            $l -= intdiv($l, $base) * $base;
            if ($h > 0 && $l < 0) {
                $h--;
                $l += $base;
            } elseif ($h < 0 && $l > 0) {
                $h++;
                $l -= $base;
            }
            $maxHigh = intdiv(PHP_INT_MAX, $base);
            $overflow = $h > $maxHigh || $h < -$maxHigh;
            if (!$overflow) {
                $scaled = $h * $base;
                $overflow = ($h > 0 && $l > PHP_INT_MAX - $scaled) || ($h < 0 && $l < PHP_INT_MIN - $scaled);
            }
            if ($overflow) {
                // The overflow stays local to this row: the exact decimal text is kept
                // and the numeric rollup is unavailable (null); other rows are unaffected.
                $sign = ($h < 0 || $l < 0) ? '-' : '';
                $exact = $h === 0
                    ? (string)abs($l)
                    : (string)abs($h) . str_pad((string)abs($l), 9, '0', STR_PAD_LEFT);
                $rollups[$account['id']] = [null, $sign . $exact];
                continue;
            }
            $total = $scaled + $l;
            $rollups[$account['id']] = [$total, (string)$total];
        }
        foreach ($accounts as &$account) {
            [$account['rollup_minor'], $account['rollup_minor_exact']] = $rollups[$account['id']];
        }
        unset($account);
        return $accounts;
    }

    /** @return array<string, mixed> */
    public function createAccount(int $spaceId, string $code, string $name, string $class, bool $isBank, bool $active = true, array $bankDetails = [],
        string $kind = AccountHierarchy::KIND_LEAF, ?int $parentId = null): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        if (!in_array($kind, [AccountHierarchy::KIND_LEAF, AccountHierarchy::KIND_GROUP], true)) {
            throw new DomainException('invalid_account_kind');
        }
        if ($kind === AccountHierarchy::KIND_GROUP && $isBank) {
            throw new DomainException('invalid_group_account');
        }
        if ($parentId !== null && $parentId < 1) {
            throw new DomainException('invalid_parent');
        }
        $code = strtoupper(trim($code));
        $name = trim($name);
        if (!preg_match('/^[A-Z0-9_-]{1,32}$/', $code) || $name === '' || mb_strlen($name) > 150) {
            throw new DomainException('invalid_account');
        }
        if (!in_array($class, ['asset', 'liability', 'equity', 'revenue', 'expense'], true)) {
            throw new DomainException('invalid_account_class');
        }
        if ($isBank && $class !== 'asset') {
            throw new DomainException('invalid_bank_class');
        }
        $details = self::normalizeBankDetails($bankDetails, $isBank);
        $currency = $this->spaceCurrency($spaceId);
        $this->db->beginTransaction();
        try {
            if ($parentId !== null) {
                $this->lockParentGroup($spaceId, $parentId, $class);
            }
            $this->writer->insert('lf_accounts', [
                'space_id' => $spaceId, 'code' => $code, 'name' => $name, 'class' => $class,
                'currency' => $currency, 'is_bank' => $isBank ? 1 : 0, 'active' => $active ? 1 : 0,
                'kind' => $kind, 'parent_id' => $parentId,
                ...$details,
            ]);
            $id = $this->db->lastInsertId('*PREFIX*lf_accounts');
            $this->audit($spaceId, 'account.created', 'account', $id);
            $this->db->commit();
            return ['id' => $id, 'code' => $code, 'name' => $name, 'class' => $class,
                'currency' => $currency, 'is_bank' => $isBank, 'active' => $active, 'balance_minor' => 0,
                'kind' => $kind, 'parent_id' => $parentId, ...$details];
        } catch (\Throwable $e) {
            $this->abortTransaction();
            // Nothing was stored; a hierarchy lock timeout is a retryable conflict.
            if ($e instanceof \OCP\DB\Exception && AccountReferenceGuard::isRetryableAccountLock($e)) {
                throw new DomainException('account_reference_busy', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Edit descriptive metadata without rewriting history, currency, class,
     * posting IDs or bank-account semantics. Inactive accounts cannot be posted.
     * The existing balance must be zero before deactivation.
     */
    public function updateAccount(int $spaceId, int $accountId, ?string $name, ?bool $active, array $bankDetails = [],
        ?string $kind = null, ?int $parentId = null, bool $parentProvided = false): array {
        // A null $active means "not provided": the locked row's status is preserved.
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        if ($kind !== null || $parentProvided) {
            // Omitted parent differs from an explicit null (move to root). Bank details
            // are validated before any write; they are normalized again inside the helper.
            self::normalizeBankDetails($bankDetails, true);
            return $this->updateAccountAtomic($spaceId, $accountId, $name, $active, $bankDetails, $kind,
                $parentId, $parentProvided);
        }
        $name = $name === null ? null : trim($name);
        if ($name !== null && ($name === '' || mb_strlen($name) > 150)) {
            throw new DomainException('invalid_account');
        }
        // The preliminary read happens before the write transaction so it cannot pin a
        // REPEATABLE READ snapshot: the balance SUM below must see journals committed
        // before the account lock is acquired. The locked state is compared afterwards.
        // An activation change joins the hierarchy lock order. A metadata-only edit
        // is row-scoped (it neither waits for unrelated accounts nor writes `active`).
        $pre = $this->db->getQueryBuilder();
        $pre->select('active')->from('lf_accounts')
            ->where($pre->expr()->eq('id', $pre->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($pre->expr()->eq('space_id', $pre->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        // fetchAssociative separates "no row" from a stored boolean false (PostgreSQL).
        $preRow = $pre->executeQuery()->fetchAssociative();
        // A miss here may come from a lagging read replica, so it is never authoritative:
        // existence is decided by the locked primary read inside the transaction. On a
        // miss the hierarchy lock is taken conservatively and `active` is re-derived
        // from the locked row below.
        $activationChange = $active !== null && ($preRow === false || (bool)$preRow['active'] !== $active);
        $this->db->beginTransaction();
        try {
            if ($activationChange) {
                // Lock order: every hierarchy-affecting path (update, delete, kind change,
                // move, create) takes the workspace row before any single account row,
                // so child checks cannot invert the order.
                $this->lockHierarchy($spaceId);
            }
            $result = $this->updateAccountLocked($spaceId, $accountId, $name, $active, $bankDetails, $activationChange, false);
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->abortTransaction();
            // The hierarchy lock can time out behind an unrelated writer; nothing was
            // stored, so report a retryable conflict. Other database errors propagate.
            if ($e instanceof \OCP\DB\Exception && AccountReferenceGuard::isRetryableAccountLock($e)) {
                throw new DomainException('account_reference_busy', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Transaction-owned metadata edit: the caller has opened the transaction, owns
     * commit/rollback and (when $hierarchyLocked) already took lockHierarchy().
     * With $skipUnchanged, values equal to the locked row are not rewritten, so an
     * atomic multi-field edit cannot overwrite a concurrent change to a field the
     * caller did not actually modify.
     *
     * @return array<string,mixed>
     */
    private function updateAccountLocked(int $spaceId, int $accountId, ?string $name, ?bool $active, array $bankDetails,
        bool $hierarchyLocked, bool $skipUnchanged, ?int $activationParentId = null, bool $activationParentProvided = false): array {
        $activationChange = $hierarchyLocked;
        {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'code', 'name', 'class', 'currency', 'is_bank', 'active', 'institution_name', 'institution_code',
            'branch_number', 'account_number', 'account_type', 'iban', 'swift_bic', 'logo_version', 'kind', 'parent_id')
                ->from('lf_accounts')
                ->where($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
                $q->forUpdate();
            }
            $existing = $q->executeQuery()->fetchAssociative();
            if ($existing === false) { throw new DomainException('account_not_found'); }
            // The locked primary row is authoritative for whether an activation change is
            // needed. A stale preliminary read (e.g. lagging replica) must not reject a
            // request whose requested value already matches the locked state.
            $lockedChange = $active !== null && (bool)$existing['active'] !== $active;
            if ($lockedChange && !$activationChange) {
                // An activation change is needed but the hierarchy lock was not taken
                // (preliminary state was stale): lock order forbids acquiring it now,
                // so report a retryable conflict; nothing has been written.
                throw new DomainException('account_reference_busy');
            }
            $activationChange = $lockedChange;
            $details = self::normalizeBankDetails($bankDetails, (bool)$existing['is_bank']);
            if (!$activationChange) {
                // Never write a possibly stale `active`; report the stored value.
                $active = (bool)$existing['active'];
            }
            if ($activationChange && !$active && (bool)$existing['active']) {
                $this->accountGuard->reserve($spaceId, $accountId);
                if ($this->hasChildAccounts($spaceId, $accountId, true)) {
                    throw new DomainException('account_has_children');
                }
                // reserve() above wrote the account row: at REPEATABLE READ a posting or
                // reversal committed after the snapshot raised 40001 there, so this SUM
                // cannot miss it (every posting path reserves its accounts first).
                $balance = $this->db->getQueryBuilder();
                if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
                    // Raw SUM() raises "integer overflow" on SQLite for an intermediate value
                    // even when the final balance is zero; sum exact base-1e9 parts instead
                    // (integer division and modulo truncate toward zero, sharing the sign).
                    $balance->selectAlias($balance->createFunction('COALESCE(SUM(amount_minor / 1000000000), 0)'), 'hi')
                        ->selectAlias($balance->createFunction('COALESCE(SUM(amount_minor % 1000000000), 0)'), 'lo');
                } else {
                    $balance->selectAlias($balance->createFunction('SUM(amount_minor)'), 'amount');
                }
                $balance->from('lf_postings')
                    ->where($balance->expr()->eq('space_id', $balance->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($balance->expr()->eq('account_id', $balance->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
                $sum = $balance->executeQuery()->fetchAssociative();
                if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
                    // hi * 1e9 + lo == 0 exactly iff hi == -lo / 1e9 with lo a multiple of 1e9.
                    $hi = (int)($sum['hi'] ?? 0);
                    $lo = (int)($sum['lo'] ?? 0);
                    $nonZero = $lo % 1000000000 !== 0 || $hi + intdiv($lo, 1000000000) !== 0;
                } else {
                    $nonZero = (string)($sum['amount'] ?? '0') !== '0' && (string)($sum['amount'] ?? '') !== '';
                }
                if ($nonZero) {
                    throw new DomainException('account_has_balance');
                }
            }
            $reactivationParent = $activationParentProvided ? $activationParentId : $existing['parent_id'];
            if ($activationChange && $active && !(bool)$existing['active'] && $reactivationParent !== null) {
                // The requested final parent is authoritative during an atomic edit.
                // The subsequent move validates the complete tree before commit.
                $this->lockParentGroup($spaceId, (int)$reactivationParent, (string)$existing['class'], 0);
            }
            $values = $details;
            if ($skipUnchanged) {
                foreach ($values as $column => $value) {
                    if (array_key_exists($column, $existing) && (string)$existing[$column] === (string)$value
                        && ($existing[$column] === null) === ($value === null)) {
                        unset($values[$column]);
                    }
                }
            }
            if ($name !== null && (!$skipUnchanged || $name !== (string)$existing['name'])) {
                $values['name'] = $name;
            }
            if ($activationChange) {
                $values['active'] = $active ? 1 : 0;
            }
            if ($values !== []) {
                $this->writer->update('lf_accounts', $values, ['id' => $accountId, 'space_id' => $spaceId]);
                $this->audit($spaceId, 'account.updated', 'account', $accountId);
            }
            return ['id' => $accountId, 'code' => (string)$existing['code'], 'name' => $name ?? (string)$existing['name'],
                'class' => (string)$existing['class'], 'currency' => (string)$existing['currency'],
                'is_bank' => (bool)$existing['is_bank'], 'active' => $active,
                'kind' => (string)($existing['kind'] ?? AccountHierarchy::KIND_LEAF),
                'parent_id' => $existing['parent_id'] === null ? null : (int)$existing['parent_id'], ...$details];
        }
    }

    /**
     * One atomic account edit (metadata + kind + parent) through the single
     * authorized update contract. Everything is validated against the locked final
     * state inside ONE transaction and committed or rolled back together; the
     * transaction-owned helpers below are the same ones the standalone endpoints use.
     * Order: activation first (a reactivated account may then move), kind, move,
     * deactivation last (so its child/balance guards see the final tree).
     *
     * @return array<string,mixed>
     */
    private function updateAccountAtomic(int $spaceId, int $accountId, ?string $name, ?bool $active, array $bankDetails,
        ?string $kind, ?int $parentId, bool $parentProvided): array {
        if ($kind !== null && !in_array($kind, [AccountHierarchy::KIND_LEAF, AccountHierarchy::KIND_GROUP], true)) {
            throw new DomainException('invalid_account_kind');
        }
        if ($parentProvided && $parentId !== null && $parentId < 1) {
            throw new DomainException('invalid_parent');
        }
        $name = $name === null ? null : trim($name);
        if ($name !== null && ($name === '' || mb_strlen($name) > 150)) {
            throw new DomainException('invalid_account');
        }
        $this->db->beginTransaction();
        try {
            $this->lockHierarchy($spaceId);
            // Reserve the edited account before the first consistent read. In
            // MariaDB REPEATABLE READ a plain read before reservation would pin
            // a snapshot that misses a posting committed while acquiring the lock.
            // Include inactive rows so an explicit reactivation remains possible.
            $this->accountGuard->reserve($spaceId, $accountId, false, true);
            $before = $this->accountRow($spaceId, $accountId);
            if ($before === null) {
                throw new DomainException('account_not_found');
            }
            $activating = $active === true && !$before['active'];
            $deactivating = $active === false && $before['active'];
            if ($activating) {
                $this->updateAccountLocked($spaceId, $accountId, $name, true, $bankDetails, true, true,
                    $parentId, $parentProvided);
            }
            if ($kind !== null) {
                $this->applyKindLocked($spaceId, $accountId, $kind);
            }
            if ($parentProvided) {
                $this->applyMoveLocked($spaceId, $accountId, $parentId);
            }
            if (!$activating) {
                $this->updateAccountLocked($spaceId, $accountId, $name, $deactivating ? false : null,
                    $bankDetails, true, true);
            }
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'code', 'name', 'class', 'currency', 'is_bank', 'active', 'institution_name', 'institution_code',
                'branch_number', 'account_number', 'account_type', 'iban', 'swift_bic', 'logo_version', 'kind', 'parent_id')
                ->from('lf_accounts')
                ->where($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            $final = $q->executeQuery()->fetchAssociative();
            if ($final === false) {
                throw new DomainException('account_not_found');
            }
            $this->db->commit();
            return ['id' => (int)$final['id'], 'code' => (string)$final['code'], 'name' => (string)$final['name'],
                'class' => (string)$final['class'], 'currency' => (string)$final['currency'],
                'is_bank' => (bool)$final['is_bank'], 'active' => (bool)$final['active'],
                'kind' => (string)($final['kind'] ?? AccountHierarchy::KIND_LEAF),
                'parent_id' => $final['parent_id'] === null ? null : (int)$final['parent_id'],
                'institution_name' => $final['institution_name'], 'institution_code' => $final['institution_code'],
                'branch_number' => $final['branch_number'], 'account_number' => $final['account_number'],
                'account_type' => $final['account_type'], 'iban' => $final['iban'], 'swift_bic' => $final['swift_bic']];
        } catch (\Throwable $e) {
            $this->abortTransaction();
            if ($e instanceof \OCP\DB\Exception && AccountReferenceGuard::isRetryableAccountLock($e)) {
                throw new DomainException('account_reference_busy', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * A deletion preview is not an authorization to erase an account.
     * The DELETE endpoint recomputes references inside its own transaction.
     *
     * @return array{accountId:int,canDelete:bool,reasons:list<string>}
     */
    public function accountDeletionPreview(int $spaceId, int $accountId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException('account_not_found');
        }
        $reasons = $this->accountDeletionBlockers($spaceId, $accountId);
        return ['accountId' => $accountId, 'canDelete' => $reasons === [], 'reasons' => $reasons];
    }

    /**
     * Physically delete only an entirely unused account. Do not erase journals
     * with a net-zero balance, imported source identity or banking matches.
     * The account is first made inactive in this transaction, then rechecked.
     * Modules must also reject writes to inactive accounts.
     */
    public function deleteAccount(int $spaceId, int $accountId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $this->db->beginTransaction();
        try {
            // Row-locking databases must follow the hierarchy lock order.
            // SQLite has one writer; a preceding SELECT would create a read
            // snapshot that cannot always be promoted by the account UPDATE.
            if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
                $this->lockHierarchy($spaceId);
            }
            $q = $this->db->getQueryBuilder();
            $q->update('lf_accounts')
                ->set('active', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('account_not_found');
            }
            $reasons = $this->accountDeletionBlockers($spaceId, $accountId);
            if ($reasons !== []) {
                throw new DomainException('account_in_use');
            }
            $q = $this->db->getQueryBuilder();
            $q->delete('lf_accounts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('account_not_found');
            }
            $this->audit($spaceId, 'account.deleted', 'account', $accountId);
            $this->db->commit();
            return ['id' => $accountId, 'deleted' => true];
        } catch (\Throwable $e) {
            $this->abortTransaction();
            // A concurrent reference writer can hold the SQLite writer lock; the
            // delete was rolled back, so report a retryable conflict, not a 500.
            if ($e instanceof \OCP\DB\Exception && AccountReferenceGuard::isRetryableAccountLock($e)) {
                throw new DomainException('account_reference_busy', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Convert an unreferenced active leaf to a non-postable group or an
     * empty group back to a leaf. Existing postable accounts are never
     * converted implicitly: any journal, bank, category or other reference
     * blocks leaf-to-group. The account row is locked by the reference guard
     * in the same transaction that creates postings or child accounts.
     *
     * @return array{id:int,kind:string}
     */
    public function setAccountKind(int $spaceId, int $accountId, string $kind): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        if (!in_array($kind, [AccountHierarchy::KIND_LEAF, AccountHierarchy::KIND_GROUP], true)) {
            throw new DomainException('invalid_account_kind');
        }
        $this->db->beginTransaction();
        try {
            // Common hierarchy lock first (same order as moves and child creation).
            // Locking read only, so blocker queries below read after the leaf lock.
            $this->lockHierarchy($spaceId);
            $this->applyKindLocked($spaceId, $accountId, $kind);
            $this->db->commit();
            return ['id' => $accountId, 'kind' => $kind];
        } catch (\Throwable $e) {
            $this->abortTransaction();
            if ($e instanceof \OCP\DB\Exception && AccountReferenceGuard::isRetryableAccountLock($e)) {
                throw new DomainException('account_reference_busy', previous: $e);
            }
            throw $e;
        }
    }

    /** Transaction-owned kind change; the caller holds the hierarchy lock and owns commit/rollback. */
    private function applyKindLocked(int $spaceId, int $accountId, string $kind): void {
        // An inactive empty group may still be converted back to a leaf, so that
        // direction uses a workspace-scoped lock that can read inactive rows.
        $this->accountGuard->reserve($spaceId, $accountId, false, $kind === AccountHierarchy::KIND_LEAF);
        $row = $this->accountRow($spaceId, $accountId);
        if ($row === null) {
            throw new DomainException('account_not_found');
        }
        if ($row['kind'] !== $kind) {
            if ($kind === AccountHierarchy::KIND_GROUP) {
                if ($row['is_bank']) {
                    throw new DomainException('invalid_group_account');
                }
                if ($this->accountDeletionBlockers($spaceId, $accountId) !== []) {
                    throw new DomainException('account_in_use');
                }
            } elseif ($this->hasChildAccounts($spaceId, $accountId, false)) {
                throw new DomainException('account_has_children');
            }
            $this->writer->update('lf_accounts', ['kind' => $kind],
                ['id' => $accountId, 'space_id' => $spaceId]);
            $this->audit($spaceId, 'account.kind_changed', 'account', $accountId);
        }
    }

    /**
     * Move an active account under an active same-workspace, same-class group
     * (or to the root with null). Rejects self-parenting, cycles and excessive
     * depth. The moved account and every ancestor of the target are locked in
     * ascending id order with the reference guard before the tree is re-read.
     *
     * @return array{id:int,parent_id:?int}
     */
    public function moveAccount(int $spaceId, int $accountId, ?int $parentId, bool $parentProvided = true): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        if (!$parentProvided) {
            // A missing field must not silently move the account to the root.
            throw new DomainException('invalid_parent');
        }
        if ($parentId !== null && $parentId < 1) {
            throw new DomainException('invalid_parent');
        }
        $this->db->beginTransaction();
        try {
            // One lock order for every move: all workspace rows by ascending id
            // first (this serializes hierarchy changes), then the tree is read in
            // a later statement so it reflects everything committed before the lock.
            $this->lockHierarchy($spaceId);
            $this->applyMoveLocked($spaceId, $accountId, $parentId);
            $this->db->commit();
            return ['id' => $accountId, 'parent_id' => $parentId];
        } catch (\Throwable $e) {
            $this->abortTransaction();
            if ($e instanceof \OCP\DB\Exception && AccountReferenceGuard::isRetryableAccountLock($e)) {
                throw new DomainException('account_reference_busy', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Transaction-owned move: the caller holds the hierarchy lock (workspace row) and
     * owns commit/rollback. The tree is read after that lock, so it is fresh (see lockHierarchy()).
     */
    private function applyMoveLocked(int $spaceId, int $accountId, ?int $parentId): void {
        $map = $this->parentMap($spaceId, false);
        if (!array_key_exists($accountId, $map)) {
            throw new DomainException('account_not_found');
        }
        // An inactive source keeps the documented account_not_found precedence over
        // any target validation (self-parent, nonexistent or invalid parent).
        // Read without a row lock: rows are locked later in ascending id order only.
        $source = $this->accountRow($spaceId, $accountId, false);
        if ($source === null || !$source['active']) {
            throw new DomainException('account_not_found');
        }
        if ($parentId === $accountId) {
            throw new DomainException('hierarchy_cycle');
        }
        $locks = [$accountId => true];
        $chain = [];
        if ($parentId !== null) {
            $chain = $this->ancestorChain($map, $parentId, $accountId);
            foreach ($chain as $id) {
                $locks[$id] = true;
            }
        }
        $ids = array_keys($locks);
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            try {
                $this->accountGuard->reserve($spaceId, $id);
            } catch (DomainException $e) {
                // An inactive target parent is an invalid parent, not a missing account.
                if ($e->getMessage() === 'account_not_found' && $id !== $accountId) {
                    throw new DomainException('invalid_parent');
                }
                throw $e;
            }
        }
        $row = $this->accountRow($spaceId, $accountId);
        if ($row === null || !$row['active']) {
            throw new DomainException('account_not_found');
        }
        if ($parentId !== null) {
            $parent = $this->accountRow($spaceId, $parentId);
            if ($parent === null) {
                throw new DomainException('invalid_parent');
            }
            $this->assertParentGroup($parent, $row['class']);
            $children = [];
            foreach ($map as $id => $parentOf) {
                if ($parentOf !== null) {
                    $children[$parentOf][] = $id;
                }
            }
            if (count($chain) + $this->subtreeHeight($children, $accountId) > AccountHierarchy::MAX_DEPTH) {
                throw new DomainException('hierarchy_too_deep');
            }
        }
        if ($row['parent_id'] !== $parentId) {
            $this->writer->update('lf_accounts', ['parent_id' => $parentId],
                ['id' => $accountId, 'space_id' => $spaceId]);
            $this->audit($spaceId, 'account.moved', 'account', $accountId);
        }
    }

    /**
     * Discard a pending hierarchy transaction without replacing the original error.
     * A failed COMMIT (e.g. SQLITE_BUSY) can leave DBAL at nesting level zero while
     * the driver transaction is still open, so rollBack() may throw; release it directly.
     */
    private function abortTransaction(): void {
        try {
            $this->db->rollBack();
        } catch (\Throwable) {
            try {
                $this->db->executeStatement('ROLLBACK');
            } catch (\Throwable) {
                // No transaction left at the driver.
            }
        }
    }

    /**
     * Built-in, synthetic starting charts. They carry no statutory meaning and
     * use prefixed codes so a replay or a pre-existing flat chart never collides
     * silently: a code that already exists is reused only when identical in
     * class, kind and bank semantics, otherwise the whole template is rejected.
     *
     * @return list<array<string,mixed>>
     */
    private static function accountTemplateCatalog(): array {
        $g = static fn (string $code, string $name, string $class): array =>
            ['code' => $code, 'name' => $name, 'class' => $class, 'kind' => 'group', 'parent' => null];
        $l = static fn (string $code, string $name, string $class, string $parent): array =>
            ['code' => $code, 'name' => $name, 'class' => $class, 'kind' => 'leaf', 'parent' => $parent];
        return [
            ['id' => 'starter-business', 'version' => 1, 'accounts' => [
                $g('TPL-ASSETS', 'Assets', 'asset'),
                $l('TPL-CASH', 'Cash on hand', 'asset', 'TPL-ASSETS'),
                $l('TPL-RECEIVABLES', 'Receivables', 'asset', 'TPL-ASSETS'),
                $g('TPL-LIABILITIES', 'Liabilities', 'liability'),
                $l('TPL-PAYABLES', 'Payables', 'liability', 'TPL-LIABILITIES'),
                $g('TPL-EQUITY', 'Equity', 'equity'),
                $l('TPL-CAPITAL', 'Owner capital', 'equity', 'TPL-EQUITY'),
                $g('TPL-REVENUE', 'Revenue', 'revenue'),
                $l('TPL-SALES', 'Sales', 'revenue', 'TPL-REVENUE'),
                $l('TPL-SERVICES', 'Services', 'revenue', 'TPL-REVENUE'),
                $g('TPL-EXPENSES', 'Expenses', 'expense'),
                $l('TPL-RENT', 'Rent', 'expense', 'TPL-EXPENSES'),
                $l('TPL-UTILITIES', 'Utilities', 'expense', 'TPL-EXPENSES'),
                $l('TPL-SUPPLIES', 'Supplies', 'expense', 'TPL-EXPENSES'),
            ]],
            ['id' => 'starter-household', 'version' => 1, 'accounts' => [
                $g('HH-ASSETS', 'Household assets', 'asset'),
                $l('HH-WALLET', 'Wallet', 'asset', 'HH-ASSETS'),
                $g('HH-INCOME', 'Household income', 'revenue'),
                $l('HH-SALARY', 'Salary', 'revenue', 'HH-INCOME'),
                $g('HH-EXPENSES', 'Household expenses', 'expense'),
                $l('HH-FOOD', 'Food', 'expense', 'HH-EXPENSES'),
                $l('HH-HOUSING', 'Housing', 'expense', 'HH-EXPENSES'),
            ]],
        ];
    }

    /** @return array<string,mixed> */
    private static function accountTemplate(string $templateId): array {
        foreach (self::accountTemplateCatalog() as $template) {
            if ($template['id'] === $templateId) {
                return $template;
            }
        }
        throw new DomainException('template_not_found');
    }

    /** @return list<array{id:string,version:int,accountCount:int,groupCount:int}> */
    public function accountTemplates(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        $result = [];
        foreach (self::accountTemplateCatalog() as $template) {
            $groups = count(array_filter($template['accounts'], static fn (array $a): bool => $a['kind'] === 'group'));
            $result[] = ['id' => $template['id'], 'version' => $template['version'],
                'accountCount' => count($template['accounts']), 'groupCount' => $groups];
        }
        return $result;
    }

    /**
     * Read-only preview. Returns the accounts that would be created, the codes
     * already present with identical semantics, and a digest that must be sent
     * back with an explicit confirmation to apply.
     *
     * @return array<string,mixed>
     */
    public function previewAccountTemplate(int $spaceId, string $templateId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $template = self::accountTemplate($templateId);
        $computed = $this->computeTemplatePreview($spaceId, $template, false);
        if ($computed['inactiveParent']) {
            throw new DomainException('invalid_parent');
        }
        return $computed['preview'];
    }

    /**
     * Apply a previewed template after explicit confirmation. The preview is
     * recomputed inside the transaction; a changed book yields preview_stale
     * and nothing is written. Existing accounts, postings and balances are
     * never modified, and repeating the call creates nothing.
     *
     * @return array<string,mixed>
     */
    public function applyAccountTemplate(int $spaceId, string $templateId, string $previewHash, bool $confirmed): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        if (!$confirmed) {
            throw new DomainException('confirmation_required');
        }
        if (!preg_match('/^[0-9a-f]{64}$/D', $previewHash)) {
            throw new DomainException('invalid_preview_hash');
        }
        $template = self::accountTemplate($templateId);
        $currency = $this->spaceCurrency($spaceId);
        $this->db->beginTransaction();
        try {
            try {
                $computed = $this->computeTemplatePreview($spaceId, $template, true);
            } catch (DomainException $e) {
                // A confirmed plan that no longer fits after a concurrent move is stale,
                // not a fresh depth failure; other failures (e.g. template_code_conflict) pass through.
                if ($e->getMessage() === 'hierarchy_too_deep') {
                    throw new DomainException('preview_stale', previous: $e);
                }
                throw $e;
            }
            $preview = $computed['preview'];
            if (!hash_equals($preview['digest'], $previewHash)) {
                throw new DomainException('preview_stale');
            }
            if ($computed['inactiveParent']) {
                throw new DomainException('invalid_parent');
            }
            $ids = $computed['ids'];
            $codes = $computed['classes'];
            $newCodes = array_flip(array_column($preview['create'], 'code'));
            // Lock every pre-existing parent group that receives a new child.
            $locks = [];
            foreach ($preview['create'] as $account) {
                $parent = $account['parent'];
                if ($parent !== null && !isset($newCodes[$parent])) {
                    $locks[$ids[$parent]] = $codes[$parent];
                }
            }
            ksort($locks, SORT_NUMERIC);
            foreach ($locks as $parentId => $class) {
                $this->lockParentGroup($spaceId, $parentId, $class);
            }
            $created = [];
            foreach ($preview['create'] as $account) {
                $parentId = $account['parent'] === null ? null : $ids[$account['parent']];
                try {
                    $this->writer->insert('lf_accounts', [
                        'space_id' => $spaceId, 'code' => $account['code'], 'name' => $account['name'],
                        'class' => $account['class'], 'currency' => $currency, 'is_bank' => 0, 'active' => 1,
                        'kind' => $account['kind'], 'parent_id' => $parentId,
                    ]);
                } catch (DatabaseException $e) {
                    $reason = $e->getReason();
                    if ($reason === DatabaseException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                        // A compatible account committed after the plan snapshot: the
                        // book changed since the preview, so the client must re-preview.
                        throw new DomainException('preview_stale', previous: $e);
                    }
                    if ($reason === DatabaseException::REASON_LOCK_WAIT_TIMEOUT
                        || $reason === DatabaseException::REASON_DEADLOCK
                        || preg_match('/\b(?:database is locked|SQLITE_BUSY|SQLITE_LOCKED)/i', $e->getMessage()) === 1) {
                        throw new DomainException('concurrent_change', previous: $e);
                    }
                    throw $e;
                }
                $id = (int)$this->db->lastInsertId('*PREFIX*lf_accounts');
                $ids[$account['code']] = $id;
                $this->audit($spaceId, 'account.created', 'account', $id);
                $created[] = $account['code'];
            }
            $this->db->commit();
            return ['templateId' => $preview['template_id'], 'version' => $preview['version'],
                'created' => $created, 'unchanged' => $preview['unchanged']];
        } catch (\Throwable $e) {
            // Cleanup must never replace the original error. A failed COMMIT (e.g.
            // SQLITE_BUSY) can leave DBAL at nesting level zero while the driver
            // transaction is still open, so rollBack() may throw; release it directly.
            $this->abortTransaction();
            // Transient lock failures anywhere in the transaction (including the
            // locking recomputation) are a retryable conflict; other DB errors pass through.
            if ($e instanceof DatabaseException && AccountReferenceGuard::isRetryableAccountLock($e)) {
                throw new DomainException('concurrent_change', previous: $e);
            }
            if ($e instanceof DomainException && $e->getMessage() === 'account_reference_busy') {
                throw new DomainException('concurrent_change', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * @param array<string,mixed> $template
     * @return array{preview:array<string,mixed>,ids:array<string,int>,classes:array<string,string>,inactiveParent:bool}
     */
    private function computeTemplatePreview(int $spaceId, array $template, bool $locking): array {
        if ($locking) {
            // Same first lock as account moves, taken before the account-row scan
            // so both paths acquire locks in one order. The digest is recomputed
            // under this lock.
            $this->lockHierarchy($spaceId);
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'name', 'class', 'kind', 'is_bank', 'parent_id', 'active')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        $rows = $q->executeQuery()->fetchAllAssociative();
        $codeById = [];
        foreach ($rows as $row) {
            $codeById[(int)$row['id']] = (string)$row['code'];
        }
        $ids = [];
        $classes = [];
        $activeByCode = [];
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int)$row['id']] = $row;
            $ids[(string)$row['code']] = (int)$row['id'];
            $classes[(string)$row['code']] = (string)$row['class'];
            $activeByCode[(string)$row['code']] = (bool)$row['active'];
        }
        // Only the existing accounts a template touches, plus their ancestry,
        // take part in planning; the size limit applies to the template, not to
        // unrelated accounts. The digest is also bound to this snapshot so a moved
        // or deactivated parent makes the preview stale.
        $templateCodes = array_flip(array_column($template['accounts'], 'code'));
        $snapshot = [];
        foreach ($rows as $row) {
            if (!isset($templateCodes[(string)$row['code']])) {
                continue;
            }
            $cursor = $row;
            $guard = 0;
            while ($cursor !== null && $guard++ <= AccountHierarchy::MAX_DEPTH + 1) {
                $snapshot[(int)$cursor['id']] = $cursor;
                $cursor = $cursor['parent_id'] === null ? null : ($byId[(int)$cursor['parent_id']] ?? null);
            }
        }
        ksort($snapshot, SORT_NUMERIC);
        if ($locking && $snapshot !== [] && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            // Lock only the rows the plan depends on (template accounts and their
            // ancestry), in id order, then re-read them so the digest and the
            // inactive-parent check use the locked state. Unrelated accounts held by
            // concurrent journals are not waited for; the hierarchy lock already
            // serialises structure changes.
            $lq = $this->db->getQueryBuilder();
            $lq->select('id', 'code', 'name', 'class', 'kind', 'is_bank', 'parent_id', 'active')->from('lf_accounts')
                ->where($lq->expr()->eq('space_id', $lq->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($lq->expr()->in('id', $lq->createNamedParameter(array_keys($snapshot), IQueryBuilder::PARAM_INT_ARRAY)))
                ->orderBy('id', 'ASC')
                ->forUpdate();
            foreach ($lq->executeQuery()->fetchAllAssociative() as $locked) {
                $snapshot[(int)$locked['id']] = $locked;
                $activeByCode[(string)$locked['code']] = (bool)$locked['active'];
            }
        }
        $existing = [];
        $digestRows = [];
        foreach ($snapshot as $row) {
            $parent = $row['parent_id'] === null ? null : ($codeById[(int)$row['parent_id']] ?? null);
            $existing[] = ['code' => (string)$row['code'], 'name' => (string)$row['name'],
                'class' => (string)$row['class'],
                'kind' => (string)$row['kind'] === AccountHierarchy::KIND_GROUP
                    ? AccountHierarchy::KIND_GROUP : AccountHierarchy::KIND_LEAF,
                'is_bank' => (bool)$row['is_bank'], 'parent' => $parent];
            $digestRows[] = [(int)$row['id'], (string)$row['code'], (string)$row['class'],
                (string)$row['kind'], $row['parent_id'] === null ? null : (int)$row['parent_id'],
                (bool)$row['is_bank'], (bool)$row['active']];
        }
        $preview = AccountHierarchy::previewTemplate($template, $existing);
        // An inactive existing group must not receive new children.
        // Reported, not thrown: apply must compare the digest first so a parent
        // deactivated after the preview yields preview_stale.
        $inactiveParent = false;
        foreach ($preview['create'] as $account) {
            $parent = $account['parent'];
            if ($parent !== null && isset($activeByCode[$parent]) && !$activeByCode[$parent]) {
                $inactiveParent = true;
            }
        }
        $preview['digest'] = hash('sha256', $spaceId . '|' . $preview['digest'] . '|'
            . json_encode($digestRows, JSON_THROW_ON_ERROR));
        return ['preview' => $preview, 'ids' => $ids, 'classes' => $classes, 'inactiveParent' => $inactiveParent];
    }

    /** @return array{id:int,class:string,kind:string,parent_id:?int,active:bool,is_bank:bool}|null */
    private function accountRow(int $spaceId, int $id, bool $lock = true): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'class', 'kind', 'parent_id', 'active', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        if ($lock && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        $r = $q->executeQuery()->fetchAssociative();
        if ($r === false) {
            return null;
        }
        return ['id' => (int)$r['id'], 'class' => (string)$r['class'],
            'kind' => (string)$r['kind'] === AccountHierarchy::KIND_GROUP
                ? AccountHierarchy::KIND_GROUP : AccountHierarchy::KIND_LEAF,
            'parent_id' => $r['parent_id'] === null ? null : (int)$r['parent_id'],
            'active' => (bool)$r['active'], 'is_bank' => (bool)$r['is_bank']];
    }

    /** @param array{class:string,kind:string,active:bool} $parent */
    private function assertParentGroup(array $parent, string $class): void {
        if (!$parent['active']) {
            throw new DomainException('invalid_parent');
        }
        if ($parent['kind'] !== AccountHierarchy::KIND_GROUP) {
            throw new DomainException('parent_not_group');
        }
        if ($parent['class'] !== $class) {
            throw new DomainException('parent_class_mismatch');
        }
    }

    /**
     * Lock an active parent in this workspace and require a same-class group.
     * A parent id from another workspace is indistinguishable from a missing one.
     */
    private function lockParentGroup(int $spaceId, int $parentId, string $class, int $addedDepth = 1): void {
        // Same first lock as moveAccount (every workspace row by ascending id), so
        // a child insert cannot interleave with a move whose depth check is pending.
        // On SQLite the writer lock is taken by reserve(); scanning first would
        // read a snapshot that a concurrent commit can invalidate (busy upgrade).
        if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $this->lockHierarchy($spaceId);
        }
        try {
            $this->accountGuard->reserve($spaceId, $parentId);
        } catch (DomainException $e) {
            if ($e->getMessage() === 'account_not_found') {
                throw new DomainException('invalid_parent', previous: $e);
            }
            throw $e;
        }
        $parent = $this->accountRow($spaceId, $parentId);
        if ($parent === null) {
            throw new DomainException('invalid_parent');
        }
        $this->assertParentGroup($parent, $class);
        if ($addedDepth > 0) {
            $chain = $this->ancestorChain($this->parentMap($spaceId, false), $parentId, 0);
            if (count($chain) + $addedDepth > AccountHierarchy::MAX_DEPTH) {
                throw new DomainException('hierarchy_too_deep');
            }
        }
    }

    /**
     * Take the hierarchy lock (the workspace row in lf_spaces) using a
     * locking read only. It never performs a plain read, so callers can then lock
     * an account row before their first snapshot read (REPEATABLE READ safe).
     */
    private function lockHierarchy(int $spaceId): void {
        if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
            return;
        }
        // The workspace row always exists, so the lock also serializes hierarchy
        // changes before the first group exists (a group-row lock would be empty).
        // A same-value UPDATE (not SELECT ... FOR UPDATE) takes the exclusive row lock
        // AND writes a new row version. At READ COMMITTED a waiting writer simply
        // continues with fresh data. At REPEATABLE READ/SERIALIZABLE, a hierarchy
        // writer that committed after this transaction's snapshot makes the UPDATE fail
        // with SQLSTATE 40001, which is mapped to the retryable account_reference_busy.
        // So when this statement succeeds, no hierarchy writer committed after the
        // snapshot and the later tree reads are provably fresh. Account postings and
        // reversals reserve their account rows (same-value UPDATE) before writing, so
        // the balance checks that follow the reservation are covered the same way.
        $u = $this->db->getQueryBuilder();
        $u->update('lf_spaces')
            ->set('currency', $u->createFunction($u->getColumnName('currency')))
            ->where($u->expr()->eq('id', $u->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $u->executeStatement();
    }

    /**
     * With $locking, the hierarchy lock is taken first: the workspace row only,
     * so hierarchy changes are serialized without waiting on postings to
     * unrelated accounts. The map is read after the lock.
     *
     * @return array<int,?int> account id => parent id for the whole workspace
     */
    private function parentMap(int $spaceId, bool $locking): array {
        if ($locking) {
            $this->lockHierarchy($spaceId);
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'parent_id')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        $map = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $map[(int)$r['id']] = $r['parent_id'] === null ? null : (int)$r['parent_id'];
        }
        return $map;
    }

    /**
     * Ids from $start up to the root, inclusive. Throws when $forbidden is on
     * the path (the move would create a cycle) or the stored chain loops.
     *
     * @param array<int,?int> $map
     * @return list<int>
     */
    private function ancestorChain(array $map, int $start, int $forbidden): array {
        $chain = [];
        $seen = [];
        $cursor = $start;
        while ($cursor !== null) {
            if ($cursor === $forbidden || isset($seen[$cursor])) {
                throw new DomainException('hierarchy_cycle');
            }
            if (!array_key_exists($cursor, $map)) {
                throw new DomainException('invalid_parent');
            }
            $seen[$cursor] = true;
            $chain[] = $cursor;
            $cursor = $map[$cursor];
        }
        return $chain;
    }

    /** @param array<int,list<int>> $children */
    private function subtreeHeight(array $children, int $id, int $guard = 0): int {
        if ($guard > AccountHierarchy::MAX_DEPTH + 1) {
            throw new DomainException('hierarchy_too_deep');
        }
        $max = 0;
        foreach ($children[$id] ?? [] as $child) {
            $max = max($max, $this->subtreeHeight($children, $child, $guard + 1));
        }
        return $max + 1;
    }

    private function hasChildAccounts(int $spaceId, int $accountId, bool $activeOnly): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('parent_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        if ($activeOnly) {
            $q->andWhere($q->expr()->eq('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        }
        if ($this->db->inTransaction() && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** A fixed whitelist of native account references; missing optional tables are ignored. */
    private function accountDeletionBlockers(int $spaceId, int $accountId): array {
        $logo = $this->db->getQueryBuilder();
        $logo->select('logo_version')->from('lf_accounts')
            ->where($logo->expr()->eq('space_id',
                $logo->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($logo->expr()->eq('id',
                $logo->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        $hasLogo = $logo->executeQuery()->fetchOne();
        $references = [
            'lf_postings' => ['account_id' => 'journal_entries'],
            'lf_categories' => ['account_id' => 'category_links'],
            'lfb_transactions' => ['bank_account_id' => 'bank_transactions'],
            'lfb_transfers' => ['from_account_id' => 'bank_transfers',
                                'to_account_id' => 'bank_transfers'],
            'lfi_allocations' => ['bank_account_id' => 'invoice_allocations'],
            'lfm_liquid_origins' => ['target_account_id' => 'import_snapshots'],
            'lfm_records' => ['target_id' => 'import_mappings'],
            'lf_payment_methods' => ['bank_account_id' => 'payment_methods'],
        ];
        $blocked = $hasLogo !== false && $hasLogo !== null
            ? ['bank_logo' => true] : [];
        if ($this->hasChildAccounts($spaceId, $accountId, false)) {
            $blocked['child_accounts'] = true;
        }
        foreach ($references as $table => $columns) {
            if (!$this->db->tableExists($table)) {
                continue;
            }
            foreach ($columns as $column => $reason) {
                if (isset($blocked[$reason])) continue;
                $q = $this->db->getQueryBuilder();
                $q->select('id')->from($table)
                    ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq($column, $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
                    ->setMaxResults(1);
                if ($table === 'lfm_records') {
                    $q->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter('account')));
                }
                if ($q->executeQuery()->fetchOne() !== false) {
                    $blocked[$reason] = true;
                }
            }
        }
        return array_keys($blocked);
    }

    /** @return array<string,mixed> */
    public function createJournal(
        int $spaceId,
        int $debitId,
        int $creditId,
        int $amountMinor,
        string $date,
        string $memo,
        string $externalKey,
        ?int $categoryId = null,
        array $customFields = [],
        ?string $notesMarkdown = null,
        ?int $paymentMethodId = null,
    ): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        if ($debitId <= 0 || $creditId <= 0 || $debitId === $creditId) {
            throw new DomainException('invalid_postings');
        }
        if ($amountMinor <= 0 || $amountMinor > self::MAX_MINOR) {
            throw new DomainException('invalid_amount');
        }
        $dateValue = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($dateValue === false || $dateValue->format('Y-m-d') !== $date) {
            throw new DomainException('invalid_date');
        }
        $memo = trim($memo);
        if ($memo === '' || mb_strlen($memo) > 255) {
            throw new DomainException('invalid_memo');
        }
        $notesMarkdown = trim($notesMarkdown ?? '');
        if (mb_strlen($notesMarkdown) > 5000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $notesMarkdown)) {
            throw new DomainException('invalid_notes_markdown');
        }
        if (!preg_match('/^[A-Za-z0-9_.:-]{12,64}$/', $externalKey)) {
            throw new DomainException('invalid_idempotency_key');
        }
        $currency = $this->spaceCurrency($spaceId);
        if ($categoryId !== null) {
            if ($categoryId < 1) {
                throw new DomainException('category_not_found');
            }
            $resolvedAccountId = $this->categories->resolveForPosting($spaceId, $categoryId);
            if ($resolvedAccountId !== $debitId && $resolvedAccountId !== $creditId) {
                throw new DomainException('category_account_mismatch');
            }
        }
        $hashData = [$debitId, $creditId, $amountMinor, $date, $memo, $currency, $categoryId];
        if ($customFields !== [] || $notesMarkdown !== '') {
            ksort($customFields, SORT_NATURAL);
            $hashData[] = $customFields;
            $hashData[] = $notesMarkdown;
        }
        if ($paymentMethodId !== null) $hashData[] = $paymentMethodId;
        $hash = hash('sha256', json_encode($hashData, JSON_THROW_ON_ERROR));
        // Backward-compatible replay of uncategorized journals posted by v0.5.
        $legacyHash = ($categoryId === null && $customFields === [] && $notesMarkdown === '' && $paymentMethodId === null)
            ? hash('sha256', json_encode(
            [$debitId, $creditId, $amountMinor, $date, $memo, $currency],
            JSON_THROW_ON_ERROR,
        )) : null;
        $this->db->beginTransaction();
        try {
            $existing = $this->findByKey($spaceId, $externalKey);
            if ($existing !== null) {
                if ($existing['request_hash'] !== $hash
                    && ($legacyHash === null || $existing['request_hash'] !== $legacyHash)) {
                    throw new DomainException('idempotency_conflict');
                }
                $this->db->commit();
                return ['id' => (int)$existing['id'], 'replayed' => true];
            }

            // Acquire account locks in a globally stable order before posting.
            $ids = [$debitId, $creditId];
            sort($ids, SORT_NUMERIC);
            foreach ($ids as $id) {
                $this->accountGuard->reserve($spaceId, $id);
            }
            $custom = $this->customFields->validateValues($spaceId, $customFields, true, 0, 'journal');
            if ($paymentMethodId !== null) {
                $this->paymentMethods->validateForJournal($spaceId,$paymentMethodId,$debitId,$creditId);
            }
            $debit = $this->findAccount($spaceId, $debitId);
            $credit = $this->findAccount($spaceId, $creditId);
            if (!$debit || !$credit || !$debit['active'] || !$credit['active'] ||
                $debit['currency'] !== $currency || $credit['currency'] !== $currency) {
                throw new DomainException('account_not_found');
            }
            // Groups are structural only and never receive postings.
            if (($debit['kind'] ?? AccountHierarchy::KIND_LEAF) !== AccountHierarchy::KIND_LEAF
                || ($credit['kind'] ?? AccountHierarchy::KIND_LEAF) !== AccountHierarchy::KIND_LEAF) {
                throw new DomainException('account_not_postable');
            }

            $this->writer->insert('lf_journals', [
                'space_id' => $spaceId, 'effective_on' => $date, 'memo' => $memo,
                'notes_md' => $notesMarkdown !== '' ? $notesMarkdown : null,
                'payment_method_id' => $paymentMethodId,
                'category_id' => $categoryId,
                'external_key' => $externalKey, 'request_hash' => $hash, 'status' => 'posted',
                'created_by' => $this->access->uid(), 'created_at' => time(),
            ]);
            $id = $this->db->lastInsertId('*PREFIX*lf_journals');
            $this->post($spaceId, $id, $debitId, $amountMinor, $currency);
            $this->post($spaceId, $id, $creditId, -$amountMinor, $currency);
            $this->customFields->saveValues($spaceId, (int)$id, $custom, 'journal');
            $this->audit($spaceId, 'journal.posted', 'journal', $id);
            $this->db->commit();
            return ['id' => $id, 'replayed' => false];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception
                || ($e instanceof DomainException && $e->getMessage() === 'account_reference_busy')) {
                // A lock timeout classified as account_reference_busy gets the same replay
                // lookup; without a committed matching journal the original error is rethrown.
                // When the same key is submitted concurrently on SQLite,
                // one writer may observe the other as BUSY before the winner
                // commits. Re-read after rollback using a new snapshot.
                // Do not turn unrelated failures into a successful response.
                // A busy account lock is not a database error: poll only briefly for a
                // concurrent same-key winner instead of holding the worker ~570 ms.
                $maxAttempts = $e instanceof DomainException ? 5 : 20;
                for ($attempt = 0; $attempt < $maxAttempts; ++$attempt) {
                    try {
                        $existing = $this->findByKey($spaceId, $externalKey);
                    } catch (\OCP\DB\Exception) {
                        $existing = null;
                    }
                    if ($existing !== null) {
                        if ($existing['request_hash'] !== $hash
                            && ($legacyHash === null || $existing['request_hash'] !== $legacyHash)) {
                            throw new DomainException('idempotency_conflict');
                        }
                        return ['id' => (int)$existing['id'], 'replayed' => true];
                    }
                    if ($attempt < $maxAttempts - 1) {
                        usleep(30000);
                    }
                }
            }
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    public function reverse(int $spaceId, int $journalId): array {
        $sqlite = $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE;
        $retriedKeyConflict = false;
        for ($lockRetries = 0; ; ) {
            $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
            try {
                return $this->reverseOnce($spaceId, $journalId, $sqlite);
            } catch (DatabaseException|DomainException $e) {
                // The account guard translates recognized database contention.
                // Only unwrap that exact domain error; ordinary business denials
                // must never be retried.
                if ($e instanceof DomainException) {
                    $previous = $e->getPrevious();
                    if ($e->getMessage() !== 'account_reference_busy' || !($previous instanceof DatabaseException)
                        || !AccountReferenceGuard::isRetryableAccountLock($previous)) {
                        throw $e;
                    }
                    $e = $previous;
                }
                // An ordinary posting can take the legacy key after our lookup.
                $reason = $e->getReason();
                if (!$retriedKeyConflict && $reason === DatabaseException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    $retriedKeyConflict = true;
                    continue;
                }
                // SQLite can reject promotion of a read snapshot to a writer.
                // Retry from a new transaction so both linkage and claims are rechecked.
                $message = strtolower($e->getMessage());
                $sqliteBusy = $sqlite && (str_contains($message, 'database is locked')
                    || str_contains($message, 'database is busy'));
                if (!$sqliteBusy && !AccountReferenceGuard::isRetryableAccountLock($e)) {
                    throw $e;
                }
                if ((!$sqlite && $reason === DatabaseException::REASON_LOCK_WAIT_TIMEOUT) || $lockRetries >= 19) {
                    throw new DomainException('concurrent_change', previous: $e);
                }
                ++$lockRetries;
                usleep(30000);
            }
        }
    }

    /** @return array<string,mixed> */
    private function reverseOnce(int $spaceId, int $journalId, bool $sqlite): array {
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->select('memo', 'category_id', 'status', 'reversed_journal_id')->from('lf_journals')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
            // Lock before any snapshot reads, including the claim check. On
            // MariaDB an earlier consistent read could miss a waiting writer's commit.
            if (!$sqlite) {
                $q->forUpdate();
            }
            $original = $q->executeQuery()->fetchAssociative();
            if (!$original || $original['status'] !== 'posted' || $original['reversed_journal_id'] !== null) {
                throw new DomainException('journal_not_found');
            }
            // Preserve cross-module claims even when the claiming app is disabled.
            $this->claims->assertReversible($spaceId, $journalId);

            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lf_journals')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('reversed_journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('posted')))
                ->orderBy('id', 'ASC')->setMaxResults(1);
            $existingId = $q->executeQuery()->fetchOne();
            if ($existingId !== false) {
                $this->db->commit();
                return ['id' => (int)$existingId, 'replayed' => true];
            }

            $key = 'reverse:' . $journalId;
            if ($this->findByKey($spaceId, $key) !== null) {
                // The legacy key belongs to another journal. A slash is outside
                // the ordinary journal key alphabet, so no client key is reserved.
                $key = 'reverse/' . $journalId;
            }
            $q = $this->db->getQueryBuilder();
            $q->select('account_id', 'amount_minor', 'currency')->from('lf_postings')
                ->where($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            $posts = $q->executeQuery()->fetchAllAssociative();
            if (count($posts) < 2) {
                throw new DomainException('invalid_original_postings');
            }
            $this->writer->insert('lf_journals', [
                'space_id' => $spaceId, 'effective_on' => date('Y-m-d'),
                'memo' => 'Estorno: ' . mb_substr((string)$original['memo'], 0, 245),
                'external_key' => $key, 'request_hash' => hash('sha256', $key),
                'category_id' => $original['category_id'],
                'status' => 'posted', 'reversed_journal_id' => $journalId,
                'created_by' => $this->access->uid(), 'created_at' => time(),
            ]);
            $id = $this->db->lastInsertId('*PREFIX*lf_journals');
            // Reserve every posted account (ascending id) in this transaction before
            // writing, so a concurrent deactivation/deletion balance check serializes
            // with the reversal. Inactive accounts are still locked: a reversal of
            // existing history stays allowed, exactly as before.
            $reserveIds = array_values(array_unique(array_map(static fn(array $p): int => (int)$p['account_id'], $posts)));
            sort($reserveIds, SORT_NUMERIC);
            foreach ($reserveIds as $reserveId) {
                $this->accountGuard->reserve($spaceId, $reserveId, false, true);
            }
            foreach ($posts as $post) {
                $this->post($spaceId, $id, (int)$post['account_id'],
                    -(int)$post['amount_minor'], (string)$post['currency']);
            }
            $this->audit($spaceId, 'journal.reversed', 'journal', $journalId);
            $this->db->commit();
            return ['id' => $id, 'replayed' => false];
        } catch (\Throwable $e) {
            $this->abortTransaction();
            throw $e;
        }
    }

    /** @return array<string, mixed> */
    public function journals(int $spaceId, int $beforeId = 0): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'effective_on', 'memo', 'notes_md', 'payment_method_id', 'created_by', 'created_at', 'reversed_journal_id', 'category_id')
            ->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')->setMaxResults(51);
        if ($beforeId > 0) {
            $q->andWhere($q->expr()->lt('id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $hasMore = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        if ($rows === []) {
            return ['journals' => [], 'nextBeforeId' => null];
        }
        $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $q = $this->db->getQueryBuilder();
        $q->select('journal_id', 'account_id', 'amount_minor')->from('lf_postings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('journal_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        $postsById = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $post) {
            $postsById[(int)$post['journal_id']][] = [
                'accountId' => (int)$post['account_id'],
                'amountMinor' => (int)$post['amount_minor'],
            ];
        }
        $customById = $this->customFields->valuesForEntities($spaceId, 'journal', $ids);
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['custom_fields'] = $customById[$row['id']] ?? [];
            $row['payment_method_id'] = $row['payment_method_id'] === null ? null : (int)$row['payment_method_id'];
            $row['category_id'] = $row['category_id'] === null ? null : (int)$row['category_id'];
            $row['postings'] = $postsById[$row['id']] ?? [];
        }
        unset($row);
        return ['journals' => $rows, 'nextBeforeId' => $hasMore ? (int)end($rows)['id'] : null];
    }

    private function spaceCurrency(int $spaceId): string {
        $this->access->requireFinancialCapability($spaceId, 'workspace.read');
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $result = $q->executeQuery()->fetchOne();
        if ($result === false) {
            throw new DomainException('space_not_found');
        }
        return (string)$result;
    }

    /** @return array<string,mixed>|null */
    private function findAccount(int $spaceId, int $id): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'active', 'currency', 'kind')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        // Locking read so a concurrent leaf-to-group conversion is never missed
        // under REPEATABLE READ. SQLite does not support FOR UPDATE.
        if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        $result = $q->executeQuery()->fetchAssociative();
        return $result ?: null;
    }

    /** @return array<string,mixed>|null */
    private function findByKey(int $spaceId, string $key): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'request_hash')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('external_key', $q->createNamedParameter($key, IQueryBuilder::PARAM_STR)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    private function post(int $spaceId, int $journalId, int $accountId, int $amount, string $currency): void {
        $this->writer->insert('lf_postings', [
            'space_id' => $spaceId, 'journal_id' => $journalId,
            'account_id' => $accountId, 'amount_minor' => $amount, 'currency' => $currency,
        ]);
    }

    private function audit(int $spaceId, string $action, string $entity, int $entityId): void {
        $this->writer->insert('lf_audit', [
            'space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => $entity, 'entity_id' => $entityId, 'occurred_at' => time(),
        ]);
    }
}
