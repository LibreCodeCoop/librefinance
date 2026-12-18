<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * Read-only history of source bank reconciliation closings (statement checkpoints) of an account: the
 * covered period, the closing balance and whether the source marked it reconciled. Closings are only
 * imported (deterministic key per source record; an exact replay writes nothing, a different payload under
 * the same key is reported, never overwritten) and listed beside the account with the ledger balance of
 * that account on the closing date. Nothing is posted, matched, adjusted or certified.
 */
final class StatementClosingService {
    private const MODULE = 'librefinance_banking';
    private const MAX_MINOR = 9000000000000;
    public const MAX_LIST = 500;
    private const DATE = '/\A(?!0000)[0-9]{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01])\z/';
    private const INSTANT = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/';

    public function __construct(
        private FinanceApi $finance,
        private IDBConnection $db,
        private IUserSession $session,
    ) {}

    /** Deterministic origin key of one source closing (64 characters). */
    public static function key(string $system, string $companyId, string $sourceId): string {
        return hash('sha256', json_encode(['librefinance.statement-closing.v1', $system, $companyId, $sourceId],
            JSON_THROW_ON_ERROR));
    }

    /**
     * Import mapped closings inside the caller's transaction. Each row names an existing bank account of the
     * workspace (active or not: the history of an archived account stays its own) in the account currency.
     *
     * @param list<array{key:string,sourceId:string,accountId:int,currency:string,periodFrom:?string,
     *     periodThrough:string,closingMinor:int,reconciled:bool,sourceDeletedAt:?string}> $rows
     * @return array{created:int,replayed:int,unresolved:list<array{sourceId:string,reason:string}>}
     */
    public function importHistorical(int $spaceId, array $rows): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.import_statement');
        $out = ['created' => 0, 'replayed' => 0, 'unresolved' => []];
        if ($rows === []) {
            return $out;
        }
        $uid = $this->uid();
        $accounts = $this->accounts($spaceId, array_values(array_unique(array_column($rows, 'accountId'))));
        foreach ($rows as $row) {
            $reason = $this->rowReason($row, $accounts);
            if ($reason !== null) {
                $out['unresolved'][] = ['sourceId' => (string)$row['sourceId'], 'reason' => $reason];
                continue;
            }
            $values = ['account_id' => (int)$row['accountId'], 'period_from' => $row['periodFrom'],
                'period_through' => $row['periodThrough'], 'closing_minor' => (int)$row['closingMinor'],
                'currency' => (string)$row['currency'], 'reconciled' => $row['reconciled'] ? 1 : 0,
                'source_deleted_at' => $row['sourceDeletedAt']];
            $existing = $this->byKey($spaceId, (string)$row['key']);
            if ($existing !== null) {
                $same = true;
                foreach ($values as $column => $value) {
                    $stored = $existing[$column];
                    if ($stored !== null && is_int($value)) {
                        $stored = (int)$stored;
                    }
                    if ($stored !== $value) {
                        $same = false;
                    }
                }
                if ($same) {
                    ++$out['replayed'];
                } else {
                    $out['unresolved'][] = ['sourceId' => (string)$row['sourceId'], 'reason' => 'closing_conflict'];
                }
                continue;
            }
            $q = $this->db->getQueryBuilder();
            $params = ['space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'origin_key' => $q->createNamedParameter((string)$row['key']),
                'created_by' => $q->createNamedParameter($uid),
                'created_at' => $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT)];
            foreach ($values as $column => $value) {
                $params[$column] = $q->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL
                    : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
            }
            $q->insert('lfb_statement_closings')->values($params)->executeStatement();
            ++$out['created'];
        }
        return $out;
    }

    /**
     * Closings of one bank account (active or archived account), oldest period first, with the ledger
     * balance of the account on each closing date (posted journals effective up to that date).
     *
     * @return array{accountId:int,currency:string,currencyPrecision:int,closings:list<array<string,mixed>>,truncated:bool}
     */
    public function listForAccount(int $spaceId, int $accountId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'bank.read');
        $account = $this->accounts($spaceId, [$accountId])[$accountId] ?? null;
        if ($account === null) {
            throw new DomainException('bank_account_not_found');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'period_from', 'period_through', 'closing_minor', 'currency', 'reconciled',
            'source_deleted_at')->from('lfb_statement_closings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->orderBy('period_through', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults(self::MAX_LIST + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $truncated = count($rows) > self::MAX_LIST;
        $rows = array_slice($rows, 0, self::MAX_LIST);
        $daily = $this->dailyLedger($spaceId, $accountId);
        $closings = [];
        $running = 0;
        $i = 0;
        $days = array_keys($daily);
        foreach ($rows as $row) {
            $through = (string)$row['period_through'];
            while ($i < count($days) && $days[$i] <= $through) {
                $running += $daily[$days[$i]];
                ++$i;
            }
            $closing = (int)$row['closing_minor'];
            $sameCurrency = (string)$row['currency'] === $account['currency'];
            $closings[] = ['id' => (int)$row['id'],
                'periodFrom' => $row['period_from'] === null ? null : (string)$row['period_from'],
                'periodThrough' => $through, 'closingMinor' => $closing, 'currency' => (string)$row['currency'],
                'reconciled' => (int)$row['reconciled'] === 1,
                'archived' => $row['source_deleted_at'] !== null,
                'sourceDeletedAt' => $row['source_deleted_at'] === null ? null : (string)$row['source_deleted_at'],
                'ledgerMinor' => $sameCurrency ? $running : null,
                'differenceMinor' => $sameCurrency ? $running - $closing : null,
                'status' => !$sameCurrency ? 'unknown' : ($running === $closing ? 'matched' : 'difference')];
        }
        return ['accountId' => $accountId, 'currency' => $account['currency'],
            'currencyPrecision' => CurrencyMetadata::precision($account['currency']), 'closings' => $closings,
            'truncated' => $truncated];
    }

    /** @return array<string,int> posted ledger movement of the account per effective day, ascending */
    private function dailyLedger(int $spaceId, int $accountId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('j.effective_on')->selectAlias($q->func()->sum('p.amount_minor'), 'total')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', $q->expr()->andX(
                $q->expr()->eq('j.id', 'p.journal_id'), $q->expr()->eq('j.space_id', 'p.space_id')))
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->groupBy('j.effective_on')->orderBy('j.effective_on', 'ASC');
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $out[(string)$row['effective_on']] = (int)$row['total'];
        }
        return $out;
    }

    /** @return array<int,array{currency:string}> bank accounts of the workspace, active or not */
    private function accounts(int $spaceId, array $ids): array {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'currency')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->eq('is_bank', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $out[(int)$row['id']] = ['currency' => (string)$row['currency']];
        }
        return $out;
    }

    private function rowReason(array $row, array $accounts): ?string {
        $account = $accounts[(int)($row['accountId'] ?? 0)] ?? null;
        if ($account === null) {
            return 'target_missing';
        }
        if (($row['currency'] ?? null) !== $account['currency']) {
            return 'currency_mismatch';
        }
        $from = $row['periodFrom'] ?? null;
        $through = $row['periodThrough'] ?? null;
        if (!is_string($through) || !self::validDate($through) || ($from !== null
            && (!is_string($from) || !self::validDate($from) || $from > $through))) {
            return 'period_invalid';
        }
        $minor = $row['closingMinor'] ?? null;
        if (!is_int($minor) || abs($minor) > self::MAX_MINOR) {
            return 'amount_invalid';
        }
        $deleted = $row['sourceDeletedAt'] ?? null;
        if ($deleted !== null && (!is_string($deleted) || preg_match(self::INSTANT, $deleted) !== 1)) {
            return 'source_deleted_at_invalid';
        }
        if (!is_string($row['key'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $row['key']) !== 1) {
            throw new DomainException('invalid_statement_closing');
        }
        return null;
    }

    private static function validDate(string $date): bool {
        if (preg_match(self::DATE, $date) !== 1) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        return checkdate($m, $d, $y);
    }

    /** @return ?array<string,mixed> */
    private function byKey(int $spaceId, string $key): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('account_id', 'period_from', 'period_through', 'closing_minor', 'currency', 'reconciled',
            'source_deleted_at')->from('lfb_statement_closings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('origin_key', $q->createNamedParameter($key)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
