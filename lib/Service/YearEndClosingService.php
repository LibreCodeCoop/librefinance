<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccountHierarchy;
use OCA\LibreFinance\Domain\Accounting\AccountNature;
use OCA\LibreFinance\Domain\Accounting\YearEndClosingPlan;
use OCA\LibreFinance\Domain\Currency\JournalPostingValidation;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Year-end result closing of a prepared fiscal year: one balanced journal on
 * the last day of the year brings every result account (nature "result") to
 * zero against a remainder equity account, with optional allocation rules of
 * a surplus to other equity accounts. Preview writes nothing; confirmation
 * posts exactly the previewed plan through the ledger boundary (ledger.post,
 * period lock, replay by key) and re-checks it under the account locks.
 *
 * A chart with more result accounts than one journal holds is closed in
 * steps: each confirmation posts the next accounts and the allocation goes
 * with the last step. A later closing of the same year (after late
 * postings) posts only the difference.
 *
 * The year cannot be closed while documents issued up to its last day wait to
 * be posted (accrual basis), a journal of the year does not balance or the
 * result of an earlier year is still open: the preview lists them. The closing
 * takes the whole balance of the result accounts, so an earlier result would
 * enter this year's result and its allocation. Returning the year to draft
 * reverses its closing.
 */
class YearEndClosingService {
    private const MEMO_PREFIX = 'Year-end closing ';
    /** Items listed by a preview; blockerCount has the total. */
    private const MAX_BLOCKERS = 100;

    public function __construct(
        private IDBConnection $db,
        private AccessService $access,
        private LedgerService $ledger,
        private AccrualPostingService $accruals,
        private FiscalPeriodService $periods,
    ) {}

    /**
     * Return a prepared year to draft. Its closing journals that are still in
     * effect are reversed in the same transaction (needs ledger.reverse).
     *
     * @return array<string, mixed>
     */
    public function reopenYear(int $spaceId, int $yearId, int $expectedRevision): array {
        return $this->periods->reopenYear($spaceId, $yearId, $expectedRevision,
            function (string $endsOn) use ($spaceId, $yearId): void {
                // A concurrent confirmation holds this lock until it commits: read the journals after it.
                $this->periods->assertPostingAllowed($spaceId, $endsOn);
                foreach ($this->effectiveClosingIds($spaceId, $yearId) as $journalId) {
                    $this->ledger->reverse($spaceId, $journalId);
                }
            });
    }

