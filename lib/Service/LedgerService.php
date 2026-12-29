<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccountHierarchy;
use OCA\LibreFinance\Domain\Accounting\AccountNature;
use OCA\LibreFinance\Domain\Accounting\BuiltinAccountTemplates;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Domain\Currency\JournalPostingValidation;
use OCA\LibreFinance\Domain\Currency\RateQuote;
use OCP\DB\Exception as DatabaseException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class LedgerService {
    private const MAX_MINOR = 9000000000000;
    /** Version of the typed posting/snapshot rules stored with each rate-bearing posting. */
    public const POLICY_VERSION = 1;
    /** Upper bound of allocation rows per journal request; keeps reconciliation sums exact in int64. */
    public const MAX_ALLOCATIONS = 200;

    public function __construct(private IDBConnection $db,
        private WriteService $writer, private AccessService $access,
        private JournalClaimService $claims, private CategoryService $categories,
        private CustomFieldService $customFields,
        private PaymentMethodService $paymentMethods,
        private AccountReferenceGuard $accountGuard,
        private FiscalPeriodService $periods,
        // Autowired; optional so existing manual constructions without allocations stay valid.
        private ?DimensionService $dimensions = null,
        // Autowired; optional so manual constructions keep only the built-in templates.
        private ?AccountTemplateRegistry $templates = null,
        private ?AccountSchemeRegistry $schemes = null,
        private ?BusinessClock $clock = null,
        private ?AttributedCustomerService $attribution = null) {}

    /** Autowired; resolved lazily so older manual constructions stay valid. */
    private function clock(): BusinessClock {
        return $this->clock ??= \OCP\Server::get(BusinessClock::class);
    }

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

    /**
     * Account rows with their normalized own-unit and functional balances, read in ONE
     * statement (a single snapshot). Shared by the account list and the idempotent create
     * replay so both report identical balances. No capability check: callers authorize.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array{int,int}>} rows and exact
     *         [high, low] parts of out-of-range balances by account id
     */
    private function accountRowsWithBalances(int $spaceId, ?int $accountId): array {
        $qb = $this->db->getQueryBuilder();
        // One statement: account rows and per-account balances share a single
        // snapshot, so a rollup never mixes two committed tree states.
        $spaceParam = $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT);
        $qb->select('a.id', 'a.code', 'a.name', 'a.class', 'a.currency', 'a.is_bank', 'a.active', 'a.institution_name',
            'a.institution_code', 'a.branch_number', 'a.account_number', 'a.account_type', 'a.iban', 'a.swift_bic',
            'a.logo_version', 'a.kind', 'a.parent_id', 'a.nature')
            ->from('lf_accounts', 'a')
            ->where($qb->expr()->eq('a.space_id', $spaceParam))
            ->orderBy('a.code', 'ASC');
        if ($accountId !== null) {
            $qb->andWhere($qb->expr()->eq('a.id', $qb->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        }
        $postings = $qb->getTableName('lf_postings');
        // Own-unit amount of a posting for the account it hits (legacy semantics): the
        // typed original amount when its unit is the account's, the booked amount for an
        // untyped posting in the account's unit, and nothing otherwise, so a functional-only
        // leg on a foreign-unit account or another original unit is never mixed in.
        $ownExpr = '(CASE WHEN p.original_currency IS NOT NULL THEN'
            . ' (CASE WHEN p.original_currency = a.currency THEN p.original_minor ELSE 0 END)'
            . ' WHEN p.currency = a.currency THEN p.amount_minor ELSE 0 END)';
        $sqlite = $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE;
        if ($sqlite) {
            // SQLite raises "integer overflow" for SUM() before PHP sees a row, and TOTAL()
            // is floating point. Sum exact base-1e9 high/low parts instead (SQLite integer
            // division and modulo truncate toward zero, so both parts share the sign); each
            // part sum stays far inside the 64-bit range. Same statement, same snapshot.
            $qb->selectAlias($qb->createFunction('(SELECT COALESCE(SUM(' . $ownExpr . ' / 1000000000), 0) FROM ' . $postings . ' p'
                . ' WHERE p.account_id = a.id AND p.space_id = ' . $spaceParam . ')'), 'bal_hi')
                ->selectAlias($qb->createFunction('(SELECT COALESCE(SUM(' . $ownExpr . ' % 1000000000), 0) FROM ' . $postings . ' p'
                    . ' WHERE p.account_id = a.id AND p.space_id = ' . $spaceParam . ')'), 'bal_lo')
                ->selectAlias($qb->createFunction('(SELECT COALESCE(SUM(p.amount_minor / 1000000000), 0) FROM ' . $postings . ' p'
                    . ' WHERE p.account_id = a.id AND p.space_id = ' . $spaceParam . ')'), 'fbal_hi')
                ->selectAlias($qb->createFunction('(SELECT COALESCE(SUM(p.amount_minor % 1000000000), 0) FROM ' . $postings . ' p'
                    . ' WHERE p.account_id = a.id AND p.space_id = ' . $spaceParam . ')'), 'fbal_lo');
        } else {
            $qb->selectAlias($qb->createFunction('(SELECT COALESCE(SUM(' . $ownExpr . '), 0) FROM ' . $postings . ' p'
                . ' WHERE p.account_id = a.id AND p.space_id = ' . $spaceParam . ')'), 'balance_minor')
                ->selectAlias($qb->createFunction('(SELECT COALESCE(SUM(p.amount_minor), 0) FROM ' . $postings . ' p'
                    . ' WHERE p.account_id = a.id AND p.space_id = ' . $spaceParam . ')'), 'functional_balance_minor');
        }
        $accounts = $qb->executeQuery()->fetchAllAssociative();
        if ($sqlite) {
            foreach ($accounts as &$row) {
                foreach ([['bal', 'balance_minor'], ['fbal', 'functional_balance_minor']] as [$prefix, $target]) {
                    $h = (int)$row[$prefix . '_hi'];
                    $l = (int)$row[$prefix . '_lo'];
                    unset($row[$prefix . '_hi'], $row[$prefix . '_lo']);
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
                    $row[$target] = (($h < 0 || $l < 0) ? '-' : '')
                        . ($h === 0 ? (string)abs($l) : (string)abs($h) . str_pad((string)abs($l), 9, '0', STR_PAD_LEFT));
                }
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
            // Effective reporting nature; the stored override (if any) is exposed separately.
            $override = $account['nature'] ?? null;
            $account['nature_override'] = ($override === null || $override === '') ? null : (string)$override;
            $account['nature'] = AccountNature::effective((string)$account['class'], $account['nature_override']);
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
            // functional_balance_minor is the booked functional sum (a single functional
            // unit). The contract is an integer: a total outside the PHP range is never
            // returned capped as if it were the real balance, it is a balance_overflow.
            if (!is_int($account['functional_balance_minor'])) {
                $rawFunctional = (string)$account['functional_balance_minor'];
                if (!preg_match('/^([+-]?)0*(\d+?)(?:\.0+)?$/', $rawFunctional, $fm)) {
                    throw new DomainException('balance_overflow');
                }
                $fNormalized = ($fm[1] === '-' && $fm[2] !== '0' ? '-' : '') . $fm[2];
                if ($fNormalized !== (string)(int)$fNormalized) {
                    throw new DomainException('balance_overflow');
                }
                $account['functional_balance_minor'] = (int)$fNormalized;
            }
            $account = [...$account, ...CurrencyMetadata::readMetadata((string)$account['currency'])];
        }
        unset($account);
        return [$accounts, $overParts];
    }

    /** @return array<int, array<string, mixed>> */
    public function accounts(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        [$accounts, $overParts] = $this->accountRowsWithBalances($spaceId, null);
        // Group rollups: only postable leaves contribute, each once per ancestor,
        // so a parent and its children are never double counted. Exact integers.
        // Own-unit balances of different units are never summed: a leaf contributes to an
        // ancestor only when both share the same unit (no conversion policy is invented).
        $parentOf = [];
        $currencyOf = [];
        foreach ($accounts as $account) {
            $parentOf[$account['id']] = $account['parent_id'];
            $currencyOf[$account['id']] = (string)$account['currency'];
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
                if ($currencyOf[$cursor] === (string)$account['currency']) {
                    $addParts($high, $low, $cursor, $bh, $bl);
                }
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
        string $kind = AccountHierarchy::KIND_LEAF, ?int $parentId = null, ?string $clientRequestId = null): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        if ($clientRequestId !== null && preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $clientRequestId) !== 1) {
            throw new DomainException('invalid_client_request_id');
        }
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
        // Immutable fingerprint of the normalized create request, stored with the token: a
        // retry is exact when it matches the fingerprint, whatever later edits changed.
        $sortedDetails = $details;
        ksort($sortedDetails);
        $fingerprint = hash('sha256', json_encode([$code, $name, $class, $isBank, $active, $kind, $parentId, $sortedDetails],
            JSON_THROW_ON_ERROR));
        $requestedColumns = array_keys($details);
        $replay = fn (array $stored): array => $this->replayCreatedAccount($spaceId, $stored, $fingerprint, $requestedColumns);
        if ($clientRequestId !== null && $parentId !== null) {
            // A committed first attempt is replayed without the workspace lock: a replay writes
            // nothing, so it must not wait on (or time out behind) a concurrent hierarchy edit.
            // The lookup runs in its own transaction so it reads the primary, not a lagging replica.
            try {
                $this->db->beginTransaction();
                $stored = $this->accountByClientRequest($spaceId, $clientRequestId);
                $early = $stored !== null ? $replay($stored) : null;
                $this->db->commit();
            } catch (\Throwable $lookupError) {
                $this->abortTransaction();
                throw $lookupError;
            }
            if ($early !== null) {
                return $early;
            }
        }
        $this->db->beginTransaction();
        try {
            if ($clientRequestId !== null && $parentId !== null) {
                // A first attempt validates depth against the ancestor chain: take the workspace
                // lock before the re-read of the token (concurrent first attempts serialize here)
                // so the chain is current and exactly one of them inserts.
                $this->lockHierarchy($spaceId);
            }
            if ($clientRequestId !== null) {
                // Read on the primary inside the transaction: a committed first attempt whose
                // response was lost is returned unchanged and nothing is written again.
                $stored = $this->accountByClientRequest($spaceId, $clientRequestId);
                if ($stored !== null) {
                    $result = $replay($stored);
                    $this->db->commit();
                    return $result;
                }
            }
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
            if ($clientRequestId !== null) {
                // The request record lives apart from the account row, so deleting an unused
                // account later cannot make a late retry create a second account.
                $this->writer->insert('lf_acct_requests', [
                    'space_id' => $spaceId, 'client_request_id' => $clientRequestId,
                    'request_hash' => $fingerprint, 'account_id' => $id, 'created_at' => time(),
                ]);
            }
            $this->audit($spaceId, 'account.created', 'account', $id);
            $this->db->commit();
            return ['id' => $id, 'code' => $code, 'name' => $name, 'class' => $class,
                'currency' => $currency, 'is_bank' => $isBank, 'active' => $active, 'balance_minor' => 0,
                'kind' => $kind, 'parent_id' => $parentId, ...$details];
        } catch (\Throwable $e) {
            $this->abortTransaction();
            if ($clientRequestId !== null && $e instanceof DatabaseException
                && $e->getReason() === DatabaseException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                // A concurrent attempt with the same token may have committed first. Only the
                // token decides: an unrelated duplicate code keeps its normal conflict error.
                // The lookup runs in its own transaction: an active transaction routes reads to
                // the primary, so a lagging read replica cannot hide the winner's committed row.
                try {
                    $this->db->beginTransaction();
                    $stored = $this->accountByClientRequest($spaceId, $clientRequestId);
                    // Replay inside the same transaction so the account and balance are read on the primary too.
                    $recovered = $stored !== null ? $replay($stored) : null;
                    $this->db->commit();
                } catch (\Throwable $lookupError) {
                    $this->abortTransaction();
                    throw $lookupError;
                }
                if ($recovered !== null) {
                    return $recovered;
                }
            }
            if ($e instanceof DatabaseException && $e->getReason() === DatabaseException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                // The account code is unique per workspace: a duplicate is a plain conflict.
                throw new DomainException('account_code_conflict', previous: $e);
            }
            // Nothing was stored; a hierarchy lock timeout (or a raw driver COMMIT
            // contention error) is a retryable conflict.
            if (!($e instanceof DomainException) && AccountReferenceGuard::isRetryableLockFailure($e)) {
                throw new DomainException('account_reference_busy', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * The request record of a previous attempt with this token, with the account it created
     * (null once that account was deleted).
     *
     * @return array<string,mixed>|null
     */
    private function accountByClientRequest(int $spaceId, string $clientRequestId): ?array {
        $r = $this->db->getQueryBuilder();
        $r->select('request_hash', 'account_id')->from('lf_acct_requests')
            ->where($r->expr()->eq('space_id', $r->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($r->expr()->eq('client_request_id', $r->createNamedParameter($clientRequestId)));
        $request = $r->executeQuery()->fetchAssociative();
        if ($request === false) {
            return null;
        }
        // Only the immutable request record is read here; the account and its balance are
        // read together, in one statement, by replayCreatedAccount.
        return ['request_hash' => (string)$request['request_hash'], 'account_id' => (int)$request['account_id']];
    }

    /**
     * A reused token must carry the same normalized create request, compared with the
     * immutable fingerprint stored at creation (never with mutable account fields, so a
     * later rename or move does not turn an exact retry into a conflict). The account is
     * returned as it is now (all fields, including the balance, from the same moment) and
     * is never modified; when it was deleted meanwhile the result is terminal and nothing
     * is created again.
     *
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    private function replayCreatedAccount(int $spaceId, array $request, string $fingerprint, array $requestedColumns = []): array {
        if (!hash_equals((string)$request['request_hash'], $fingerprint)) {
            throw new DomainException('idempotency_conflict');
        }
        // Account fields and own-unit balance in one statement, with the same query and
        // normalization as the account list; a missing row means the account was deleted.
        [$rows, $overParts] = $this->accountRowsWithBalances($spaceId, (int)$request['account_id']);
        if ($rows === []) {
            throw new DomainException('account_create_request_consumed');
        }
        $stored = $rows[0];
        if (isset($overParts[(int)$stored['id']])) {
            throw new DomainException('balance_overflow');
        }
        $details = [];
        foreach (['institution_name', 'institution_code', 'branch_number', 'account_number', 'account_type', 'iban', 'swift_bic'] as $column) {
            if ($stored[$column] !== null) {
                $details[$column] = (string)$stored[$column];
            } elseif (in_array($column, $requestedColumns, true)) {
                // A field the caller supplied (even explicitly cleared) keeps its key, as in the
                // first response; a field the caller did not supply stays omitted.
                $details[$column] = null;
            }
        }
        return ['id' => (int)$stored['id'], 'code' => (string)$stored['code'], 'name' => (string)$stored['name'],
            'class' => (string)$stored['class'], 'currency' => (string)$stored['currency'],
            'is_bank' => (bool)$stored['is_bank'], 'active' => (bool)$stored['active'], 'balance_minor' => (int)$stored['balance_minor'],
            'kind' => (string)($stored['kind'] ?? AccountHierarchy::KIND_LEAF),
            'parent_id' => $stored['parent_id'] === null ? null : (int)$stored['parent_id'], ...$details];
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
        if ($kind !== null || $parentProvided || $active === true) {
            // Omitted parent differs from an explicit null (move to root). Bank details
            // are validated before any write; they are normalized again inside the helper.
            // A possible reactivation (active true) also takes this ordered-lock path: it
            // must reserve the stored parent in ascending id order like a posting does.
            if ($kind !== null || $parentProvided) {
                self::normalizeBankDetails($bankDetails, true);
            }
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
            if (!($e instanceof DomainException) && AccountReferenceGuard::isRetryableLockFailure($e)) {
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
                // reserve() above wrote the account row. PostgreSQL raises 40001 there for a
                // posting committed after the snapshot; InnoDB does not, so on MySQL/MariaDB
                // the SUM is safe only because no plain read precedes the reservations in
                // this transaction (the atomic edit's first read is a locking read).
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
        // Plan every account row a move may lock BEFORE the transaction (an autocommit
        // read pins no snapshot). A journal reserves its accounts in ascending id order,
        // so the edit must too: locking the edited account first and the target parent
        // chain afterwards could deadlock with a posting naming both accounts.
        $lockPlan = [$accountId];
        // A reactivation without a requested parent re-validates the STORED parent group, which
        // must be reserved in the same ascending order (an explicit move to the root or to
        // another parent is independent of the old parent).
        $needsStoredParent = $active === true && !$parentProvided;
        if (($parentProvided && $parentId !== null) || $needsStoredParent) {
            try {
                $plannedMap = $this->parentMap($spaceId, false);
                if (array_key_exists($accountId, $plannedMap)) {
                    if ($parentProvided && $parentId !== null) {
                        $lockPlan = array_merge($lockPlan, $this->ancestorChain($plannedMap, $parentId, $accountId));
                    } elseif ($plannedMap[$accountId] !== null) {
                        $lockPlan[] = $plannedMap[$accountId];
                    }
                }
            } catch (DomainException) {
                // Invalid targets are reported by the validation below; lock only the account.
                $lockPlan = [$accountId];
            }
            $lockPlan = array_values(array_unique($lockPlan));
            sort($lockPlan, SORT_NUMERIC);
        }
        $this->db->beginTransaction();
        try {
            $this->lockHierarchy($spaceId);
            // Reserve the planned account rows (ascending ids) before the first consistent
            // read. In MariaDB REPEATABLE READ a plain read before reservation would pin
            // a snapshot that misses a posting committed while acquiring the lock.
            // Include inactive rows so an explicit reactivation remains possible.
            foreach ($lockPlan as $planned) {
                if ($planned === $accountId) {
                    $this->accountGuard->reserve($spaceId, $accountId, false, true);
                    continue;
                }
                try {
                    $this->accountGuard->reserve($spaceId, $planned);
                } catch (DomainException $e) {
                    // An inactive or vanished target is reported as invalid_parent by the move.
                    if ($e->getMessage() !== 'account_not_found') {
                        throw $e;
                    }
                }
            }
            // The plan was read before the workspace lock. Verify it against the tree read now,
            // after the workspace lock and the planned reservations (so this first consistent
            // read is current): when another hierarchy change committed meanwhile and the move
            // needs account rows outside the plan, taking them now would break the ascending
            // lock order, so the edit reports a retryable conflict (a fresh attempt re-plans).
            if ($parentProvided && $parentId !== null) {
                try {
                    $lockedMap = $this->parentMap($spaceId, false);
                    if (array_key_exists($accountId, $lockedMap)) {
                        $required = array_merge([$accountId], $this->ancestorChain($lockedMap, $parentId, $accountId));
                        if (array_diff($required, $lockPlan) !== []) {
                            throw new DomainException('account_reference_busy');
                        }
                    }
                } catch (DomainException $e) {
                    // Invalid targets are reported by the validation below.
                    if ($e->getMessage() === 'account_reference_busy') {
                        throw $e;
                    }
                }
            }
            if ($needsStoredParent) {
                // Revalidate under the workspace lock: a parent that changed after the plan was
                // read would need a reservation outside the ascending order (retryable conflict).
                $lockedParents = $this->parentMap($spaceId, false);
                $storedNow = $lockedParents[$accountId] ?? null;
                if ($storedNow !== null && !in_array($storedNow, $lockPlan, true)) {
                    throw new DomainException('account_reference_busy');
                }
            }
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
                // Only an actual parent change is a move (and needs an active source);
                // restating the stored parent must not block a metadata edit of an
                // inactive account.
                $current = $this->accountRow($spaceId, $accountId);
                if ($current === null) {
                    throw new DomainException('account_not_found');
                }
                if ($current['parent_id'] !== $parentId) {
                    $this->applyMoveLocked($spaceId, $accountId, $parentId);
                }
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
            if (!($e instanceof DomainException) && AccountReferenceGuard::isRetryableLockFailure($e)) {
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
            if (!($e instanceof DomainException) && AccountReferenceGuard::isRetryableLockFailure($e)) {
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
            if (!($e instanceof DomainException) && AccountReferenceGuard::isRetryableLockFailure($e)) {
                throw new DomainException('account_reference_busy', previous: $e);
            }
            throw $e;
        }
    }

    /** Transaction-owned kind change; the caller holds the hierarchy lock and owns commit/rollback. */
    private function applyKindLocked(int $spaceId, int $accountId, string $kind): void {
        // An inactive empty group may still be converted back to a leaf, so that
        // direction uses a workspace-scoped lock that can read inactive rows.
        // The row is reserved regardless of status: an inactive group may keep its kind
        // (e.g. a rename that restates kind=group). Only a leaf-to-group conversion
        // requires an active source account.
        $this->accountGuard->reserve($spaceId, $accountId, false, true);
        $row = $this->accountRow($spaceId, $accountId);
        if ($row === null) {
            throw new DomainException('account_not_found');
        }
        if ($row['kind'] !== $kind) {
            if ($kind === AccountHierarchy::KIND_GROUP) {
                if (!$row['active']) {
                    throw new DomainException('account_not_found');
                }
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
            if (!($e instanceof DomainException) && AccountReferenceGuard::isRetryableLockFailure($e)) {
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
     * Built-in starters plus templates registered by enabled apps.
     *
     * @return list<array<string,mixed>>
     */
    private function accountTemplateCatalog(): array {
        return array_values($this->templates?->all() ?? BuiltinAccountTemplates::all());
    }

    /** @return array<string,mixed> */
    private function accountTemplate(string $templateId): array {
        foreach ($this->accountTemplateCatalog() as $template) {
            if ($template['id'] === $templateId) {
                return $template;
            }
        }
        throw new DomainException('template_not_found');
    }

    /** @return list<array{id:string,version:int,appId:string,label:?string,accountCount:int,groupCount:int}> */
    public function accountTemplates(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        $result = [];
        foreach ($this->accountTemplateCatalog() as $template) {
            $groups = count(array_filter($template['accounts'],
                static fn (array $a): bool => ($a['kind'] ?? AccountHierarchy::KIND_LEAF) === AccountHierarchy::KIND_GROUP));
            $result[] = ['id' => $template['id'], 'version' => $template['version'],
                'appId' => (string)($template['appId'] ?? BuiltinAccountTemplates::APP_ID),
                'label' => $template['label'] ?? null,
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
        $template = $this->accountTemplate($templateId);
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
        $template = $this->accountTemplate($templateId);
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
            $mapped = 0;
            foreach ($preview['create'] as $account) {
                $parentId = $account['parent'] === null ? null : $ids[$account['parent']];
                try {
                    $this->writer->insert('lf_accounts', [
                        'space_id' => $spaceId, 'code' => $account['code'], 'name' => $account['name'],
                        'class' => $account['class'], 'currency' => $currency, 'is_bank' => 0, 'active' => 1,
                        'kind' => $account['kind'], 'parent_id' => $parentId, 'nature' => $account['nature'],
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
                foreach ($account['mappings'] as $mapping) {
                    // A brand-new account has no mapping yet, so no validity range can overlap.
                    $this->writer->insert('lf_account_mappings', [
                        'space_id' => $spaceId, 'account_id' => $id, 'scheme' => $mapping['scheme'],
                        'code' => $mapping['code'], 'valid_from' => $template['mappingsValidFrom'],
                        'valid_through' => null, 'created_by' => $this->access->uid(), 'created_at' => time(),
                    ]);
                    $this->audit($spaceId, 'account.mapping.created', 'account_mapping',
                        (int)$this->db->lastInsertId('*PREFIX*lf_account_mappings'));
                    $mapped++;
                }
            }
            $this->db->commit();
            return ['templateId' => $preview['template_id'], 'version' => $preview['version'],
                'created' => $created, 'unchanged' => $preview['unchanged'], 'mapped' => $mapped];
        } catch (\Throwable $e) {
            // Cleanup must never replace the original error. A failed COMMIT (e.g.
            // SQLITE_BUSY) can leave DBAL at nesting level zero while the driver
            // transaction is still open, so rollBack() may throw; release it directly.
            $this->abortTransaction();
            // Transient lock failures anywhere in the transaction (including the
            // locking recomputation) are a retryable conflict; other DB errors pass through.
            // Includes a raw driver exception propagated by COMMIT (e.g. SQLITE_BUSY).
            if (!($e instanceof DomainException) && AccountReferenceGuard::isRetryableLockFailure($e)) {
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
        $preview['create'] = $this->templateExtras($template, $preview['create']);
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
        $extras = array_map(static fn (array $a): array => [$a['code'], $a['nature'], $a['mappings']], $preview['create']);
        $preview['digest'] = hash('sha256', $spaceId . '|' . $preview['digest'] . '|'
            . json_encode($digestRows, JSON_THROW_ON_ERROR) . '|'
            . json_encode([$template['mappingsValidFrom'] ?? null, $extras], JSON_THROW_ON_ERROR));
        return ['preview' => $preview, 'ids' => $ids, 'classes' => $classes, 'inactiveParent' => $inactiveParent];
    }

    /**
     * Attach the template's nature override and scheme mappings to each account
     * to create. A mapping whose scheme is not installed, or whose code the
     * scheme rejects, makes the whole template unusable for now.
     *
     * @param array<string,mixed> $template
     * @param list<array<string,mixed>> $create
     * @return list<array<string,mixed>>
     */
    private function templateExtras(array $template, array $create): array {
        $byCode = [];
        foreach ($template['accounts'] as $raw) {
            $byCode[strtoupper(trim((string)($raw['code'] ?? '')))] = $raw;
        }
        foreach ($create as $i => $account) {
            $raw = $byCode[$account['code']] ?? [];
            $nature = $raw['nature'] ?? null;
            $create[$i]['nature'] = $nature === null ? null : AccountNature::assertValid((string)$nature);
            $mappings = [];
            foreach ($raw['mappings'] ?? [] as $scheme => $code) {
                $code = trim((string)$code);
                $descriptor = $this->schemes?->get((string)$scheme);
                if ($descriptor === null) {
                    throw new DomainException('template_scheme_unavailable');
                }
                if (!$descriptor->isValidCode($code)) {
                    throw new DomainException('invalid_account_scheme_code');
                }
                $mappings[] = ['scheme' => (string)$scheme, 'code' => $code];
            }
            usort($mappings, static fn (array $a, array $b): int => strcmp($a['scheme'], $b['scheme']));
            if ($mappings !== [] && !isset($template['mappingsValidFrom'])) {
                throw new DomainException('invalid_template');
            }
            $create[$i]['mappings'] = $mappings;
        }
        return $create;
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
        // On SQLite the same-value write is also the first statement of the transaction:
        // it becomes the writer before any hierarchy or plan read, so an unrelated
        // journal committing in between cannot make a deferred read-to-write upgrade fail.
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
            // Revoked connections stay referenced: their lifecycle audit rows
            // (lfb_connection_events) must keep a valid account, so physical
            // deletion is blocked while any connection row exists.
            'lfb_connections' => ['bank_account_id' => 'bank_connections'],
            'lf_accrual_settings' => ['receivable_account_id' => 'accrual_settings',
                'payable_account_id' => 'accrual_settings', 'sales_tax_account_id' => 'accrual_settings',
                'withheld_asset_account_id' => 'accrual_settings', 'withheld_debt_account_id' => 'accrual_settings',
                'opening_account_id' => 'accrual_settings'],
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
                $q->select($column)->from($table)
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
        array $allocations = [],
    ): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $allocations = self::normalizeAllocations($allocations, 2);
        if ($debitId <= 0 || $creditId <= 0 || $debitId === $creditId) {
            throw new DomainException('invalid_postings');
        }
        if ($amountMinor <= 0 || $amountMinor > self::MAX_MINOR) {
            throw new DomainException('invalid_amount');
        }
        $dateValue = str_contains($date, "\0") ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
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
        self::requireUnreservedHistoricalKey($externalKey);
        self::requireUnreservedClosingKey($externalKey);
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
        // Only a request that carries allocations changes its fingerprint, so replays of
        // unallocated requests keep their stored hash.
        if ($allocations !== []) $hashData[] = ['allocations', $allocations];
        $hash = hash('sha256', json_encode($hashData, JSON_THROW_ON_ERROR));
        // Backward-compatible replay of uncategorized journals posted by v0.5.
        $legacyHash = ($categoryId === null && $customFields === [] && $notesMarkdown === '' && $paymentMethodId === null
            && $allocations === [])
            ? hash('sha256', json_encode(
            [$debitId, $creditId, $amountMinor, $date, $memo, $currency],
            JSON_THROW_ON_ERROR,
        )) : null;
        // Thin adapter: the two legacy legs are identity legs in the
        // workspace unit. The request_hash and error codes stay unchanged.
        $legs = [
            self::leg($debitId, $amountMinor, 'conversion'),
            self::leg($creditId, -$amountMinor, 'conversion'),
        ];
        return $this->commitJournal($spaceId, $date, $memo, $externalKey, $legs, $hash, $legacyHash,
            $categoryId, $customFields, $notesMarkdown, $paymentMethodId, $currency, true, false, $allocations);
    }

    /**
     * Read-only lookup of an already committed two-leg journal for an
     * idempotency key, applying the same request_hash comparison as
     * createJournal (uncategorized, no custom fields or notes). Returns the
     * journal id on an exact match, null when no journal holds the key, and
     * throws idempotency_conflict when the key was used for a different
     * request. Writes nothing; call it with no open transaction.
     */
    public function committedJournalReplayId(int $spaceId, int $debitId, int $creditId,
        int $amountMinor, string $date, string $memo, string $externalKey): ?int {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        // Own short transaction so a lagging read replica cannot hide a winner.
        $existing = $this->findByKeyOnPrimary($spaceId, $externalKey);
        if ($existing === null) {
            return null;
        }
        $currency = $this->spaceCurrency($spaceId);
        $memo = trim($memo);
        $hash = hash('sha256', json_encode(
            [$debitId, $creditId, $amountMinor, $date, $memo, $currency, null], JSON_THROW_ON_ERROR));
        $legacyHash = hash('sha256', json_encode(
            [$debitId, $creditId, $amountMinor, $date, $memo, $currency], JSON_THROW_ON_ERROR));
        if ($existing['request_hash'] !== $hash && $existing['request_hash'] !== $legacyHash) {
            throw new DomainException('idempotency_conflict');
        }
        return (int)$existing['id'];
    }

    /**
     * Authoritative multi-line journal boundary. Legs use the keys accountId,
     * functionalMinor, kind and, per kind, originalCurrency, originalScale,
     * originalMinor, rateId, reason and evidence (docs/SCHEMA.md). Account
     * identity, quote scope/pair/date, bounds and the zero functional sum are
     * revalidated in the posting transaction. A changed retry is a conflict.
     *
     * @param list<array<string,mixed>> $legs
     * @return array<string,mixed>
     */
    public function postJournal(int $spaceId, string $date, string $memo, string $externalKey,
        array $legs, ?int $categoryId = null, array $customFields = [], ?string $notesMarkdown = null,
        array $allocations = []): array {
        return $this->postJournalGuarded($spaceId, $date, $memo, $externalKey, $legs, $categoryId,
            $customFields, $notesMarkdown, null, $allocations);
    }

    /**
     * Imported historical cash journal (cash-basis posting of one source transaction, transfer or opening
     * balance). Same boundary as postJournal (ledger.post, period lock, replay by key, balanced legs), with
     * two narrow history allowances: a bank leg may be on an account that is inactive (archived at the source;
     * it is never reactivated) and the category may be inactive or a parent (resolveForHistoricalPosting).
     * Every non-bank leg must still be an active leaf account.
     *
     * @param list<array<string,mixed>> $legs
     * @return array<string,mixed>
     */
    public function postHistoricalJournal(int $spaceId, string $date, string $memo, string $externalKey,
        array $legs, ?int $categoryId = null): array {
        return $this->postJournalGuarded($spaceId, $date, $memo, $externalKey, $legs, $categoryId,
            [], null, null, [], true);
    }

    /**
     * Year-end result closing journal (YearEndClosingService). Same boundary as postJournal
     * (ledger.post, period lock, replay by key, balanced active leaf legs); only this entry
     * point may write a key with the reserved CLOSING_KEY_PREFIX. The guard runs inside the posting
     * transaction after the account reservations.
     *
     * @param list<array<string,mixed>> $legs
     * @return array<string,mixed>
     */
    public function postYearClosingJournal(int $spaceId, string $date, string $memo, string $externalKey,
        array $legs, ?\Closure $guard = null): array {
        if (strncmp($externalKey, self::CLOSING_KEY_PREFIX, strlen(self::CLOSING_KEY_PREFIX)) !== 0) {
            throw new DomainException('invalid_idempotency_key');
        }
        return $this->postJournalGuarded($spaceId, $date, $memo, $externalKey, $legs, null,
            [], null, $guard, [], false, true);
    }

    /** Key prefix of year-end closing journals; only postYearClosingJournal may write it. */
    public const CLOSING_KEY_PREFIX = 'year-close:';

    /** Historical cash-posting key prefixes: only postHistoricalJournal may write them. */
    private const HISTORICAL_KEY_PREFIXES = [HistoricalCashPostingService::TRANSACTION,
        HistoricalCashPostingService::TRANSFER, HistoricalCashPostingService::OPENING];

    /**
     * A journal key of historical cash posting identifies an imported source transaction,
     * transfer or opening (and receives its imported custom-field values), so an ordinary
     * journal may never claim one. Case-insensitive, like the LIKE exclusions on MySQL.
     */
    private static function requireUnreservedClosingKey(string $externalKey): void {
        if (strncasecmp($externalKey, self::CLOSING_KEY_PREFIX, strlen(self::CLOSING_KEY_PREFIX)) === 0) {
            throw new DomainException('reserved_journal_key');
        }
    }

    private static function requireUnreservedHistoricalKey(string $externalKey): void {
        foreach (self::HISTORICAL_KEY_PREFIXES as $prefix) {
            if (strncasecmp($externalKey, $prefix, strlen($prefix)) === 0) {
                throw new DomainException('reserved_journal_key');
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $legs
     * @return array<string,mixed>
     */
    private function postJournalGuarded(int $spaceId, string $date, string $memo, string $externalKey,
        array $legs, ?int $categoryId, array $customFields, ?string $notesMarkdown, ?\Closure $guard,
        array $allocations = [], bool $historical = false, bool $closing = false): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $allocations = self::normalizeAllocations($allocations, is_array($legs) ? count($legs) : 0);
        $dateValue = str_contains($date, "\0") ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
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
        if (!$historical) {
            self::requireUnreservedHistoricalKey($externalKey);
        }
        if (!$closing) {
            self::requireUnreservedClosingKey($externalKey);
        }
        if (!array_is_list($legs) || count($legs) < 2 || count($legs) > JournalPostingValidation::MAX_LEGS) {
            throw new DomainException('invalid_journal_legs');
        }
        $normalized = [];
        foreach ($legs as $leg) {
            $normalized[] = self::normalizeLeg($leg);
        }
        $currency = $this->spaceCurrency($spaceId);
        if ($categoryId !== null) {
            if ($categoryId < 1) {
                throw new DomainException('category_not_found');
            }
            // Mutable category state is resolved after replay detection.
        }
        if (array_filter($normalized, static fn(array $l): bool => $l['rateId'] !== null) !== []) {
            $this->access->requireFinancialCapability($spaceId, 'currency.rates.read');
        }
        ksort($customFields, SORT_NATURAL);
        // Order-insensitive fingerprint of the complete intent, including the
        // policy version, unit, original/booked values, quote IDs and basis.
        $encoded = array_map(static fn(array $l): string => json_encode(array_values($l), JSON_THROW_ON_ERROR), $normalized);
        if ($allocations !== []) {
            // Bind each allocation to its owning leg (not to a positional index) so a retry that
            // reorders equal legs cannot move an allocation to another posting and still replay.
            $bound = [];
            foreach ($encoded as $i => $legEncoding) {
                $own = [];
                foreach ($allocations as $a) {
                    if ($a['legIndex'] === $i) {
                        $own[] = json_encode([$a['definitionId'], $a['valueId'], $a['amountMinor']], JSON_THROW_ON_ERROR);
                    }
                }
                sort($own, SORT_STRING);
                $bound[] = json_encode([$legEncoding, $own], JSON_THROW_ON_ERROR);
            }
            $encoded = $bound;
        }
        sort($encoded, SORT_STRING);
        $fingerprint = ['journal.v2', self::POLICY_VERSION, $currency, $date, $memo,
            $categoryId, $customFields, $notesMarkdown, $encoded];
        if ($allocations !== []) {
            $fingerprint[] = 'allocations.v2';
        }
        $hash = hash('sha256', json_encode($fingerprint, JSON_THROW_ON_ERROR));
        return $this->commitJournal($spaceId, $date, $memo, $externalKey, $normalized, $hash, null,
            $categoryId, $customFields, $notesMarkdown, null, $currency, false, true, $allocations, $guard,
            $historical);
    }

    /**
     * Shape validation of the typed allocation structure, a flat list of
     * {legIndex, definitionId, valueId, amountMinor} (legIndex is the 0-based
     * position of the owning posting; createJournal: 0 debit, 1 credit). Returns a
     * deterministic order so the idempotency fingerprint is order-insensitive.
     * Reconciliation and id resolution happen inside the posting transaction.
     *
     * @return list<array{legIndex:int,definitionId:int,valueId:int,amountMinor:int}>
     */
    private static function normalizeAllocations(mixed $allocations, int $legCount): array {
        if ($allocations === [] || $allocations === null) {
            return [];
        }
        if (!is_array($allocations) || !array_is_list($allocations) || count($allocations) > self::MAX_ALLOCATIONS) {
            throw new DomainException('invalid_allocation');
        }
        $out = [];
        foreach ($allocations as $a) {
            if (!is_array($a) || array_diff(array_keys($a), ['legIndex', 'definitionId', 'valueId', 'amountMinor']) !== []
                || !isset($a['legIndex'], $a['definitionId'], $a['valueId'], $a['amountMinor'])
                || !is_int($a['legIndex']) || !is_int($a['definitionId']) || !is_int($a['valueId'])
                || !is_int($a['amountMinor'])) {
                throw new DomainException('invalid_allocation');
            }
            if ($a['legIndex'] < 0 || $a['legIndex'] >= $legCount || $a['definitionId'] < 1 || $a['valueId'] < 1) {
                throw new DomainException('invalid_allocation');
            }
            if ($a['amountMinor'] === 0) {
                throw new DomainException('allocation_zero_amount');
            }
            if (abs($a['amountMinor']) > self::MAX_MINOR) {
                throw new DomainException('invalid_amount');
            }
            $out[] = ['legIndex' => $a['legIndex'], 'definitionId' => $a['definitionId'],
                'valueId' => $a['valueId'], 'amountMinor' => $a['amountMinor']];
        }
        usort($out, static fn(array $x, array $y): int => [$x['legIndex'], $x['definitionId'], $x['valueId']]
            <=> [$y['legIndex'], $y['definitionId'], $y['valueId']]);
        return $out;
    }

    /**
     * Inside the posting transaction: reconcile every (posting, definition) group exactly to the
     * owning posting amount (sum of at most MAX_ALLOCATIONS values bounded by MAX_MINOR, so exact
     * in 64-bit integers), then resolve each value as a new fact on the posting date.
     *
     * @param list<array<string,mixed>> $legs
     * @param list<array{legIndex:int,definitionId:int,valueId:int,amountMinor:int}> $allocations
     * @return list<array<string,mixed>> allocations with their immutable snapshot
     */
    private function resolveAllocations(int $spaceId, string $date, array $legs, array $allocations): array {
        if ($this->dimensions === null) {
            throw new \LogicException('dimension_service_unavailable');
        }
        $groups = [];
        foreach ($allocations as $a) {
            $groups[$a['legIndex'] . ':' . $a['definitionId']][] = $a;
        }
        $resolved = [];
        foreach ($groups as $group) {
            $leg = $legs[$group[0]['legIndex']];
            $total = (int)$leg['functionalMinor'];
            $sum = 0;
            $seen = [];
            foreach ($group as $a) {
                if (isset($seen[$a['valueId']])) {
                    throw new DomainException('allocation_ambiguous');
                }
                $seen[$a['valueId']] = true;
                if (($a['amountMinor'] > 0) !== ($total > 0)) {
                    throw new DomainException('allocation_sign_mismatch');
                }
                $sum += $a['amountMinor'];
            }
            if (abs($sum) > abs($total)) {
                throw new DomainException('allocation_over_allocated');
            }
            if ($sum !== $total) {
                throw new DomainException('allocation_gap');
            }
            $ancestors = [];
            foreach ($group as $a) {
                $snapshot = $this->dimensions->resolveForAllocation($spaceId, $a['definitionId'], $a['valueId'], $date);
                $ancestors[$a['valueId']] = $snapshot['ancestorIds'];
                $resolved[] = $a + ['snapshot' => $snapshot];
            }
            // A value and its own ancestor in one split would count the amount twice.
            foreach ($ancestors as $valueId => $chain) {
                if (array_intersect($chain, array_keys($seen)) !== []) {
                    throw new DomainException('allocation_ambiguous');
                }
            }
        }
        return $resolved;
    }

    /**
     * Read-only preview of a proposed opening-balance journal. Nothing is
     * written and a source snapshot alone never authorizes a write: the caller
     * proposes natural balances (assets as debit balances, liabilities and
     * equity as credit balances; a negative amount is an abnormal balance), a
     * cut-off date and one equity counterpart. A missing or ambiguous amount
     * stays unresolved and blocks confirmation.
     *
     * @param list<array<string,mixed>> $balances
     * @return array<string,mixed>
     */
    public function previewOpeningBalances(int $spaceId, string $date, int $counterpartAccountId, array $balances,
        array $customFields = []): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        $preview = $this->computeOpening($spaceId, $date, $counterpartAccountId, $balances, true, $customFields)['preview'];
        // The same journal custom-field validation as the posting transaction, so a preview that
        // can be confirmed will not fail later on a missing required value.
        try {
            $this->customFields->validateValues($spaceId, $customFields, true, 0, 'journal');
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'required_custom_field') {
                throw $e;
            }
            $preview['canConfirm'] = false;
        }
        return $preview;
    }

    /**
     * Confirm exactly the previewed opening balances as one balanced journal
     * through the authoritative posting boundary. The idempotency key derives
     * from the previewed intent, so a replay returns the same journal and a
     * changed amount, date, counterpart or account set no longer matches the
     * preview hash (preview_stale). Accounts must have no posted history; this
     * is re-checked in the posting transaction under the account reservations.
     *
     * @param list<array<string,mixed>> $balances
     * @return array<string,mixed>
     */
    public function confirmOpeningBalances(int $spaceId, string $date, int $counterpartAccountId, array $balances,
        string $previewHash, bool $confirmed, array $customFields = []): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        if (!$confirmed) {
            throw new DomainException('confirmation_required');
        }
        if (!preg_match('/^[0-9a-f]{64}$/D', $previewHash)) {
            throw new DomainException('invalid_preview_hash');
        }
        $computed = $this->computeOpening($spaceId, $date, $counterpartAccountId, $balances, false, $customFields);
        $preview = $computed['preview'];
        if (!hash_equals($preview['previewHash'], $previewHash)) {
            throw new DomainException('preview_stale');
        }
        if ($preview['unresolvedCount'] > 0) {
            throw new DomainException('opening_unresolved');
        }
        if ($computed['legs'] === []) {
            throw new DomainException('opening_empty');
        }
        $lineIds = $computed['lineIds'];
        $result = $this->postJournalGuarded($spaceId, $date, 'Opening balances as of ' . $date,
            'opening:' . substr($previewHash, 0, 48), $computed['legs'], null, $customFields, null,
            function () use ($spaceId, $lineIds): void {
                $this->assertNoOpeningHistory($spaceId, $lineIds, true);
            });
        return ['journalId' => (int)$result['id'], 'replayed' => (bool)$result['replayed'],
            'cutoffDate' => $date, 'previewHash' => $previewHash,
            'auditAction' => 'journal.posted', 'auditEntityId' => (int)$result['id']];
    }

    /** @param list<int> $accountIds */
    private function assertNoOpeningHistory(int $spaceId, array $accountIds, bool $lock = false): void {
        if ($accountIds === []) {
            return;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_postings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('account_id', $q->createNamedParameter($accountIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->setMaxResults(1);
        if ($lock && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            // Current read: a plain read could use a stale REPEATABLE READ snapshot.
            $q->forUpdate();
        }
        if ($q->executeQuery()->fetchOne() !== false) {
            throw new DomainException('opening_history_exists');
        }
    }

    /**
     * @param list<array<string,mixed>> $balances
     * @return array{preview:array<string,mixed>,legs:list<array<string,mixed>>,lineIds:list<int>}
     */
    private function computeOpening(int $spaceId, string $date, int $counterpartId, array $balances, bool $strict,
        array $customFields = []): array {
        $dateValue = str_contains($date, "\0") ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($dateValue === false || $dateValue->format('Y-m-d') !== $date) {
            throw new DomainException('invalid_date');
        }
        if (!array_is_list($balances) || $balances === [] || count($balances) > 200) {
            throw new DomainException('invalid_opening_balances');
        }
        if ($counterpartId < 1) {
            throw new DomainException('invalid_opening_counterpart');
        }
        $canonicalFieldIds = [];
        foreach (array_keys($customFields) as $fieldKey) {
            // "7" and "07" resolve to the same field id; the hash and the stored value must not depend on order.
            $fieldId = ctype_digit((string)$fieldKey) ? (int)$fieldKey : null;
            if ($fieldId !== null) {
                if (isset($canonicalFieldIds[$fieldId])) {
                    throw new DomainException('invalid_opening_custom_fields');
                }
                $canonicalFieldIds[$fieldId] = true;
            }
        }
        $currency = $this->spaceCurrency($spaceId);
        $rows = [];
        $seen = [];
        foreach ($balances as $item) {
            if (!is_array($item) || array_diff(array_keys($item), ['accountId', 'amountMinor']) !== []
                || !isset($item['accountId']) || !is_int($item['accountId']) || $item['accountId'] < 1) {
                throw new DomainException('invalid_opening_balances');
            }
            $amount = $item['amountMinor'] ?? null;
            if ($amount !== null && (!is_int($amount) || abs($amount) > self::MAX_MINOR)) {
                throw new DomainException('invalid_amount');
            }
            $rows[] = ['accountId' => $item['accountId'], 'amountMinor' => $amount];
            $seen[$item['accountId']] = ($seen[$item['accountId']] ?? 0) + 1;
        }
        $lineIds = array_keys($seen);
        sort($lineIds, SORT_NUMERIC);
        if (in_array($counterpartId, $lineIds, true)) {
            throw new DomainException('invalid_opening_counterpart');
        }
        if ($strict) {
            $period = $this->periods->resolve($spaceId, $date)['period'];
            if ($period !== null && ($period['status'] ?? '') === 'closed') {
                throw new DomainException('fiscal_period_closed');
            }
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'name', 'class', 'kind', 'active', 'currency')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter(array_merge($lineIds, [$counterpartId]), IQueryBuilder::PARAM_INT_ARRAY)));
        $accounts = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $accounts[(int)$row['id']] = $row;
        }
        foreach (array_merge($lineIds, [$counterpartId]) as $id) {
            $account = $accounts[$id] ?? null;
            if ($account === null || (string)$account['currency'] !== $currency) {
                throw new DomainException('account_not_found');
            }
            if ($strict && (!(bool)$account['active'])) {
                throw new DomainException('account_not_found');
            }
            if ($strict && (string)$account['kind'] !== AccountHierarchy::KIND_LEAF) {
                throw new DomainException('account_not_postable');
            }
        }
        if ((string)$accounts[$counterpartId]['class'] !== 'equity') {
            throw new DomainException('invalid_opening_counterpart');
        }
        foreach ($lineIds as $id) {
            if (!in_array((string)$accounts[$id]['class'], ['asset', 'liability', 'equity'], true)) {
                throw new DomainException('invalid_opening_account');
            }
        }
        if ($strict) {
            $this->assertNoOpeningHistory($spaceId, $lineIds);
        }
        $lines = [];
        $legs = [];
        $sum = 0;
        $unresolved = 0;
        $normalized = [];
        foreach ($rows as $row) {
            $account = $accounts[$row['accountId']];
            $amount = $row['amountMinor'];
            $reason = null;
            $posting = null;
            if ($seen[$row['accountId']] > 1) {
                $status = 'unresolved';
                $reason = 'duplicate_account';
            } elseif ($amount === null) {
                $status = 'unresolved';
                $reason = 'amount_missing';
            } elseif ($amount === 0) {
                $status = 'zero';
                $posting = 0;
            } else {
                $status = 'proposed';
                // Natural balance: assets are debit balances, liabilities and equity credit balances.
                $posting = (string)$account['class'] === 'asset' ? $amount : -$amount;
                $sum += $posting;
                $legs[] = self::leg((int)$row['accountId'], $posting, 'conversion');
            }
            if ($status === 'unresolved') {
                $unresolved++;
            }
            $normalized[] = [(int)$row['accountId'], $amount];
            $lines[] = ['accountId' => (int)$row['accountId'], 'code' => (string)$account['code'],
                'name' => (string)$account['name'], 'class' => (string)$account['class'],
                'amountMinor' => $amount, 'postingMinor' => $posting, 'status' => $status, 'reason' => $reason];
        }
        if (abs($sum) > self::MAX_MINOR) {
            throw new DomainException('invalid_amount');
        }
        $counterpartPosting = -$sum;
        if ($counterpartPosting !== 0) {
            $legs[] = self::leg($counterpartId, $counterpartPosting, 'conversion');
        }
        sort($normalized);
        $debit = 0;
        $credit = 0;
        foreach ($legs as $leg) {
            if ($leg['functionalMinor'] > 0) {
                $debit += $leg['functionalMinor'];
            } else {
                $credit -= $leg['functionalMinor'];
            }
        }
        $bound = ['opening.v1', $spaceId, $currency, $date, $counterpartId, $normalized];
        if ($customFields !== []) {
            // Journal custom-field values are part of the confirmed intent; an empty map keeps the v1 hash.
            ksort($customFields, SORT_STRING);
            $bound[] = $customFields;
        }
        $hash = hash('sha256', json_encode($bound, JSON_THROW_ON_ERROR));
        $counterpart = $accounts[$counterpartId];
        return [
            'preview' => ['currency' => $currency, 'cutoffDate' => $date, 'counterpartAccountId' => $counterpartId,
                'counterpartCode' => (string)$counterpart['code'], 'counterpartName' => (string)$counterpart['name'],
                'counterpartPostingMinor' => $counterpartPosting, 'totalDebitMinor' => $debit,
                'totalCreditMinor' => $credit, 'lines' => $lines, 'unresolvedCount' => $unresolved,
                'canConfirm' => $unresolved === 0 && count($legs) >= 2
                    && count($legs) <= JournalPostingValidation::MAX_LEGS, 'previewHash' => $hash],
            'legs' => $legs,
            'lineIds' => $lineIds,
        ];
    }

    /** @return array<string,mixed> */
    private static function leg(int $accountId, int $functionalMinor, string $kind): array {
        return ['accountId' => $accountId, 'functionalMinor' => $functionalMinor, 'kind' => $kind,
            'originalCurrency' => null, 'originalScale' => null, 'originalMinor' => null,
            'rateId' => null, 'reason' => null, 'evidence' => null];
    }

    /** @return array<string,mixed> */
    private static function normalizeLeg(mixed $leg): array {
        $allowed = ['accountId', 'functionalMinor', 'kind', 'originalCurrency', 'originalScale',
            'originalMinor', 'rateId', 'reason', 'evidence'];
        if (!is_array($leg) || array_diff(array_keys($leg), $allowed) !== []
            || !isset($leg['accountId'], $leg['functionalMinor'], $leg['kind'])) {
            throw new DomainException('invalid_journal_leg');
        }
        if (!is_int($leg['accountId']) || $leg['accountId'] < 1) {
            throw new DomainException('invalid_account');
        }
        if (!is_int($leg['functionalMinor']) || !is_string($leg['kind'])) {
            throw new DomainException('invalid_journal_leg');
        }
        $result = self::leg($leg['accountId'], $leg['functionalMinor'], $leg['kind']);
        foreach (['originalCurrency' => 'string', 'originalScale' => 'int', 'originalMinor' => 'int',
            'rateId' => 'int', 'reason' => 'string', 'evidence' => 'string'] as $key => $type) {
            $value = $leg[$key] ?? null;
            if ($value !== null && ($type === 'int' ? !is_int($value) : !is_string($value))) {
                throw new DomainException('invalid_journal_leg');
            }
            if (is_string($value) && str_contains($value, "\0")) {
                throw new DomainException('invalid_journal_leg');
            }
            $result[$key] = $value;
        }
        if ($result['rateId'] !== null && $result['rateId'] < 1) {
            throw new DomainException('invalid_rate_quote');
        }
        return $result;
    }

    /**
     * One transaction: replay by key, ordered account reservation, account and
     * quote revalidation, pure validation, then journal, typed postings with
     * immutable snapshots, custom fields and audit.
     *
     * @param list<array<string,mixed>> $legs
     * @return array<string,mixed>
     */
    private function commitJournal(int $spaceId, string $date, string $memo, string $externalKey, array $legs,
        string $hash, ?string $legacyHash, ?int $categoryId, array $customFields, string $notesMarkdown,
        ?int $paymentMethodId, string $currency, bool $workspaceUnitOnly, bool $resolveCategory = false,
        array $allocations = [], ?\Closure $guard = null, bool $historical = false): array {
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
            // A genuinely new posting. Lock order: period row first, then
            // accounts. A closed period denies it before any write.
            $this->periods->assertPostingAllowed($spaceId, $date);

            if ($resolveCategory && $categoryId !== null) {
                $resolvedAccountId = $historical
                    ? $this->categories->resolveForHistoricalPosting($spaceId, $categoryId)
                    : $this->categories->resolveForPosting($spaceId, $categoryId);
                if (!in_array($resolvedAccountId, array_column($legs, 'accountId'), true)) {
                    throw new DomainException('category_account_mismatch');
                }
            }
            // Acquire account locks in a globally stable order before posting.
            $ids = array_values(array_unique(array_column($legs, 'accountId')));
            sort($ids, SORT_NUMERIC);
            foreach ($ids as $id) {
                // History only: an inactive account is locked without reactivation; only a bank
                // account may stay inactive (checked below).
                $this->accountGuard->reserve($spaceId, $id, false, $historical);
            }
            if ($guard !== null) {
                // Caller-specific preconditions re-checked under the account reservations.
                $guard();
            }
            $custom = $this->customFields->validateValues($spaceId, $customFields, true, 0, 'journal');
            if ($paymentMethodId !== null) {
                $this->paymentMethods->validateForJournal($spaceId, $paymentMethodId,
                    (int)$legs[0]['accountId'], (int)$legs[1]['accountId']);
            }
            $accounts = [];
            foreach ($ids as $id) {
                $account = $this->findAccount($spaceId, $id);
                if (!$account || (!$account['active'] && !($historical && (bool)$account['is_bank']))
                    || ($workspaceUnitOnly && $account['currency'] !== $currency)) {
                    throw new DomainException('account_not_found');
                }
                $accounts[$id] = $account;
            }
            // Groups are structural only and never receive postings: check every leg account.
            foreach ($accounts as $legAccount) {
                if (($legAccount['kind'] ?? AccountHierarchy::KIND_LEAF) !== AccountHierarchy::KIND_LEAF) {
                    throw new DomainException('account_not_postable');
                }
            }
            $quotes = [];
            $rows = [];
            foreach (array_values(array_unique(array_filter(array_column($legs, 'rateId')))) as $rateId) {
                [$quotes[$rateId], $rows[$rateId]] = $this->loadQuote($spaceId, (int)$rateId, $currency);
            }
            $checked = [];
            foreach ($legs as $leg) {
                $accountCurrency = (string)$accounts[$leg['accountId']]['currency'];
                $input = ['accountId' => $leg['accountId'], 'spaceId' => $spaceId,
                    'accountCurrency' => $accountCurrency,
                    'accountScale' => CurrencyMetadata::precision($accountCurrency),
                    'functionalMinor' => $leg['functionalMinor'], 'kind' => $leg['kind']];
                foreach (['originalCurrency', 'originalScale', 'originalMinor', 'reason', 'evidence'] as $key) {
                    if ($leg[$key] !== null) {
                        $input[$key] = $leg[$key];
                    }
                }
                if ($leg['rateId'] !== null) {
                    $input['quote'] = $quotes[$leg['rateId']];
                }
                $checked[] = $input;
            }
            JournalPostingValidation::validate($spaceId, $currency, $date, $checked);
            $resolvedAllocations = $allocations === [] ? []
                : $this->resolveAllocations($spaceId, $date, $legs, $allocations);

            $this->writer->insert('lf_journals', [
                'space_id' => $spaceId, 'effective_on' => $date, 'memo' => $memo,
                'notes_md' => $notesMarkdown !== '' ? $notesMarkdown : null,
                'payment_method_id' => $paymentMethodId,
                'category_id' => $categoryId,
                'external_key' => $externalKey, 'request_hash' => $hash, 'status' => 'posted',
                'created_by' => $this->access->uid(), 'created_at' => time(),
            ]);
            $id = $this->db->lastInsertId('*PREFIX*lf_journals');
            $fScale = CurrencyMetadata::precision($currency);
            $postingIds = [];
            foreach ($legs as $index => $leg) {
                $postingIds[$index] = $this->postTyped($spaceId, $id, $leg, $checked[$index], $currency, $fScale,
                    $leg['rateId'] === null ? null : $rows[$leg['rateId']]);
            }
            $now = time();
            foreach ($resolvedAllocations as $a) {
                $this->writer->insert('lf_posting_allocations', [
                    'space_id' => $spaceId, 'journal_id' => (int)$id, 'posting_id' => $postingIds[$a['legIndex']],
                    'definition_id' => $a['definitionId'], 'value_id' => $a['valueId'],
                    'amount_minor' => $a['amountMinor'],
                    'definition_code' => $a['snapshot']['definitionCode'], 'value_code' => $a['snapshot']['valueCode'],
                    'value_label' => $a['snapshot']['valueLabel'], 'value_revision' => $a['snapshot']['valueRevision'],
                    'created_at' => $now,
                ]);
            }
            $this->customFields->saveValues($spaceId, (int)$id, $custom, 'journal');
            $this->audit($spaceId, 'journal.posted', 'journal', $id);
            $this->db->commit();
            return ['id' => $id, 'replayed' => false];
        } catch (\Throwable $e) {
            // A failed COMMIT can leave DBAL at level zero; a cleanup failure must not
            // replace $e, so the replay lookup below still runs for a busy commit.
            $this->abortTransaction();
            if ($e instanceof DomainException
                && in_array($e->getMessage(), ['fiscal_period_closed', 'opening_history_exists'], true)) {
                // An identical request may have committed after our replay
                // lookup (before the period closed, or while we waited for the
                // period/account locks, in which case the opening-history guard
                // sees the winner's postings): a replay is never denied. Without
                // a recorded journal the original error is rethrown below, and a
                // different journal on an opened account stays opening_history_exists.
                $existing = null;
                for ($attempt = 0; $attempt < 3 && $existing === null; ++$attempt) {
                    $existing = $this->findByKeyOnPrimary($spaceId, $externalKey);
                    if ($existing === null && $attempt < 2) {
                        usleep(30000);
                    }
                }
                if ($existing !== null) {
                    if ($existing['request_hash'] !== $hash
                        && ($legacyHash === null || $existing['request_hash'] !== $legacyHash)) {
                        throw new DomainException('idempotency_conflict');
                    }
                    return ['id' => (int)$existing['id'], 'replayed' => true];
                }
            }
            // A raw driver exception (e.g. PDOException from a COMMIT blocked by a reader)
            // is admitted only when it is a recognized lock failure.
            // Wrapped (OCP) and raw driver failures alike: recognized lock contention only.
            $rawContention = !($e instanceof DomainException) && AccountReferenceGuard::isRetryableLockFailure($e);
            if ($e instanceof \OCP\DB\Exception || $rawContention
                || ($e instanceof DomainException && $e->getMessage() === 'account_reference_busy')) {
                // A lock timeout classified as account_reference_busy gets the same replay
                // lookup; without a committed matching journal the original error is rethrown.
                // When the same key is submitted concurrently on SQLite,
                // one writer may observe the other as BUSY before the winner
                // commits. Re-read after rollback using a new snapshot.
                // Do not turn unrelated failures into a successful response.
                // A busy signal that the guard translated from a real lock timeout keeps the
                // full replay window the raw database error had, so a same-key winner that
                // commits shortly after the timeout is still found; only a busy signal with
                // no database cause polls briefly. The request-hash check below still turns a
                // same-key submission with different content into idempotency_conflict.
                $maxAttempts = ($e instanceof DomainException && !($e->getPrevious() instanceof \Throwable)) ? 5 : 20;
                for ($attempt = 0; $attempt < $maxAttempts; ++$attempt) {
                    // Each lookup runs inside its own short read transaction: Nextcloud
                    // routes queries of an active transaction to the primary, so a lagging
                    // read replica cannot hide the winner's committed journal.
                    $existing = null;
                    $lookupOpen = false;
                    try {
                        $this->db->beginTransaction();
                        $lookupOpen = true;
                        $existing = $this->findByKey($spaceId, $externalKey);
                        $this->db->commit();
                        $lookupOpen = false;
                    } catch (\Throwable) {
                        $existing = null;
                        if ($lookupOpen) {
                            try {
                                $this->db->rollBack();
                            } catch (\Throwable) {
                                // The lookup failed; the retry loop continues.
                            }
                        }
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
                if ($rawContention) {
                    // Recognized contention without a committed winner is retryable.
                    throw new DomainException('account_reference_busy', previous: $e);
                }
            }
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    /**
     * @param list<string> $keptClaimModules claims of these modules stay on the original journal and
     *     do not block its reversal; for core workflows that undo their own claim first
     */
    public function reverse(int $spaceId, int $journalId, array $keptClaimModules = []): array {
        $sqlite = $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE;
        if ($this->db->inTransaction()) {
            // Inside a caller's transaction a failed attempt leaves that transaction rollback-only, so
            // nothing can be retried or recovered here: one attempt, and lock contention is reported as
            // a retryable busy denial for the caller to retry from a fresh transaction.
            $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
            try {
                return $this->reverseOnce($spaceId, $journalId, $sqlite, $keptClaimModules);
            } catch (DatabaseException $e) {
                throw new DomainException('account_reference_busy', previous: $e);
            }
        }
        $retriedKeyConflict = false;
        for ($lockRetries = 0; ; ) {
            $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
            try {
                return $this->reverseOnce($spaceId, $journalId, $sqlite, $keptClaimModules);
            } catch (DatabaseException|DomainException|\PDOException|\Doctrine\DBAL\Exception $e) {
                // A raw driver exception (e.g. from COMMIT) is retried only when it is a
                // recognized lock failure; the transaction was already aborted.
                if (!($e instanceof DatabaseException) && !($e instanceof DomainException)) {
                    if (!AccountReferenceGuard::isRetryableLockFailure($e)) {
                        throw $e;
                    }
                    if ($lockRetries >= 19 || (!$sqlite && self::hasPgLockTimeout($e))) {
                        throw new DomainException('concurrent_change', previous: $e);
                    }
                    ++$lockRetries;
                    usleep(30000);
                    continue;
                }
                // The account guard translates recognized database contention.
                // Only unwrap that exact domain error; ordinary business denials
                // must never be retried.
                if ($e instanceof DomainException) {
                    if ($e->getMessage() === 'account_reference_busy') {
                        // The covering-period lock translates contention into
                        // account_reference_busy: retry transient busy states
                        // from a fresh transaction.
                        if (FiscalPeriodService::isRetryableBusy($e) && $lockRetries < 19) {
                            ++$lockRetries;
                            usleep(30000);
                            continue;
                        }
                        $previous = $e->getPrevious();
                        if (!($previous instanceof DatabaseException)
                            || !AccountReferenceGuard::isRetryableAccountLock($previous)) {
                            // A concurrent request may have committed this same
                            // reversal while we waited: a replay is never denied.
                            $replay = $this->probeReversalReplay($spaceId, $journalId, $keptClaimModules);
                            if ($replay !== null) {
                                return $replay;
                            }
                            throw $e;
                        }
                        $e = $previous;
                    } elseif ($e->getMessage() === 'fiscal_period_closed') {
                        // The aborted transaction may have held a snapshot that
                        // predates a committed reversal. A fresh read decides
                        // whether this is a replay (returned) or a new denial.
                        $replay = $this->probeReversalReplay($spaceId, $journalId, $keptClaimModules);
                        if ($replay !== null) {
                            return $replay;
                        }
                        throw $e;
                    } else {
                        throw $e;
                    }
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
                // PostgreSQL lock_timeout (55P03) is not classified as a lock wait timeout by
                // DBAL; like that timeout it fails fast instead of re-waiting per attempt.
                // Serialization failures (40001) keep their fresh-transaction retries.
                $pgLockTimeout = self::hasPgLockTimeout($e);
                if ((!$sqlite && ($reason === DatabaseException::REASON_LOCK_WAIT_TIMEOUT || $pgLockTimeout))
                    || $lockRetries >= 19) {
                    $replay = $this->probeReversalReplay($spaceId, $journalId, $keptClaimModules);
                    if ($replay !== null) {
                        return $replay;
                    }
                    throw new DomainException('concurrent_change', previous: $e);
                }
                ++$lockRetries;
                usleep(30000);
            }
        }
    }

    /** True when SQLSTATE 55P03 (PostgreSQL lock_timeout) appears anywhere in the cause chain. */
    private static function hasPgLockTimeout(\Throwable $e): bool {
        for ($p = $e; $p !== null; $p = $p->getPrevious()) {
            if (str_contains($p->getMessage(), 'SQLSTATE[55P03]')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Read-only, lock-free lookup of an already committed reversal.
     * @param list<string> $keptClaimModules
     * @return array<string,mixed>|null
     */
    private function probeReversalReplay(int $spaceId, int $journalId, array $keptClaimModules = []): ?array {
        $probe = $this->db->getQueryBuilder();
        $probe->select('id')->from('lf_journals')
            ->where($probe->expr()->eq('space_id', $probe->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($probe->expr()->eq('reversed_journal_id', $probe->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($probe->expr()->eq('status', $probe->createNamedParameter('posted')))
            ->orderBy('id', 'ASC')->setMaxResults(1);
        $probed = $probe->executeQuery()->fetchOne();
        if ($probed === false) {
            return null;
        }
        // Module claims still restrict a reversal replay (read-only, no lock).
        $this->claims->assertNotClaimedLockFree($spaceId, $journalId, $keptClaimModules);
        return ['id' => (int)$probed, 'replayed' => true];
    }

    /**
     * Idempotency-key lookup inside its own short transaction so Nextcloud
     * routes it to the primary and a lagging replica cannot hide a winner.
     * @return array<string,mixed>|null
     */
    private function findByKeyOnPrimary(int $spaceId, string $externalKey): ?array {
        $open = false;
        try {
            $this->db->beginTransaction();
            $open = true;
            $existing = $this->findByKey($spaceId, $externalKey);
            $this->db->commit();
            $open = false;
            return $existing;
        } catch (\Throwable) {
            if ($open) {
                try {
                    $this->db->rollBack();
                } catch (\Throwable) {
                    // lookup failed; caller treats it as not found
                }
            }
            return null;
        }
    }

    /** @return array<string,mixed> */
    /** @param list<string> $keptClaimModules */
    private function reverseOnce(int $spaceId, int $journalId, bool $sqlite, array $keptClaimModules): array {
        // Read-only replay probe before any lock: an already committed
        // reversal is returned without contending for the period lock. The
        // locked re-check below still covers a reversal committing after it.
        $replay = $this->probeReversalReplay($spaceId, $journalId, $keptClaimModules);
        if ($replay !== null) {
            return $replay;
        }
        $this->db->beginTransaction();
        try {
            // Lock order: the period receiving the reversal first, then accounts
            // (ascending id), then the original journal row, like an ordinary
            // posting and InvoiceService::allocate(). The original closed entry
            // is never mutated.
            // Today in the space's calendar (docs/DATES.md), never the server's UTC day.
            $reversalDate = $this->clock()->today($spaceId);
            $reversalPeriodClosed = $this->periods->lockPeriodClosed($spaceId, $reversalDate);
            // Postings are immutable, so the account ids can be read without a
            // lock; they are rechecked under the journal lock below.
            $q = $this->db->getQueryBuilder();
            $q->select('account_id')->from('lf_postings')
                ->where($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            $reserveIds = array_values(array_unique(array_map(static fn(array $p): int => (int)$p['account_id'],
                $q->executeQuery()->fetchAllAssociative())));
            sort($reserveIds, SORT_NUMERIC);
            // Inactive accounts are still locked: a reversal of existing history stays allowed.
            foreach ($reserveIds as $reserveId) {
                $this->accountGuard->reserve($spaceId, $reserveId, false, true);
            }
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
            $this->claims->assertReversible($spaceId, $journalId, $keptClaimModules);
            if (!$sqlite) {
                // Value-identical write that changes no fact. It gives the
                // original row a newer committed version, so a claimer holding
                // an older REPEATABLE READ snapshot fails its locking read of
                // this row instead of missing the new reversal row (PostgreSQL
                // raises 40001; MariaDB reads the latest row and sees it).
                $t = $this->db->getQueryBuilder();
                $t->update('lf_journals')
                    ->set('status', $t->createNamedParameter('posted'))
                    ->where($t->expr()->eq('space_id', $t->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($t->expr()->eq('id', $t->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($t->expr()->eq('status', $t->createNamedParameter('posted')))
                    ->executeStatement();
            }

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
            if ($reversalPeriodClosed) {
                throw new DomainException('fiscal_period_closed');
            }
            // The day may have rolled over while waiting for locks: the stored
            // date must be the one whose period was locked and checked. Retry
            // from a fresh transaction (retryable busy, no database cause).
            if ($this->clock()->today($spaceId) !== $reversalDate) {
                throw new DomainException('account_reference_busy');
            }

            $key = 'reverse:' . $journalId;
            if ($this->findByKey($spaceId, $key) !== null) {
                // The legacy key belongs to another journal. A slash is outside
                // the ordinary journal key alphabet, so no client key is reserved.
                $key = 'reverse/' . $journalId;
            }
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'account_id', 'amount_minor', 'currency', 'functional_currency', 'functional_scale',
                'original_currency', 'original_scale', 'original_minor', 'leg_kind', 'leg_reason', 'leg_evidence',
                'fx_rate_id', 'fx_rate', 'fx_source_scale', 'fx_target_scale', 'fx_metadata_version',
                'fx_effective_on', 'policy_version')->from('lf_postings')
                ->where($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            $posts = $q->executeQuery()->fetchAllAssociative();
            if (count($posts) < 2) {
                throw new DomainException('invalid_original_postings');
            }
            // The accounts were reserved before the journal lock; the locked postings must match.
            $lockedIds = array_values(array_unique(array_map(static fn(array $p): int => (int)$p['account_id'], $posts)));
            sort($lockedIds, SORT_NUMERIC);
            if ($lockedIds !== $reserveIds) {
                throw new DomainException('concurrent_change');
            }
            $this->writer->insert('lf_journals', [
                'space_id' => $spaceId, 'effective_on' => $reversalDate,
                'memo' => 'Estorno: ' . mb_substr((string)$original['memo'], 0, 245),
                'external_key' => $key, 'request_hash' => hash('sha256', $key),
                'category_id' => $original['category_id'],
                'status' => 'posted', 'reversed_journal_id' => $journalId,
                'created_by' => $this->access->uid(), 'created_at' => time(),
            ]);
            $id = $this->db->lastInsertId('*PREFIX*lf_journals');
            foreach ($posts as $post) {
                $originalPostingId = (int)$post['id'];
                unset($post['id']);
                // Exact inverse of the stored facts: negate functional and
                // original amounts, retain unit, leg kind and the immutable
                // rate snapshot. No quote is looked up. NULL legacy columns stay NULL.
                $copy = ['space_id' => $spaceId, 'journal_id' => (int)$id, 'account_id' => (int)$post['account_id'],
                    'amount_minor' => -(int)$post['amount_minor'], 'currency' => (string)$post['currency']];
                foreach ($post as $column => $value) {
                    if ($value === null || isset($copy[$column])) {
                        continue;
                    }
                    $copy[$column] = $column === 'original_minor' ? -(int)$value
                        : (in_array($column, ['functional_scale', 'original_scale', 'fx_rate_id', 'fx_source_scale',
                            'fx_target_scale', 'fx_metadata_version', 'policy_version'], true) ? (int)$value : (string)$value);
                }
                $this->writer->insert('lf_postings', $copy);
                $reversalPostingId = (int)$this->db->lastInsertId('*PREFIX*lf_postings');
                // Linked opposite allocations: the original snapshot is kept verbatim (history is
                // immutable) and no dimension value is re-resolved, so archived values still reverse.
                $al = $this->db->getQueryBuilder();
                $al->select('id', 'definition_id', 'value_id', 'amount_minor', 'definition_code', 'value_code',
                    'value_label', 'value_revision')->from('lf_posting_allocations')
                    ->where($al->expr()->eq('space_id', $al->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($al->expr()->eq('posting_id', $al->createNamedParameter($originalPostingId, IQueryBuilder::PARAM_INT)))
                    ->orderBy('id', 'ASC');
                foreach ($al->executeQuery()->fetchAllAssociative() as $alloc) {
                    $this->writer->insert('lf_posting_allocations', [
                        'space_id' => $spaceId, 'journal_id' => (int)$id, 'posting_id' => $reversalPostingId,
                        'definition_id' => (int)$alloc['definition_id'], 'value_id' => (int)$alloc['value_id'],
                        'amount_minor' => -(int)$alloc['amount_minor'],
                        'definition_code' => (string)$alloc['definition_code'], 'value_code' => (string)$alloc['value_code'],
                        'value_label' => (string)$alloc['value_label'], 'value_revision' => (int)$alloc['value_revision'],
                        'reversal_of_id' => (int)$alloc['id'], 'created_at' => time(),
                    ]);
                }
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
        // Newest movement first, whatever the order they were recorded in.
        $q = $this->journalQuery($spaceId)->orderBy('effective_on', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults(51);
        if ($beforeId > 0) {
            $last = $this->journalQuery($spaceId);
            $last->andWhere($last->expr()->eq('id', $last->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
            $date = $last->executeQuery()->fetchAssociative()['effective_on'] ?? null;
            $q->andWhere($date === null
                ? $q->expr()->lt('id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT))
                : $q->expr()->orX(
                    $q->expr()->lt('effective_on', $q->createNamedParameter((string)$date)),
                    $q->expr()->andX($q->expr()->eq('effective_on', $q->createNamedParameter((string)$date)),
                        $q->expr()->lt('id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT))),
                ));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $hasMore = count($rows) > 50;
        $rows = $this->hydrateJournals($spaceId, array_slice($rows, 0, 50));
        return ['journals' => $rows, 'nextBeforeId' => $hasMore && $rows !== [] ? (int)end($rows)['id'] : null];
    }

    /**
     * One journal with the same shape as an item of journals(): notes,
     * category, payment method, custom fields and every posting.
     *
     * @return array<string,mixed>
     */
    public function journal(int $spaceId, int $journalId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $q = $this->journalQuery($spaceId);
        $q->andWhere($q->expr()->eq('id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $rows = $this->hydrateJournals($spaceId, $q->executeQuery()->fetchAllAssociative());
        if ($rows === []) {
            throw new DomainException('journal_not_found');
        }
        return $rows[0];
    }

    /**
     * Attribute a movement to the customer whose cost or revenue it is, or clear it with null. It is
     * management information beside the posting: amounts, accounts and the posted journal never change.
     *
     * @return array{id:int,attributed_contact_id:?int}
     */
    public function setJournalAttributedContact(int $spaceId, int $journalId, ?int $contactId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->select('attributed_contact_id')->from('lf_journals')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
            $current = $q->executeQuery()->fetchAssociative();
            if ($current === false) {
                throw new DomainException('journal_not_found');
            }
            $before = $current['attributed_contact_id'] === null ? null : (int)$current['attributed_contact_id'];
            if ($before !== $contactId) {
                if ($contactId !== null) {
                    $this->attribution()->requireAttributable($spaceId, $contactId, null);
                }
                $this->writer->update('lf_journals', ['attributed_contact_id' => $contactId],
                    ['id' => $journalId, 'space_id' => $spaceId]);
                $this->audit($spaceId, 'journal.attributed_contact_changed', 'journal', $journalId);
            }
            $this->db->commit();
            return ['id' => $journalId, 'attributed_contact_id' => $contactId];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Classify a posted cash movement, or clear its category with null. Classification only: the posted
     * amounts and accounts never change, so the category must resolve to an account the movement was
     * already posted to. A reversal always follows the movement it reverses, so both leave the same
     * category; a transfer between own accounts has none.
     *
     * @return array{id:int,category_id:?int}
     */
    public function setJournalCategory(int $spaceId, int $journalId, ?int $categoryId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        if ($categoryId !== null && $categoryId < 1) {
            throw new DomainException('category_not_found');
        }
        $this->db->beginTransaction();
        try {
            if ($categoryId !== null) {
                // Same lock order as posting: the category first, then the journal.
                $this->categories->lockRow($spaceId, $categoryId);
            }
            $q = $this->db->getQueryBuilder();
            $q->select('category_id', 'reversed_journal_id')->from('lf_journals')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
            if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
                // A concurrent reversal copies the category: one waits for the other.
                $q->forUpdate();
            }
            $current = $q->executeQuery()->fetchAssociative();
            if ($current === false) {
                throw new DomainException('journal_not_found');
            }
            if ($current['reversed_journal_id'] !== null) {
                throw new DomainException('journal_is_reversal');
            }
            $before = $current['category_id'] === null ? null : (int)$current['category_id'];
            if ($before !== $categoryId) {
                [$cashMinor, $counterIds] = $this->cashSides($spaceId, $journalId);
                if ($cashMinor === 0) {
                    throw new DomainException('journal_without_category');
                }
                if ($categoryId !== null && !in_array(
                    $this->categories->resolveForMovement($spaceId, $categoryId, $cashMinor > 0), $counterIds, true)) {
                    throw new DomainException('category_account_mismatch');
                }
                $this->writer->update('lf_journals', ['category_id' => $categoryId],
                    ['id' => $journalId, 'space_id' => $spaceId]);
                $this->writer->update('lf_journals', ['category_id' => $categoryId],
                    ['reversed_journal_id' => $journalId, 'space_id' => $spaceId]);
                $this->audit($spaceId, 'journal.category_changed', 'journal', $journalId);
            }
            $this->db->commit();
            return ['id' => $journalId, 'category_id' => $categoryId];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * The net money of a journal in bank accounts and the other accounts it was posted to.
     *
     * @return array{int,list<int>}
     */
    private function cashSides(int $spaceId, int $journalId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('p.account_id', 'p.amount_minor', 'a.is_bank')->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $cashMinor = 0;
        $counterIds = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $posting) {
            if ((bool)$posting['is_bank']) {
                $cashMinor += (int)$posting['amount_minor'];
            } else {
                $counterIds[] = (int)$posting['account_id'];
            }
        }
        return [$cashMinor, $counterIds];
    }

    private function attribution(): AttributedCustomerService {
        return $this->attribution ??= new AttributedCustomerService($this->db);
    }

    private function journalQuery(int $spaceId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'effective_on', 'memo', 'notes_md', 'payment_method_id', 'created_by', 'created_at', 'reversed_journal_id', 'category_id',
            'attributed_contact_id')
            ->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function hydrateJournals(int $spaceId, array $rows): array {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $q = $this->db->getQueryBuilder();
        $q->select('journal_id', 'account_id', 'amount_minor', 'currency', 'original_currency', 'original_scale',
            'original_minor', 'leg_kind', 'fx_rate_id', 'fx_rate', 'fx_effective_on')->from('lf_postings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('journal_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('id', 'ASC');
        $postsById = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $post) {
            $item = [
                'accountId' => (int)$post['account_id'],
                'amountMinor' => (int)$post['amount_minor'],
            ];
            // Additive optional typed facts only for non-identity legs; legacy
            // and plain same-unit postings keep the exact v1 shape.
            $typed = $post['fx_rate_id'] !== null || in_array($post['leg_kind'], ['functional_only', 'allocation'], true)
                || ($post['original_currency'] !== null && $post['original_currency'] !== $post['currency']);
            if ($typed) {
                $item['legKind'] = $post['leg_kind'];
                if ($post['original_currency'] !== null) {
                    $item['originalCurrency'] = (string)$post['original_currency'];
                    $item['originalScale'] = (int)$post['original_scale'];
                    $item['originalMinor'] = (int)$post['original_minor'];
                }
                if ($post['fx_rate_id'] !== null) {
                    $item['fxRateId'] = (int)$post['fx_rate_id'];
                    $item['fxRate'] = (string)$post['fx_rate'];
                    $item['fxEffectiveOn'] = (string)$post['fx_effective_on'];
                }
            }
            $postsById[(int)$post['journal_id']][] = $item;
        }
        $customById = $this->customFields->valuesForEntities($spaceId, 'journal', $ids);
        $documents = DocumentJournals::of($this->db, $spaceId, $ids);
        foreach ($rows as &$row) {
            $row['category_id'] ??= $documents[(int)$row['id']]['categoryId'] ?? null;
            $row['id'] = (int)$row['id'];
            $row['custom_fields'] = $customById[$row['id']] ?? [];
            $row['payment_method_id'] = $row['payment_method_id'] === null ? null : (int)$row['payment_method_id'];
            $row['category_id'] = $row['category_id'] === null ? null : (int)$row['category_id'];
            $row['attributed_contact_id'] = $row['attributed_contact_id'] === null ? null : (int)$row['attributed_contact_id'];
            $row['postings'] = $postsById[$row['id']] ?? [];
        }
        unset($row);
        return $rows;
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
        $q->select('id', 'active', 'currency', 'kind', 'is_bank')->from('lf_accounts')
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

    /**
     * Re-read one immutable quote by workspace and ID inside the posting
     * transaction; stored scales and metadata version must still agree.
     *
     * @return array{0:RateQuote,1:array<string,mixed>}
     */
    private function loadQuote(int $spaceId, int $rateId, string $functionalCurrency): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_fx_rates')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($rateId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('exchange_rate_not_found');
        }
        $quote = new RateQuote($spaceId, (string)$row['source_currency'], (string)$row['target_currency'],
            (string)$row['rate'], (string)$row['effective_on'], (string)$row['source_type'], (string)$row['source_ref']);
        if ((int)$row['metadata_version'] !== CurrencyMetadata::VERSION
            || (int)$row['source_precision'] !== $quote->sourcePrecision
            || (int)$row['target_precision'] !== $quote->targetPrecision
            || $quote->targetCurrency !== $functionalCurrency) {
            throw new DomainException('rate_pair_mismatch');
        }
        return [$quote, $row];
    }

    /**
     * Insert one typed posting. NULL snapshot columns mean "no rate". Identity
     * legs store the explicit workspace unit as their original unit.
     *
     * @param array<string,mixed> $leg normalized request leg
     * @param array<string,mixed> $checked validated leg
     * @param array<string,mixed>|null $rate stored quote row
     */
    private function postTyped(int $spaceId, int|string $journalId, array $leg, array $checked,
        string $currency, int $scale, ?array $rate): int {
        $kind = (string)$leg['kind'];
        $values = [
            'space_id' => $spaceId, 'journal_id' => (int)$journalId, 'account_id' => (int)$leg['accountId'],
            'amount_minor' => (int)$leg['functionalMinor'], 'currency' => $currency,
            'functional_currency' => $currency, 'functional_scale' => $scale,
            'leg_kind' => $kind, 'policy_version' => self::POLICY_VERSION,
        ];
        if ($kind === 'functional_only') {
            $values['leg_reason'] = (string)$leg['reason'];
            $values['leg_evidence'] = (string)$leg['evidence'];
        } else {
            $identity = $leg['originalCurrency'] === null && $leg['originalScale'] === null
                && $leg['originalMinor'] === null;
            $values['original_currency'] = $identity ? $checked['accountCurrency'] : (string)$leg['originalCurrency'];
            $values['original_scale'] = $identity ? $scale : (int)$leg['originalScale'];
            $values['original_minor'] = $identity ? (int)$leg['functionalMinor'] : (int)$leg['originalMinor'];
            if ($kind === 'allocation') {
                $values['leg_evidence'] = (string)$leg['evidence'];
            }
        }
        if ($rate !== null) {
            $values += ['fx_rate_id' => (int)$rate['id'], 'fx_rate' => (string)$rate['rate'],
                'fx_source_scale' => (int)$rate['source_precision'], 'fx_target_scale' => (int)$rate['target_precision'],
                'fx_metadata_version' => (int)$rate['metadata_version'], 'fx_effective_on' => (string)$rate['effective_on']];
        }
        $this->writer->insert('lf_postings', $values);
        return (int)$this->db->lastInsertId('*PREFIX*lf_postings');
    }

    private function audit(int $spaceId, string $action, string $entity, int $entityId): void {
        $this->writer->insert('lf_audit', [
            'space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => $entity, 'entity_id' => $entityId, 'occurred_at' => time(),
        ]);
    }
}
