<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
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

    public function __construct(private IDBConnection $db,
        private WriteService $writer, private AccessService $access,
        private JournalClaimService $claims, private CategoryService $categories,
        private CustomFieldService $customFields,
        private PaymentMethodService $paymentMethods,
        private AccountReferenceGuard $accountGuard,
        private FiscalPeriodService $periods) {}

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
        $qb->select('id', 'code', 'name', 'class', 'currency', 'is_bank', 'active', 'institution_name', 'institution_code',
            'branch_number', 'account_number', 'account_type', 'iban', 'swift_bic', 'logo_version')
            ->from('lf_accounts')
            ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('code', 'ASC');
        $accounts = $qb->executeQuery()->fetchAllAssociative();

        $q = $this->db->getQueryBuilder();
        $q->select('account_id', 'currency', 'original_currency')
            ->selectAlias($q->createFunction('SUM(amount_minor)'), 'functional_minor')
            ->selectAlias($q->createFunction('SUM(original_minor)'), 'original_sum')
            ->from('lf_postings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->groupBy('account_id', 'currency', 'original_currency');
        $postingRows = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $postingRows[(int)$row['account_id']][] = $row;
        }
        foreach ($accounts as &$account) {
            $account['id'] = (int)$account['id'];
            $account['is_bank'] = (bool)$account['is_bank'];
            $account['active'] = (bool)$account['active'];
            // balance_minor is always in the account's own unit (legacy
            // semantics); functional_balance_minor is the booked functional sum.
            // A functional-only leg posted to a foreign-unit account never
            // contributes to the account-unit balance, so it is not mislabeled.
            $own = 0;
            $functional = 0;
            foreach ($postingRows[$account['id']] ?? [] as $row) {
                $functional += (int)$row['functional_minor'];
                if ($row['original_currency'] !== null) {
                    if ($row['original_currency'] === $account['currency']) {
                        $own += (int)$row['original_sum'];
                    }
                } elseif ($row['currency'] === $account['currency']) {
                    $own += (int)$row['functional_minor'];
                }
            }
            $account['balance_minor'] = $own;
            $account['functional_balance_minor'] = $functional;
            $account = [...$account, ...CurrencyMetadata::readMetadata((string)$account['currency'])];
        }
        unset($account);
        return $accounts;
    }

    /** @return array<string, mixed> */
    public function createAccount(int $spaceId, string $code, string $name, string $class, bool $isBank, bool $active = true, array $bankDetails = []): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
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
            $this->writer->insert('lf_accounts', [
                'space_id' => $spaceId, 'code' => $code, 'name' => $name, 'class' => $class,
                'currency' => $currency, 'is_bank' => $isBank ? 1 : 0, 'active' => $active ? 1 : 0,
                ...$details,
            ]);
            $id = $this->db->lastInsertId('*PREFIX*lf_accounts');
            $this->audit($spaceId, 'account.created', 'account', $id);
            $this->db->commit();
            return ['id' => $id, 'code' => $code, 'name' => $name, 'class' => $class,
                'currency' => $currency, 'is_bank' => $isBank, 'active' => $active, 'balance_minor' => 0, ...$details];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Edit descriptive metadata without rewriting history, currency, class,
     * posting IDs or bank-account semantics. Inactive accounts cannot be posted.
     * The existing balance must be zero before deactivation.
     */
    public function updateAccount(int $spaceId, int $accountId, string $name, bool $active, array $bankDetails = []): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 150) {
            throw new DomainException('invalid_account');
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'code', 'name', 'class', 'currency', 'is_bank', 'active', 'institution_name', 'institution_code',
            'branch_number', 'account_number', 'account_type', 'iban', 'swift_bic', 'logo_version')
                ->from('lf_accounts')
                ->where($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            $existing = $q->executeQuery()->fetchAssociative();
            if ($existing === false) { throw new DomainException('account_not_found'); }
            $details = self::normalizeBankDetails($bankDetails, (bool)$existing['is_bank']);
            if (!$active && (bool)$existing['active']) {
                $this->accountGuard->reserve($spaceId, $accountId);
                $balance = $this->db->getQueryBuilder();
                $balance->selectAlias($balance->createFunction('SUM(amount_minor)'), 'amount')
                    ->from('lf_postings')
                    ->where($balance->expr()->eq('space_id', $balance->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($balance->expr()->eq('account_id', $balance->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
                if ((int)($balance->executeQuery()->fetchOne() ?: 0) !== 0) {
                    throw new DomainException('account_has_balance');
                }
            }
            $this->writer->update('lf_accounts', ['name' => $name, 'active' => $active ? 1 : 0, ...$details],
                ['id' => $accountId, 'space_id' => $spaceId]);
            $this->audit($spaceId, 'account.updated', 'account', $accountId);
            $this->db->commit();
            return ['id' => $accountId, 'code' => (string)$existing['code'], 'name' => $name,
                'class' => (string)$existing['class'], 'currency' => (string)$existing['currency'],
                'is_bank' => (bool)$existing['is_bank'], 'active' => $active, ...$details];
        } catch (\Throwable $e) {
            $this->db->rollBack();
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
            $this->db->rollBack();
            throw $e;
        }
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
        // Thin adapter: the two legacy legs are identity legs in the
        // workspace unit. The request_hash and error codes stay unchanged.
        $legs = [
            self::leg($debitId, $amountMinor, 'conversion'),
            self::leg($creditId, -$amountMinor, 'conversion'),
        ];
        return $this->commitJournal($spaceId, $date, $memo, $externalKey, $legs, $hash, $legacyHash,
            $categoryId, $customFields, $notesMarkdown, $paymentMethodId, $currency, true);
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
        array $legs, ?int $categoryId = null, array $customFields = [], ?string $notesMarkdown = null): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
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
        sort($encoded, SORT_STRING);
        $hash = hash('sha256', json_encode(['journal.v2', self::POLICY_VERSION, $currency, $date, $memo,
            $categoryId, $customFields, $notesMarkdown, $encoded], JSON_THROW_ON_ERROR));
        return $this->commitJournal($spaceId, $date, $memo, $externalKey, $normalized, $hash, null,
            $categoryId, $customFields, $notesMarkdown, null, $currency, false, true);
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
        ?int $paymentMethodId, string $currency, bool $workspaceUnitOnly, bool $resolveCategory = false): array {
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
                $resolvedAccountId = $this->categories->resolveForPosting($spaceId, $categoryId);
                if (!in_array($resolvedAccountId, array_column($legs, 'accountId'), true)) {
                    throw new DomainException('category_account_mismatch');
                }
            }
            // Acquire account locks in a globally stable order before posting.
            $ids = array_values(array_unique(array_column($legs, 'accountId')));
            sort($ids, SORT_NUMERIC);
            foreach ($ids as $id) {
                $this->accountGuard->reserve($spaceId, $id);
            }
            $custom = $this->customFields->validateValues($spaceId, $customFields, true, 0, 'journal');
            if ($paymentMethodId !== null) {
                $this->paymentMethods->validateForJournal($spaceId, $paymentMethodId,
                    (int)$legs[0]['accountId'], (int)$legs[1]['accountId']);
            }
            $accounts = [];
            foreach ($ids as $id) {
                $account = $this->findAccount($spaceId, $id);
                if (!$account || !$account['active']
                    || ($workspaceUnitOnly && $account['currency'] !== $currency)) {
                    throw new DomainException('account_not_found');
                }
                $accounts[$id] = $account;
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
            foreach ($legs as $index => $leg) {
                $this->postTyped($spaceId, $id, $leg, $checked[$index], $currency, $fScale,
                    $leg['rateId'] === null ? null : $rows[$leg['rateId']]);
            }
            $this->customFields->saveValues($spaceId, (int)$id, $custom, 'journal');
            $this->audit($spaceId, 'journal.posted', 'journal', $id);
            $this->db->commit();
            return ['id' => $id, 'replayed' => false];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof DomainException
                && ($e->getMessage() === 'fiscal_period_closed' || $e->getMessage() === 'account_reference_busy')) {
                // An identical request may have committed after our replay
                // lookup (before the period closed, or while we waited for the
                // period lock): a replay is never denied. A busy error with no
                // recorded journal is rethrown below.
                $existing = $this->findByKey($spaceId, $externalKey);
                if ($existing !== null) {
                    if ($existing['request_hash'] !== $hash
                        && ($legacyHash === null || $existing['request_hash'] !== $legacyHash)) {
                        throw new DomainException('idempotency_conflict');
                    }
                    return ['id' => (int)$existing['id'], 'replayed' => true];
                }
            }
            if ($e instanceof \OCP\DB\Exception) {
                // When the same key is submitted concurrently on SQLite,
                // one writer may observe the other as BUSY before the winner
                // commits. Re-read after rollback using a new snapshot.
                // Do not turn unrelated failures into a successful response.
                for ($attempt = 0; $attempt < 20; ++$attempt) {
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
                    if ($attempt < 19) {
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
            } catch (DatabaseException $e) {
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
                if (!$sqliteBusy && $reason !== DatabaseException::REASON_DEADLOCK
                    && $reason !== DatabaseException::REASON_LOCK_WAIT_TIMEOUT) {
                    throw $e;
                }
                if ((!$sqlite && $reason === DatabaseException::REASON_LOCK_WAIT_TIMEOUT) || $lockRetries >= 19) {
                    throw new DomainException('concurrent_change', previous: $e);
                }
                ++$lockRetries;
                usleep(30000);
            } catch (DomainException $e) {
                // The covering-period lock translates SQLite contention into
                // account_reference_busy; retry it from a fresh transaction.
                if (!FiscalPeriodService::isRetryableBusy($e) || $lockRetries >= 19) {
                    if ($e->getMessage() === 'account_reference_busy') {
                        // A concurrent request may have committed this same
                        // reversal while we waited: a replay is never denied.
                        $replay = $this->probeReversalReplay($spaceId, $journalId);
                        if ($replay !== null) {
                            return $replay;
                        }
                    }
                    throw $e;
                }
                ++$lockRetries;
                usleep(30000);
            }
        }
    }

    /**
     * Read-only, lock-free lookup of an already committed reversal.
     * @return array<string,mixed>|null
     */
    private function probeReversalReplay(int $spaceId, int $journalId): ?array {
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
        $this->claims->assertReversible($spaceId, $journalId);
        return ['id' => (int)$probed, 'replayed' => true];
    }

    /** @return array<string,mixed> */
    private function reverseOnce(int $spaceId, int $journalId, bool $sqlite): array {
        // Read-only replay probe before any lock: an already committed
        // reversal is returned without contending for the period lock. The
        // locked re-check below still covers a reversal committing after it.
        $replay = $this->probeReversalReplay($spaceId, $journalId);
        if ($replay !== null) {
            return $replay;
        }
        $this->db->beginTransaction();
        try {
            // Lock order: the period receiving the reversal first, then the
            // original journal. The original closed entry is never mutated.
            $reversalDate = date('Y-m-d');
            $reversalPeriodClosed = $this->periods->lockPeriodClosed($spaceId, $reversalDate);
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
            if ($reversalPeriodClosed) {
                throw new DomainException('fiscal_period_closed');
            }

            $key = 'reverse:' . $journalId;
            if ($this->findByKey($spaceId, $key) !== null) {
                // The legacy key belongs to another journal. A slash is outside
                // the ordinary journal key alphabet, so no client key is reserved.
                $key = 'reverse/' . $journalId;
            }
            $q = $this->db->getQueryBuilder();
            $q->select('account_id', 'amount_minor', 'currency', 'functional_currency', 'functional_scale',
                'original_currency', 'original_scale', 'original_minor', 'leg_kind', 'leg_reason', 'leg_evidence',
                'fx_rate_id', 'fx_rate', 'fx_source_scale', 'fx_target_scale', 'fx_metadata_version',
                'fx_effective_on', 'policy_version')->from('lf_postings')
                ->where($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            $posts = $q->executeQuery()->fetchAllAssociative();
            if (count($posts) < 2) {
                throw new DomainException('invalid_original_postings');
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
            }
            $this->audit($spaceId, 'journal.reversed', 'journal', $journalId);
            $this->db->commit();
            return ['id' => $id, 'replayed' => false];
        } catch (\Throwable $e) {
            $this->db->rollBack();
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
        $q->select('id', 'active', 'currency')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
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
        string $currency, int $scale, ?array $rate): void {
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
    }

    private function audit(int $spaceId, string $action, string $entity, int $entityId): void {
        $this->writer->insert('lf_audit', [
            'space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => $entity, 'entity_id' => $entityId, 'occurred_at' => time(),
        ]);
    }
}
