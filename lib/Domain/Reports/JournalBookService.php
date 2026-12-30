<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\Exception as DatabaseException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Journal book (livro diário): every posted entry of a period in date order,
 * with all its debits and credits. Reversals and year-end closings are entries
 * like any other. The number of an entry is its position in the period.
 */
final class JournalBookService {
    private const MODULE = 'librefinance_reports';
    private const PAGE_SIZE = 50;
    private const EXPORT_PAGE_SIZE = 1000;

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private LedgerQueryBudget $budget) {}

    /** @return array<string,mixed> */
    public function page(int $spaceId, string $from, string $through, string $snapshot = '',
        string $afterDate = '', int $afterId = 0, bool $export = false): array {
        $this->authorize($spaceId, $export);
        self::date($from);
        self::date($through);
        if ($through < $from) {
            throw new DomainException('invalid_period');
        }
        if ($afterId < 0 || ($afterId === 0) !== ($afterDate === '')
            || ($afterId > 0 && ($snapshot === '' || $afterDate < $from || $afterDate > $through))
            || ($snapshot !== '' && preg_match('/^[0-9a-f]{64}$/D', $snapshot) !== 1)) {
            throw new DomainException('invalid_cursor');
        }
        if ($afterDate !== '') {
            self::date($afterDate);
        }
        $currency = $this->finance->currency($spaceId, self::MODULE);
        if (!CurrencyMetadata::isCreatable($currency)) {
            throw new DomainException('ledger_currency_mismatch');
        }
        return $this->budget->run($spaceId, fn (): array => $this->read($spaceId, $from, $through, $snapshot,
            $afterDate, $afterId, $export, $currency));
    }

    /** @return array<string,mixed> */
    private function read(int $spaceId, string $from, string $through, string $snapshot, string $afterDate,
        int $afterId, bool $export, string $currency): array {
        $summary = $this->summary($spaceId, $from, $through, $currency);
        $fingerprint = hash('sha256', json_encode(['journal-book.v1', $spaceId, $from, $through, $currency, $summary],
            JSON_THROW_ON_ERROR));
        if ($snapshot !== '' && !hash_equals($fingerprint, $snapshot)) {
            throw new DomainException('ledger_report_changed');
        }
        $number = $afterId > 0 ? $this->position($spaceId, $from, $afterDate, $afterId) : 0;
        $size = $export ? self::EXPORT_PAGE_SIZE : self::PAGE_SIZE;
        $q = $this->journals($spaceId, $from, $through);
        $q->select('j.id', 'j.effective_on', 'j.memo', 'j.reversed_journal_id')
            ->orderBy('j.effective_on', 'ASC')->addOrderBy('j.id', 'ASC')->setMaxResults($size + 1);
        if ($afterId > 0) {
            $q->andWhere($q->expr()->orX(
                $q->expr()->gt('j.effective_on', $q->createNamedParameter($afterDate)),
                $q->expr()->andX(
                    $q->expr()->eq('j.effective_on', $q->createNamedParameter($afterDate)),
                    $q->expr()->gt('j.id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)),
                ),
            ));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $postings = $this->postings($spaceId, array_map(static fn (array $r): int => (int)$r['id'], $rows), $currency);
        $journals = [];
        foreach ($rows as $row) {
            $journals[] = [
                'number' => ++$number,
                'id' => (int)$row['id'],
                'date' => (string)$row['effective_on'],
                'memo' => (string)$row['memo'],
                'reversedJournalId' => $row['reversed_journal_id'] === null ? null : (int)$row['reversed_journal_id'],
                'postings' => $postings[(int)$row['id']] ?? [],
            ];
        }
        // Posted entries are immutable: a different summary means new entries became visible between the reads.
        if ($summary !== $this->summary($spaceId, $from, $through, $currency)
            || (!$hasMore && $number !== $summary['journalCount'])) {
            throw new DomainException('ledger_report_changed');
        }
        $this->authorize($spaceId, $export);
        $last = $hasMore ? $journals[count($journals) - 1] : null;
        return [
            'currency' => $currency,
            'currencyPrecision' => CurrencyMetadata::precision($currency),
            'from' => $from,
            'through' => $through,
            'snapshot' => $fingerprint,
            'journalCount' => $summary['journalCount'],
            'debitMinor' => (string)$summary['debit'],
            'creditMinor' => (string)$summary['credit'],
            'journals' => $journals,
            'nextCursor' => $last === null ? null : ['afterDate' => $last['date'], 'afterId' => $last['id']],
        ];
    }

    private function authorize(int $spaceId, bool $export): void {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, $export ? 'reports.export' : 'reports.read');
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'ledger.read');
    }

    private function journals(int $spaceId, string $from, string $through): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        return $q->from('lf_journals', 'j')
            ->where($q->expr()->eq('j.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($through)));
    }

    /** How many entries of the period come up to the cursor, which must be one of them. */
    private function position(int $spaceId, string $from, string $afterDate, int $afterId): int {
        $q = $this->journals($spaceId, $from, $afterDate);
        $q->select('j.id')->andWhere($q->expr()->eq('j.id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.effective_on', $q->createNamedParameter($afterDate)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException('invalid_cursor');
        }
        $q = $this->journals($spaceId, $from, $afterDate);
        $q->select($q->func()->count('j.id'))->andWhere($q->expr()->orX(
            $q->expr()->lt('j.effective_on', $q->createNamedParameter($afterDate)),
            $q->expr()->lte('j.id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)),
        ));
        return (int)$q->executeQuery()->fetchOne();
    }

    /** @return array{journalCount:int,maxId:int,debit:int,credit:int} */
    private function summary(int $spaceId, string $from, string $through, string $currency): array {
        $q = $this->journals($spaceId, $from, $through);
        $q->innerJoin('j', 'lf_postings', 'p', 'p.journal_id = j.id AND p.space_id = j.space_id')
            ->selectAlias($q->createFunction('COUNT(DISTINCT j.id)'), 'journal_count')
            ->selectAlias($q->createFunction('MAX(j.id)'), 'max_id')
            ->selectAlias($q->createFunction('MIN(p.currency)'), 'min_currency')
            ->selectAlias($q->createFunction('MAX(p.currency)'), 'max_currency')
            ->selectAlias($q->createFunction('SUM(CASE WHEN p.amount_minor > 0 THEN p.amount_minor ELSE 0 END)'), 'debit')
            ->selectAlias($q->createFunction('SUM(CASE WHEN p.amount_minor < 0 THEN p.amount_minor ELSE 0 END)'), 'credit');
        try {
            $row = $q->executeQuery()->fetchAssociative();
        } catch (DatabaseException $e) {
            // SQLite adds with a signed 64-bit accumulator.
            if (str_contains(strtolower($e->getMessage()), 'integer overflow')) {
                throw new DomainException('money_overflow', previous: $e);
            }
            throw $e;
        }
        if ($row === false) {
            throw new \LogicException('missing_ledger_aggregate');
        }
        if ($row['min_currency'] !== null && ($row['min_currency'] !== $currency || $row['max_currency'] !== $currency)) {
            throw new DomainException('ledger_currency_mismatch');
        }
        return [
            'journalCount' => (int)$row['journal_count'],
            'maxId' => (int)($row['max_id'] ?? 0),
            'debit' => self::integer($row['debit'] ?? 0),
            'credit' => -self::integer($row['credit'] ?? 0),
        ];
    }

    /**
     * @param list<int> $journalIds
     * @return array<int,list<array{accountId:int,code:string,name:string,debitMinor:string,creditMinor:string}>>
     */
    private function postings(int $spaceId, array $journalIds, string $currency): array {
        if ($journalIds === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('p.journal_id', 'p.account_id', 'p.amount_minor', 'p.currency', 'a.code', 'a.name')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('p.journal_id', $q->createNamedParameter($journalIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('p.id', 'ASC');
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            if ($row['currency'] !== $currency) {
                throw new DomainException('ledger_currency_mismatch');
            }
            $amount = self::integer($row['amount_minor']);
            $out[(int)$row['journal_id']][] = [
                'accountId' => (int)$row['account_id'],
                'code' => (string)$row['code'],
                'name' => (string)$row['name'],
                'debitMinor' => (string)max(0, $amount),
                'creditMinor' => (string)max(0, -$amount),
            ];
        }
        return $out;
    }

    private static function date(string $value): void {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1 || $date === false
            || $date->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
    }

    private static function integer(mixed $value): int {
        $integer = is_int($value) ? $value : filter_var((string)$value, FILTER_VALIDATE_INT);
        if ($integer === false || $integer === PHP_INT_MIN) {
            throw new DomainException('money_overflow');
        }
        return $integer;
    }
}
