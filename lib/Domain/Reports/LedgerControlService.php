<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Read-only destination ledger controls for independent migration reconciliation.
 *
 * Uses the posted, debit-positive semantics of GeneralLedgerService: only posted
 * journals count, a positive posting is a debit and a negative one a credit.
 * The positive debit total and the absolute negative credit total are two
 * separate aggregates in the registered functional currency and scale.
 *
 * The cutoff is a LABEL for the inclusive effective_on date (that date's UTC end
 * of day). Transaction timestamps are never converted. An unavailable total,
 * unknown precision or incompatible currency omits the control: the result is
 * unverified for ControlTotalComparator, never zero. Matching destination
 * totals alone do not prove source coverage or accounting equivalence.
 */
final class LedgerControlService {
    private const MODULE = 'librefinance_reports';
    private const PAGE_SIZE = 50;
    private const CANONICAL = '/^(?:0|[1-9][0-9]{0,37})$/D';

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private LedgerQueryBudget $budget) {}

    /**
     * @param string $cutoff Optional caller label; it must equal the label of effectiveOn.
     * @param string $continuation Opaque token of the previous page, empty for the first page.
     * @return array<string,mixed>
     */
    public function controls(int $spaceId, string $effectiveOn, string $cutoff = '',
        string $continuation = ''): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.read');
        $label = self::cutoffLabel($effectiveOn);
        if ($cutoff !== '' && $cutoff !== $label) {
            throw new DomainException('incompatible_cutoff');
        }
        $token = $continuation === '' ? null : self::decode($continuation);
        if ($token !== null && ($token['s'] !== $spaceId || $token['d'] !== $effectiveOn)) {
            throw new DomainException('incompatible_cutoff');
        }
        return $this->budget->run($spaceId, fn(): array => $this->read($spaceId, $effectiveOn, $label, $token));
    }

    /** The comparator cutoff label of an inclusive effective date: its UTC end of day. */
    public static function cutoffLabel(string $effectiveOn): string {
        if (!preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $effectiveOn)) {
            throw new DomainException('invalid_date');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveOn, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $effectiveOn) {
            throw new DomainException('invalid_date');
        }
        return $effectiveOn . 'T23:59:59Z';
    }

    /**
     * @param array{s:int,d:string,a:int,f:string}|null $token
     * @return array<string,mixed>
     */
    private function read(int $spaceId, string $effectiveOn, string $label, ?array $token): array {
        $scope = $this->finance->ledgerControlScope($spaceId, self::MODULE);
        $currency = $scope['currency'];
        $precision = $scope['currencyPrecision'];
        $state = $this->state($spaceId, $effectiveOn, $currency);
        $fingerprint = self::fingerprint($spaceId, $effectiveOn, $currency, $precision, $state);
        if ($token !== null && !hash_equals($fingerprint, $token['f'])) {
            throw new DomainException('ledger_report_changed');
        }
        $afterId = $token['a'] ?? 0;
        $page = $this->accounts($spaceId, $effectiveOn, $currency, $afterId);
        // Posted facts are immutable; newly visible postings or changed accounts
        // between the reads mean the result mixes ledger versions.
        $again = $this->state($spaceId, $effectiveOn, $currency);
        if (self::fingerprint($spaceId, $effectiveOn, $currency, $precision, $again) !== $fingerprint) {
            throw new DomainException('ledger_report_changed');
        }
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.read');

        ['scopes' => $scopes, 'unavailable' => $unavailable] = self::destinationScopes($spaceId, $currency, $precision, $state);
        return [
            'basis' => 'posted_debit_positive',
            'effectiveOn' => $effectiveOn,
            'cutoff' => $label,
            'currency' => $currency,
            'currencyPrecision' => $precision,
            'fingerprint' => $fingerprint,
            'destination' => ['cutoff' => $label, 'scopes' => $scopes],
            'unavailable' => $unavailable,
            'accounts' => $page['accounts'],
            'nextContinuation' => $page['nextAfterId'] === null ? null
                : self::encode($spaceId, $effectiveOn, $page['nextAfterId'], $fingerprint),
        ];
    }

    /**
     * Comparator scopes and unavailable controls. An unavailable control is
     * omitted and listed, never reported as zero.
     *
     * @param array<string,mixed> $state
     * @return array{scopes:list<array<string,mixed>>,unavailable:list<array{control:string,reason:string}>}
     */
    private static function destinationScopes(int $spaceId, string $currency, ?int $precision, array $state): array {
        $controls = [];
        $unavailable = [];
        foreach (['ledger_debit_total' => 'debit', 'ledger_credit_total' => 'credit'] as $name => $side) {
            $total = $state['compatible'] ? $state[$side] : null;
            if ($total === null) {
                $unavailable[] = ['control' => $name,
                    'reason' => $state['compatible'] ? ($state[$side . 'Reason'] ?? 'unavailable') : 'ledger_currency_mismatch'];
            } else {
                $controls[] = ['name' => $name, 'minor' => $total];
            }
        }
        if ($precision === null) {
            // Unknown precision: no comparable scope exists at all.
            return ['scopes' => [], 'unavailable' => [
                ['control' => 'ledger_debit_total', 'reason' => 'unknown_currency_precision'],
                ['control' => 'ledger_credit_total', 'reason' => 'unknown_currency_precision']]];
        }
        return ['scopes' => [['workspaceId' => (string)$spaceId, 'currency' => $currency,
            'scale' => $precision, 'controls' => $controls]], 'unavailable' => $unavailable];
    }

    /** @param array<string,mixed> $row Aggregate row; no posting means nothing is mixed. */
    private static function compatibleCurrency(array $row, string $currency): bool {
        return $row['min_currency'] === null
            || ($row['min_currency'] === $currency && $row['max_currency'] === $currency);
    }

    /** @param array<string,mixed> $row Aggregate row; PHP_INT_MIN has no exact absolute value. */
    private static function negatable(array $row): bool {
        return (string)$row['min_amount'] !== (string)PHP_INT_MIN;
    }

    /** A SUM with no row is an exact zero; anything non-canonical is not a total. */
    private static function canonicalTotal(mixed $total): ?string {
        $text = $total === null ? '0' : (is_int($total) ? (string)$total : $total);
        return is_string($text) && preg_match(self::CANONICAL, $text) === 1 ? $text : null;
    }

    private function posted(IQueryBuilder $q, int $spaceId, string $effectiveOn): IQueryBuilder {
        return $q->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($effectiveOn)));
    }

    /**
     * Totals and the identity of the relevant posted lines and accounts.
     *
     * @return array{count:string,maxId:string,compatible:bool,debit:?string,credit:?string,
     *     debitReason?:string,creditReason?:string,accounts:string}
     */
    private function state(int $spaceId, string $effectiveOn, string $currency): array {
        $q = $this->db->getQueryBuilder();
        $this->posted($q, $spaceId, $effectiveOn)
            ->selectAlias($q->createFunction('COUNT(p.id)'), 'row_count')
            ->selectAlias($q->createFunction('MAX(p.id)'), 'max_id')
            ->selectAlias($q->createFunction('MIN(p.currency)'), 'min_currency')
            ->selectAlias($q->createFunction('MAX(p.currency)'), 'max_currency')
            ->selectAlias($q->createFunction('MIN(p.amount_minor)'), 'min_amount');
        $row = $this->one($q);
        $compatible = self::compatibleCurrency($row, $currency);
        $state = [
            'count' => (string)$row['row_count'], 'maxId' => (string)($row['max_id'] ?? '0'),
            'compatible' => $compatible, 'debit' => null, 'credit' => null,
        ];
        // PHP_INT_MIN cannot be negated exactly: the credit side is unavailable.
        foreach (['debit' => 'CASE WHEN p.amount_minor > 0 THEN p.amount_minor ELSE 0 END',
            'credit' => 'CASE WHEN p.amount_minor < 0 THEN 0 - p.amount_minor ELSE 0 END'] as $side => $expression) {
            if (!$compatible) {
                continue;
            }
            if ($side === 'credit' && !self::negatable($row)) {
                $state['creditReason'] = 'money_overflow';
                continue;
            }
            // A separate aggregate for each side: neither is derived from the other.
            $q = $this->db->getQueryBuilder();
            $this->posted($q, $spaceId, $effectiveOn)
                ->selectAlias($q->createFunction('SUM(' . $expression . ')'), 'total');
            try {
                $total = $this->one($q)['total'];
            } catch (DomainException $e) {
                $state[$side . 'Reason'] = $e->getMessage();
                continue;
            }
            $text = self::canonicalTotal($total);
            if ($text !== null) {
                $state[$side] = $text;
            } else {
                $state[$side . 'Reason'] = 'money_overflow';
            }
        }
        // Accounts are streamed in identifier order into one digest.
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'name', 'class', 'currency')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        $result = $q->executeQuery();
        $hash = hash_init('sha256');
        while (($account = $result->fetchAssociative()) !== false) {
            hash_update($hash, json_encode([(int)$account['id'], (string)$account['code'],
                (string)$account['name'], (string)$account['class'], (string)$account['currency']],
                JSON_THROW_ON_ERROR) . "\n");
        }
        $result->closeCursor();
        $state['accounts'] = hash_final($hash);
        return $state;
    }

    /**
     * Zero-posting accounts are included; amounts that cannot be proven are null.
     *
     * @return array{accounts:list<array<string,mixed>>,nextAfterId:?int}
     */
    private function accounts(int $spaceId, string $effectiveOn, string $currency, int $afterId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'name', 'class', 'currency')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults(self::PAGE_SIZE + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE_SIZE;
        $rows = array_slice($rows, 0, self::PAGE_SIZE);
        if ($rows === []) {
            return ['accounts' => [], 'nextAfterId' => null];
        }
        $ids = array_map(static fn(array $row): int => (int)$row['id'], $rows);
        $q = $this->db->getQueryBuilder();
        $this->posted($q, $spaceId, $effectiveOn)
            ->select('p.account_id')
            ->selectAlias($q->createFunction('MIN(p.currency)'), 'min_currency')
            ->selectAlias($q->createFunction('MAX(p.currency)'), 'max_currency')
            ->selectAlias($q->createFunction('MIN(p.amount_minor)'), 'min_amount')
            ->selectAlias($q->createFunction('SUM(CASE WHEN p.amount_minor > 0 THEN p.amount_minor ELSE 0 END)'), 'debit')
            ->selectAlias($q->createFunction('SUM(CASE WHEN p.amount_minor < 0 THEN 0 - p.amount_minor ELSE 0 END)'), 'credit')
            ->selectAlias($q->createFunction('SUM(p.amount_minor)'), 'net')
            ->andWhere($q->expr()->in('p.account_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->groupBy('p.account_id');
        $sums = [];
        try {
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $sums[(int)$row['account_id']] = $row;
            }
        } catch (\OCP\DB\Exception $e) {
            if (!str_contains(strtolower($e->getMessage()), 'integer overflow')) {
                throw $e;
            }
            $sums = null;
        }
        $accounts = [];
        foreach ($rows as $account) {
            $id = (int)$account['id'];
            $entry = ['id' => $id, 'code' => (string)$account['code'], 'name' => (string)$account['name'],
                'class' => (string)$account['class'], 'currency' => (string)$account['currency'],
                'debitMinor' => null, 'creditMinor' => null, 'balanceMinor' => null];
            if ($sums === null) {
                $accounts[] = $entry;
                continue;
            }
            $sum = $sums[$id] ?? null;
            if ($sum === null) {
                $entry['debitMinor'] = $entry['creditMinor'] = $entry['balanceMinor'] = '0';
            } elseif ($sum['min_currency'] === $currency && $sum['max_currency'] === $currency
                && (string)$sum['min_amount'] !== (string)PHP_INT_MIN) {
                $debit = (string)$sum['debit'];
                $credit = (string)$sum['credit'];
                $net = (string)$sum['net'];
                if (preg_match(self::CANONICAL, $debit) === 1 && preg_match(self::CANONICAL, $credit) === 1
                    && preg_match('/^(?:0|-?[1-9][0-9]{0,37})$/D', $net) === 1) {
                    $entry['debitMinor'] = $debit;
                    $entry['creditMinor'] = $credit;
                    $entry['balanceMinor'] = $net;
                }
            }
            $accounts[] = $entry;
        }
        return ['accounts' => $accounts, 'nextAfterId' => $more ? $ids[count($ids) - 1] : null];
    }

    /** @return array<string,mixed> */
    private function one(IQueryBuilder $q): array {
        try {
            $row = $q->executeQuery()->fetchAssociative();
        } catch (\OCP\DB\Exception $e) {
            // SQLite SUM uses a signed integer accumulator; never fall back to floats.
            if (str_contains(strtolower($e->getMessage()), 'integer overflow')) {
                throw new DomainException('money_overflow', previous: $e);
            }
            throw $e;
        }
        if ($row === false) {
            throw new \LogicException('missing_ledger_control_aggregate');
        }
        return $row;
    }

    /** @param array<string,mixed> $state */
    private static function fingerprint(int $spaceId, string $effectiveOn, string $currency,
        ?int $precision, array $state): string {
        return hash('sha256', json_encode([
            'version' => 1, 'spaceId' => $spaceId, 'effectiveOn' => $effectiveOn,
            'currency' => $currency, 'scale' => $precision, 'state' => $state,
        ], JSON_THROW_ON_ERROR));
    }

    private static function encode(int $spaceId, string $effectiveOn, int $afterId, string $fingerprint): string {
        $json = json_encode(['v' => 1, 's' => $spaceId, 'd' => $effectiveOn, 'a' => $afterId, 'f' => $fingerprint],
            JSON_THROW_ON_ERROR);
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** @return array{s:int,d:string,a:int,f:string} */
    private static function decode(string $token): array {
        if (!preg_match('/^[A-Za-z0-9_-]{1,512}$/D', $token)) {
            throw new DomainException('invalid_cursor');
        }
        $json = base64_decode(strtr($token, '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);
        if (!is_array($data) || array_keys($data) !== ['v', 's', 'd', 'a', 'f'] || $data['v'] !== 1
            || !is_int($data['s']) || !is_string($data['d']) || !is_int($data['a']) || $data['a'] < 1
            || !is_string($data['f']) || !preg_match('/^[0-9a-f]{64}$/D', $data['f'])) {
            throw new DomainException('invalid_cursor');
        }
        self::cutoffLabel($data['d']);
        return ['s' => $data['s'], 'd' => $data['d'], 'a' => $data['a'], 'f' => $data['f']];
    }
}