    /**
     * @param list<mixed> $rules list of {accountId, basisPoints}
     * @return array<string, mixed>
     */
    public function preview(int $spaceId, int $yearId, int $remainderAccountId, array $rules): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        return $this->compute($spaceId, $yearId, $remainderAccountId, $rules)['preview'];
    }

    /**
     * @param list<mixed> $rules
     * @return array<string, mixed>
     */
    public function confirm(int $spaceId, int $yearId, int $remainderAccountId, array $rules, string $previewHash,
        bool $confirmed): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        if (!$confirmed) {
            throw new DomainException('confirmation_required');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $previewHash) !== 1) {
            throw new DomainException('invalid_preview_hash');
        }
        $key = self::journalKey($yearId, $previewHash);
        $posted = $this->journalByKey($spaceId, $key);
        if ($posted !== null) {
            // A lost response: the previewed step is already posted.
            return ['journalId' => $posted, 'replayed' => true, 'previewHash' => $previewHash];
        }
        $computed = $this->compute($spaceId, $yearId, $remainderAccountId, $rules);
        $preview = $computed['preview'];
        if (!hash_equals($preview['previewHash'], $previewHash)) {
            throw new DomainException('preview_stale');
        }
        if ($preview['blockerCount'] > 0) {
            throw new DomainException('closing_blocked');
        }
        if (!$preview['canConfirm']) {
            throw new DomainException($preview['unresolved'] !== [] ? 'closing_unresolved' : 'closing_empty');
        }
        $result = $this->ledger->postYearClosingJournal($spaceId, $preview['endsOn'],
            mb_substr(self::MEMO_PREFIX . $preview['yearLabel'], 0, 255), $key, $computed['legs'],
            function () use ($spaceId, $yearId, $remainderAccountId, $rules, $previewHash): void {
                $again = $this->compute($spaceId, $yearId, $remainderAccountId, $rules)['preview'];
                if (!hash_equals($again['previewHash'], $previewHash)) {
                    throw new DomainException('preview_stale');
                }
                if ($again['blockerCount'] > 0) {
                    throw new DomainException('closing_blocked');
                }
            });
        return ['journalId' => (int)$result['id'], 'replayed' => (bool)$result['replayed'], 'previewHash' => $previewHash];
    }

    public static function journalKey(int $yearId, string $previewHash): string {
        return LedgerService::CLOSING_KEY_PREFIX . $yearId . ':' . substr($previewHash, 0, 40);
    }

    /**
     * @param list<mixed> $rules
     * @return array{preview:array<string,mixed>,legs:list<array<string,mixed>>}
     */
    private function compute(int $spaceId, int $yearId, int $remainderAccountId, array $rules): array {
        $year = $this->year($spaceId, $yearId);
        if ((string)$year['status'] !== 'ready_for_closure') {
            throw new DomainException('fiscal_year_not_prepared');
        }
        $endsOn = (string)$year['ends_on'];
        $currency = $this->spaceCurrency($spaceId);
        $accounts = $this->accounts($spaceId);
        $rules = self::normalizeRules($rules, $remainderAccountId);
        foreach (array_merge([$remainderAccountId], array_column($rules, 'accountId')) as $id) {
            $account = $accounts[$id] ?? null;
            if ($account === null) {
                throw new DomainException('account_not_found');
            }
            if ((string)$account['class'] !== 'equity' || !(bool)$account['active']
                || (string)$account['kind'] !== AccountHierarchy::KIND_LEAF || (string)$account['currency'] !== $currency) {
                throw new DomainException('invalid_closing_account');
            }
        }
        $closingIds = $this->closingJournalIds($spaceId, $yearId);
        $total = $this->sums($spaceId, $endsOn, null);
        $closing = $closingIds === [] ? [] : $this->sums($spaceId, $endsOn, $closingIds);
        $results = [];
        $lines = [];
        $unresolved = [];
        foreach ($accounts as $id => $account) {
            if (!self::isResultLeaf($account)) {
                continue;
            }
            $current = $total[$id] ?? 0;
            $base = $current - ($closing[$id] ?? 0);
            if ($current === 0 && $base === 0) {
                continue;
            }
            if ((string)$account['currency'] !== $currency) {
                $unresolved[] = ['accountId' => $id, 'code' => (string)$account['code'], 'reason' => 'foreign_currency'];
                continue;
            }
            $results[] = ['accountId' => $id, 'currentMinor' => $current, 'baseMinor' => $base];
        }
        $ruleRows = [];
        foreach ($rules as $rule) {
            $ruleRows[] = $rule + ['postedMinor' => $closing[$rule['accountId']] ?? 0];
        }
        $plan = YearEndClosingPlan::compute($results, $ruleRows, JournalPostingValidation::MAX_LEGS - 1 - count($rules));
        $legs = [];
        foreach ($plan['resultLegs'] as $leg) {
            $lines[] = self::line($accounts[$leg['accountId']], $leg['amountMinor']);
            $legs[] = self::leg($leg['accountId'], $leg['amountMinor']);
        }
        $shares = [];
        foreach ($plan['shares'] as $share) {
            $shares[] = self::line($accounts[$share['accountId']], $share['amountMinor']) + [
                'basisPoints' => $share['basisPoints'], 'targetMinor' => $share['targetMinor'], 'postedMinor' => $share['postedMinor'],
            ];
            if ($share['amountMinor'] !== 0) {
                $legs[] = self::leg($share['accountId'], $share['amountMinor']);
            }
        }
        if ($plan['remainderMinor'] !== 0) {
            $legs[] = self::leg($remainderAccountId, $plan['remainderMinor']);
        }
        // The closing journals already posted are part of the state: after a reversal the same
        // legs are a new step, never a replay of the reversed journal.
        sort($closingIds, SORT_NUMERIC);
        $hash = hash('sha256', json_encode(['year-close.v1', $spaceId, $yearId, $endsOn, $currency, $remainderAccountId,
            $rules, $legs, $plan['netResultMinor'], $closingIds], JSON_THROW_ON_ERROR));
        $blockers = $this->blockers($spaceId, (string)$year['starts_on'], $endsOn, $accounts);
        $preview = [
            'yearId' => $yearId,
            'yearLabel' => (string)$year['label'],
            'endsOn' => $endsOn,
            'currency' => $currency,
            'netResultMinor' => $plan['netResultMinor'],
            'lines' => $lines,
            'shares' => $shares,
            'remainder' => self::line($accounts[$remainderAccountId], $plan['remainderMinor']),
            'remainingAccounts' => $plan['remaining'],
            'finalStep' => $plan['final'],
            'unresolved' => $unresolved,
            'blockers' => $blockers['items'],
            'blockerCount' => $blockers['count'],
            'canConfirm' => $unresolved === [] && $blockers['count'] === 0 && count($legs) >= 2,
            'previewHash' => $hash,
        ];
        return ['preview' => $preview, 'legs' => $legs];
    }

    /**
     * What must be solved before the year is closed: the result of earlier
     * years, documents waiting for their accrual and journals whose postings
     * do not add up to zero.
     *
     * @param array<int, array<string,mixed>> $accounts
     * @return array{count:int,items:list<array{kind:string,id:int,reference:string,date:string,reason:string}>}
     */
    private function blockers(int $spaceId, string $startsOn, string $endsOn, array $accounts): array {
        $items = [];
        $dayBefore = (new \DateTimeImmutable($startsOn))->modify('-1 day')->format('Y-m-d');
        if ($this->hasOpenResult($spaceId, $dayBefore, $accounts)) {
            $items[] = ['kind' => 'year', 'id' => 0, 'reference' => '', 'date' => $dayBefore, 'reason' => 'earlier_result_open'];
        }
        $earlier = count($items);
        $pending = $this->accruals->pendingThrough($spaceId, $endsOn, self::MAX_BLOCKERS);
        foreach ($pending['items'] as $d) {
            $items[] = ['kind' => 'accrual', 'id' => $d['invoiceId'], 'reference' => $d['number'],
                'date' => $d['issueOn'], 'reason' => $d['reason']];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('j.id', 'j.memo', 'j.effective_on')->from('lf_journals', 'j')
            ->innerJoin('j', 'lf_postings', 'p', $q->expr()->eq('p.journal_id', 'j.id'))
            ->where($q->expr()->eq('j.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter($startsOn)))
            ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($endsOn)))
            ->groupBy('j.id', 'j.memo', 'j.effective_on')
            ->having($q->expr()->neq($q->func()->sum('p.amount_minor'), $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->orderBy('j.id', 'ASC');
        $unbalanced = $q->executeQuery()->fetchAllAssociative();
        foreach ($unbalanced as $row) {
            $items[] = ['kind' => 'journal', 'id' => (int)$row['id'], 'reference' => (string)$row['memo'],
                'date' => (string)$row['effective_on'], 'reason' => 'unbalanced'];
        }
        return ['count' => $earlier + $pending['count'] + count($unbalanced),
            'items' => array_slice($items, 0, self::MAX_BLOCKERS)];
    }

    /**
     * Whether a result account has a balance at the end of a day.
     *
     * @param array<int, array<string,mixed>> $accounts
     */
    private function hasOpenResult(int $spaceId, string $date, array $accounts): bool {
        foreach ($this->sums($spaceId, $date, null) as $id => $amount) {
            if ($amount !== 0 && isset($accounts[$id]) && self::isResultLeaf($accounts[$id])) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $account */
    private static function isResultLeaf(array $account): bool {
        return (string)$account['kind'] === AccountHierarchy::KIND_LEAF
            && AccountNature::effective((string)$account['class'],
                $account['nature'] === null ? null : (string)$account['nature']) === AccountNature::RESULT;
    }

    /**
     * @param list<mixed> $rules
     * @return list<array{accountId:int,basisPoints:int}>
     */
    public static function normalizeRules(array $rules, int $remainderAccountId): array {
        if (!array_is_list($rules) || count($rules) > YearEndClosingPlan::MAX_RULES || $remainderAccountId < 1) {
            throw new DomainException('invalid_closing_rule');
        }
        $out = [];
        $seen = [$remainderAccountId => true];
        $sum = 0;
        foreach ($rules as $rule) {
            if (!is_array($rule) || array_diff(array_keys($rule), ['accountId', 'basisPoints']) !== []
                || !is_int($rule['accountId'] ?? null) || !is_int($rule['basisPoints'] ?? null)
                || $rule['accountId'] < 1 || $rule['basisPoints'] < 1 || $rule['basisPoints'] > YearEndClosingPlan::FULL
                || isset($seen[$rule['accountId']])) {
                throw new DomainException('invalid_closing_rule');
            }
            $seen[$rule['accountId']] = true;
            $sum += $rule['basisPoints'];
            $out[] = ['accountId' => $rule['accountId'], 'basisPoints' => $rule['basisPoints']];
        }
        if ($sum > YearEndClosingPlan::FULL) {
            throw new DomainException('invalid_closing_rule');
        }
        return $out;
    }

    /** @param array<string,mixed> $account */
    private static function line(array $account, int $amountMinor): array {
        return ['accountId' => (int)$account['id'], 'code' => (string)$account['code'], 'name' => (string)$account['name'],
            'amountMinor' => $amountMinor];
    }

    /** @return array<string,mixed> */
    private static function leg(int $accountId, int $amountMinor): array {
        return ['accountId' => $accountId, 'functionalMinor' => $amountMinor, 'kind' => 'conversion'];
    }

    /** @return array<string,mixed> */
    private function year(int $spaceId, int $yearId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'label', 'starts_on', 'ends_on', 'status')->from('lf_fiscal_years')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($yearId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('fiscal_year_not_found');
        }
        return $row;
    }

    private function spaceCurrency(int $spaceId): string {
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $currency = $q->executeQuery()->fetchOne();
        if ($currency === false) {
            throw new DomainException('space_not_found');
        }
        return (string)$currency;
    }

    /** @return array<int, array<string,mixed>> keyed by id, in code order */
    private function accounts(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'name', 'class', 'kind', 'active', 'currency', 'nature')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('code', 'ASC')->addOrderBy('id', 'ASC');
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $out[(int)$row['id']] = $row;
        }
        return $out;
    }

    private function journalByKey(int $spaceId, string $key): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('external_key', $q->createNamedParameter($key)));
        $id = $q->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /** Closing journals of this year that were not reversed, the latest first. @return list<int> */
    private function effectiveClosingIds(int $spaceId, int $yearId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('j.id')->from('lf_journals', 'j')
            ->leftJoin('j', 'lf_journals', 'r', $q->expr()->andX(
                $q->expr()->eq('r.reversed_journal_id', 'j.id'), $q->expr()->eq('r.space_id', 'j.space_id')))
            ->where($q->expr()->eq('j.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->like('j.external_key', $q->createNamedParameter(
                $this->db->escapeLikeParameter(LedgerService::CLOSING_KEY_PREFIX . $yearId . ':') . '%')))
            ->andWhere($q->expr()->isNull('r.id'))
            ->orderBy('j.id', 'DESC');
        return array_map('intval', $q->executeQuery()->fetchFirstColumn());
    }

    /** Closing journals of this year and the reversals of any of them. @return list<int> */
    private function closingJournalIds(int $spaceId, int $yearId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->like('external_key', $q->createNamedParameter(
                $this->db->escapeLikeParameter(LedgerService::CLOSING_KEY_PREFIX . $yearId . ':') . '%')));
        $ids = array_map('intval', $q->executeQuery()->fetchFirstColumn());
        if ($ids === []) {
            return [];
        }
        $r = $this->db->getQueryBuilder();
        $r->select('id')->from('lf_journals')
            ->where($r->expr()->eq('space_id', $r->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($r->expr()->in('reversed_journal_id', $r->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        return array_values(array_unique(array_merge($ids, array_map('intval', $r->executeQuery()->fetchFirstColumn()))));
    }

    /**
     * Functional sums per account of the postings dated up to $endsOn, of all
     * journals or only of $journalIds.
     *
     * @param list<int>|null $journalIds
     * @return array<int, int>
     */
    private function sums(int $spaceId, string $endsOn, ?array $journalIds): array {
        $q = $this->db->getQueryBuilder();
        $q->select('p.account_id')->selectAlias($q->func()->sum('p.amount_minor'), 'total')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', $q->expr()->eq('j.id', 'p.journal_id'))
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($endsOn)))
            ->groupBy('p.account_id');
        if ($journalIds !== null) {
            $q->andWhere($q->expr()->in('p.journal_id', $q->createNamedParameter($journalIds, IQueryBuilder::PARAM_INT_ARRAY)));
        }
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $value = (string)$row['total'];
            if (preg_match('/^-?\d{1,18}$/D', $value) !== 1) {
                throw new DomainException('amount_out_of_range');
            }
            $out[(int)$row['account_id']] = (int)$value;
        }
        return $out;
    }
}
