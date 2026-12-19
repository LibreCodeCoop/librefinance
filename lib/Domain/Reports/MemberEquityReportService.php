<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Semantics (integralization, retention and refund signs; competence taken only
 * from explicit evidence; a production source takes priority over an annual
 * supplement of the same member and month without double counting) follow the
 * CapitalSocial and FrraAnnual reports of LibreCodeCoop/akaunting-reports
 * (AGPL-3.0-or-later, revision c4d68aeb657e81e55df52deddc16be8a0a30b55d).
 * This is an independent implementation over the LibreFinance ledger.
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\EvidenceService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Read-only member capital and reserve report from EXPLICIT attribution rows
 * (lf_member_equity). Rows classified `retained_pending` (module journals,
 * FinanceApi::postModuleJournals) are attributions of capital still to be
 * regularized: they are neither counted nor reported as unattributed. Nothing is inferred from a description, a payment date or
 * a ledger category (intentional difference from the Akaunting references, which
 * classify by description regular expressions, category and item-name prefixes).
 *
 * Amounts are the credit-positive effect on member equity: the negated signed
 * (debit-positive) posting of an equity account, in exact minor units. A capital
 * integralization or a reserve retention is therefore positive and a refund is
 * negative. Equity postings without attribution, and attributions whose posting,
 * account, contact, currency or evidence cannot be verified, are listed as
 * unresolved and never counted, guessed or shown as zero. Reports never write; only
 * attribute() records one explicit attribution row, without touching the ledger.
 */
final class MemberEquityReportService {
    private const MODULE = 'librefinance_reports';
    private const PAGE_SIZE = 50;
    private const EXPORT_PAGE_SIZE = 250;
    private const MAX_ROWS = 20000;
    private const UNRESOLVED_LIMIT = 100;
    private const CLASSES = ['capital', 'reserve'];
    private const ORIGINS = ['production', 'annual'];

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private LedgerQueryBudget $budget, private EvidenceService $evidence,
        private AccessService $access) {}

    /**
     * Record ONE explicit attribution of an existing posted equity posting to a member,
     * competence month and classification, backed by an active evidence reference of the
     * same workspace. Nothing is inferred; the ledger and existing rows are never changed.
     *
     * @return array<string,mixed>
     */
    public function attribute(int $spaceId, int $postingId, int $contactId, int $year, int $month,
        string $classification, string $origin, string $evidenceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.manage');
        self::validate($year, $contactId);
        if ($postingId < 1 || $contactId < 1 || $month < 1 || $month > 12
            || !in_array($classification, self::CLASSES, true) || !in_array($origin, self::ORIGINS, true)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$/D', $evidenceId)) {
            throw new DomainException('invalid_filter');
        }
        $this->requireContact($spaceId, $contactId);
        $currency = $this->finance->currency($spaceId, self::MODULE);
        $q = $this->db->getQueryBuilder();
        $q->select('p.currency')->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.id', $q->createNamedParameter($postingId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->andWhere($q->expr()->eq('a.class', $q->createNamedParameter('equity')));
        $postingCurrency = $q->executeQuery()->fetchOne();
        if ($postingCurrency === false) {
            throw new DomainException('posting_not_found');
        }
        if ((string)$postingCurrency !== $currency) {
            throw new DomainException('ledger_currency_mismatch');
        }
        $uid = $this->access->uid();
        $this->db->beginTransaction();
        try {
            // First statement of the transaction: a same-value update takes the evidence row
            // lock, so a concurrent revoke either committed first (seen below) or waits for
            // this commit. The capability is checked again once any wait is over.
            $lock = $this->db->getQueryBuilder();
            $lock->update('lf_evidence')
                ->set('state', $lock->createNamedParameter('active'))
                ->where($lock->expr()->eq('space_id', $lock->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($lock->expr()->eq('evidence_id', $lock->createNamedParameter($evidenceId)))
                ->andWhere($lock->expr()->eq('state', $lock->createNamedParameter('active')));
            $lock->executeStatement();
            $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.manage');
            if (!isset($this->evidence->activeEvidenceIds($spaceId, [$evidenceId])[$evidenceId])) {
                throw new DomainException('evidence_not_found');
            }
            $dup = $this->db->getQueryBuilder();
            $dup->select('id')->from('lf_member_equity')
                ->where($dup->expr()->eq('space_id', $dup->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($dup->expr()->eq('posting_id', $dup->createNamedParameter($postingId, IQueryBuilder::PARAM_INT)));
            if ($dup->executeQuery()->fetchOne() !== false) {
                throw new DomainException('attribution_exists');
            }
            $i = $this->db->getQueryBuilder();
            $i->insert('lf_member_equity')->values([
                'space_id' => $i->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'posting_id' => $i->createNamedParameter($postingId, IQueryBuilder::PARAM_INT),
                'contact_id' => $i->createNamedParameter($contactId, IQueryBuilder::PARAM_INT),
                'competence_year' => $i->createNamedParameter($year, IQueryBuilder::PARAM_INT),
                'competence_month' => $i->createNamedParameter($month, IQueryBuilder::PARAM_INT),
                'classification' => $i->createNamedParameter($classification),
                'origin' => $i->createNamedParameter($origin),
                'evidence_id' => $i->createNamedParameter($evidenceId),
                'created_by' => $i->createNamedParameter($uid),
                'created_at' => $i->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            // Two concurrent requests can pass the duplicate check; the unique key decides.
            if ($e instanceof \OCP\DB\Exception
                && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('attribution_exists', previous: $e);
            }
            throw $e;
        }
        return ['postingId' => $postingId, 'contactId' => $contactId, 'year' => $year, 'month' => $month,
            'classification' => $classification, 'origin' => $origin, 'evidenceId' => $evidenceId];
    }

    /** @return array<string,mixed> */
    public function summary(int $spaceId, int $year, int $contactId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.read');
        self::validate($year, $contactId);
        $result = $this->budget->run($spaceId, function () use ($spaceId, $year, $contactId): array {
            $currency = $this->finance->currency($spaceId, self::MODULE);
            $this->requireContact($spaceId, $contactId);
            $rows = $this->attributions($spaceId, $year, $contactId, $currency);
            $aggregate = self::aggregate($rows);
            [$unresolvedPostings, $unresolvedCount] = $this->unattributed($spaceId, $year, $currency);
            // Attributions and unattributed postings are read separately (SQLite has no report
            // transaction): a concurrent attribution must not make a posting vanish from both.
            if ($rows !== $this->attributions($spaceId, $year, $contactId, $currency)
                || [$unresolvedPostings, $unresolvedCount] !== $this->unattributed($spaceId, $year, $currency)) {
                throw new DomainException('ledger_report_changed');
            }
            $unavailable = [];
            foreach (array_values(array_unique(array_map(
                static fn(array $u): string => (string)$u['reason'], $aggregate['unresolved']))) as $reason) {
                $unavailable[] = ['control' => 'attribution', 'reason' => $reason];
            }
            if ($unresolvedCount > 0) {
                $unavailable[] = ['control' => 'equity_postings', 'reason' => 'unattributed'];
            }
            return [
                'basis' => 'explicit_member_attribution',
                'year' => $year,
                'contactId' => $contactId > 0 ? $contactId : null,
                'currency' => $currency,
                'currencyPrecision' => CurrencyMetadata::readMetadata($currency)['currencyPrecision'],
                'members' => $aggregate['members'],
                'months' => $aggregate['months'],
                'capitalMinor' => (string)$aggregate['capital'],
                'reserveMinor' => (string)$aggregate['reserve'],
                'supersededAnnualCount' => $aggregate['supersededAnnualCount'],
                'overlapDifferenceMinor' => (string)$aggregate['overlapDifference'],
                'unresolvedCount' => count($aggregate['unresolved']) + $unresolvedCount,
                'unresolved' => array_slice(array_merge($aggregate['unresolved'], $unresolvedPostings),
                    0, self::UNRESOLVED_LIMIT),
                'unavailable' => $unavailable,
            ];
        });
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'reports.read');
        return $result;
    }

    /**
     * Permission-checked drill-down to the source postings and evidence, one keyset page.
     *
     * @return array<string,mixed>
     */
    public function postings(int $spaceId, int $year, int $contactId = 0, int $month = 0,
        string $classification = '', int $afterId = 0, int $limit = self::PAGE_SIZE, bool $export = false,
        string $snapshot = ''): array {
        $capability = $export ? 'reports.export' : 'reports.read';
        $this->finance->requireModuleCapability($spaceId, self::MODULE, $capability);
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'ledger.read');
        self::validate($year, $contactId);
        $max = $export ? self::EXPORT_PAGE_SIZE : self::PAGE_SIZE;
        if ($month < 0 || $month > 12 || ($classification !== '' && !in_array($classification, self::CLASSES, true))
            || $afterId < 0 || $limit < 1 || $limit > $max
            || ($snapshot !== '' && !preg_match('/^[0-9a-f]{64}$/D', $snapshot))
            || ($afterId > 0 && $snapshot === '')) {
            throw new DomainException('invalid_filter');
        }
        $result = $this->budget->run($spaceId, function () use ($spaceId, $year, $contactId, $month,
            $classification, $afterId, $limit, $snapshot): array {
            $currency = $this->finance->currency($spaceId, self::MODULE);
            $this->requireContact($spaceId, $contactId);
            $rows = self::aggregate($this->attributions($spaceId, $year, $contactId, $currency))['rows'];
            // The fingerprint covers every attribution, its evidence state and its counted flag, so
            // a continuation can never mix precedence decisions of two different states.
            $fingerprint = hash('sha256', json_encode([1, $spaceId, $year, $contactId, $currency, $rows],
                JSON_THROW_ON_ERROR));
            if ($snapshot !== '' && !hash_equals($fingerprint, $snapshot)) {
                throw new DomainException('ledger_report_changed');
            }
            $items = [];
            $next = null;
            foreach ($rows as $row) {
                if ($row['attributionId'] <= $afterId || ($month > 0 && $row['month'] !== $month)
                    || ($classification !== '' && $row['classification'] !== $classification)) {
                    continue;
                }
                if (count($items) === $limit) {
                    $next = $items[$limit - 1]['attributionId'];
                    break;
                }
                $items[] = $row;
            }
            return [
                'basis' => 'explicit_member_attribution',
                'year' => $year,
                'currency' => $currency,
                'currencyPrecision' => CurrencyMetadata::readMetadata($currency)['currencyPrecision'],
                'snapshot' => $fingerprint,
                'items' => $items,
                'nextAfterId' => $next,
            ];
        });
        $this->finance->requireModuleCapability($spaceId, self::MODULE, $capability);
        return $result;
    }

    /**
     * Pure, cent-exact aggregation. Each input row is an explicit attribution with
     * keys attributionId, postingId, journalId, date, memo, contactId, contactName,
     * month, classification, origin, evidenceId, equityMinor (?int) and problem (?string).
     * A row with a problem (or an invalid month, classification or origin) is unresolved.
     *
     * @param list<array<string,mixed>> $input
     * @return array<string,mixed>
     */
    public static function aggregate(array $input): array {
        $rows = [];
        $unresolved = [];
        $groups = [];
        foreach (array_values($input) as $i => $row) {
            $problem = $row['problem'] ?? null;
            if ($problem === null && (!in_array($row['classification'], self::CLASSES, true)
                || !in_array($row['origin'], self::ORIGINS, true)
                || $row['month'] < 1 || $row['month'] > 12 || $row['equityMinor'] === null)) {
                $problem = 'invalid_attribution';
            }
            $rows[$i] = $row + ['counted' => false];
            $rows[$i]['problem'] = $problem;
            if ($problem !== null) {
                $unresolved[] = [
                    'postingId' => (int)$row['postingId'], 'journalId' => (int)($row['journalId'] ?? 0),
                    'date' => (string)($row['date'] ?? ''), 'memo' => (string)($row['memo'] ?? ''),
                    'amountMinor' => $row['equityMinor'] === null ? null : (string)$row['equityMinor'],
                    'reason' => $problem, 'attributionId' => (int)$row['attributionId'],
                    'contactId' => (int)$row['contactId'],
                ];
                continue;
            }
            $groups[$row['contactId'] . ':' . $row['month'] . ':' . $row['classification']][$row['origin']][] = $i;
        }

        $members = [];
        $capital = 0;
        $reserve = 0;
        $superseded = 0;
        $overlap = 0;
        $monthly = [];
        for ($m = 1; $m <= 12; ++$m) {
            $monthly[$m] = ['capital' => 0, 'reserve' => 0];
        }
        foreach ($groups as $group) {
            $production = $group['production'] ?? [];
            $annual = $group['annual'] ?? [];
            $selected = $production !== [] ? $production : $annual;
            if ($production !== [] && $annual !== []) {
                // The annual supplement never adds to a month that production already covers.
                $superseded += count($annual);
                $diff = self::sub(self::sum($rows, $annual), self::sum($rows, $production));
                $overlap = self::add($overlap, abs($diff));
            }
            $value = self::sum($rows, $selected);
            foreach ($selected as $i) {
                $rows[$i]['counted'] = true;
            }
            $first = $rows[$selected[0]];
            $id = (int)$first['contactId'];
            $month = (int)$first['month'];
            $members[$id] ??= ['contactId' => $id, 'name' => (string)$first['contactName'],
                'capital' => 0, 'reserve' => 0, 'months' => []];
            if (!isset($members[$id]['months'][$month])) {
                $members[$id]['months'][$month] = ['capital' => 0, 'reserve' => 0];
            }
            $class = (string)$first['classification'];
            $members[$id][$class] = self::add($members[$id][$class], $value);
            $members[$id]['months'][$month][$class] = self::add($members[$id]['months'][$month][$class], $value);
            $monthly[$month][$class] = self::add($monthly[$month][$class], $value);
            if ($class === 'capital') {
                $capital = self::add($capital, $value);
            } else {
                $reserve = self::add($reserve, $value);
            }
        }

        $memberList = [];
        foreach ($members as $member) {
            $months = [];
            for ($m = 1; $m <= 12; ++$m) {
                $cell = $member['months'][$m] ?? ['capital' => 0, 'reserve' => 0];
                $months[] = ['month' => $m, 'capitalMinor' => (string)$cell['capital'],
                    'reserveMinor' => (string)$cell['reserve']];
            }
            $memberList[] = ['contactId' => $member['contactId'], 'name' => $member['name'],
                'capitalMinor' => (string)$member['capital'], 'reserveMinor' => (string)$member['reserve'],
                'months' => $months];
        }
        usort($memberList, static fn(array $a, array $b): int =>
            [strtolower($a['name']), $a['contactId']] <=> [strtolower($b['name']), $b['contactId']]);
        $monthList = [];
        foreach ($monthly as $m => $cell) {
            $monthList[] = ['month' => $m, 'capitalMinor' => (string)$cell['capital'],
                'reserveMinor' => (string)$cell['reserve']];
        }
        $outRows = [];
        foreach ($rows as $row) {
            $outRows[] = [
                'attributionId' => (int)$row['attributionId'], 'postingId' => (int)$row['postingId'],
                'journalId' => (int)($row['journalId'] ?? 0), 'date' => (string)($row['date'] ?? ''),
                'memo' => (string)($row['memo'] ?? ''), 'contactId' => (int)$row['contactId'],
                'contactName' => (string)$row['contactName'], 'year' => (int)($row['year'] ?? 0),
                'month' => (int)$row['month'], 'classification' => (string)$row['classification'],
                'origin' => (string)$row['origin'], 'evidenceId' => (string)$row['evidenceId'],
                'equityMinor' => $row['equityMinor'] === null ? null : (string)$row['equityMinor'],
                'counted' => $row['counted'], 'problem' => $row['problem'],
            ];
        }
        return ['members' => $memberList, 'months' => $monthList, 'capital' => $capital, 'reserve' => $reserve,
            'supersededAnnualCount' => $superseded, 'overlapDifference' => $overlap,
            'unresolved' => $unresolved, 'rows' => $outRows];
    }

    /** @return list<array<string,mixed>> */
    private function attributions(int $spaceId, int $year, int $contactId, string $currency): array {
        $q = $this->db->getQueryBuilder();
        $q->select('m.id', 'm.posting_id', 'm.evidence_id', 'm.contact_id', 'm.competence_year',
                'm.competence_month', 'm.classification', 'm.origin', 'p.journal_id', 'p.amount_minor',
                'p.currency', 'j.effective_on', 'j.memo')
            ->selectAlias('a.class', 'account_class')
            ->selectAlias('c.name', 'contact_name')
            ->from('lf_member_equity', 'm')
            ->leftJoin('m', 'lf_postings', 'p', 'p.id = m.posting_id AND p.space_id = m.space_id')
            ->leftJoin('p', 'lf_journals', 'j', "j.id = p.journal_id AND j.space_id = p.space_id AND j.status = 'posted'")
            ->leftJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->leftJoin('m', 'lf_contacts', 'c', 'c.id = m.contact_id AND c.space_id = m.space_id')
            ->where($q->expr()->eq('m.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('m.competence_year', $q->createNamedParameter($year, IQueryBuilder::PARAM_INT)))
            // A module journal's member attribution (retained_pending: capital retained from production, still
            // to be regularized) is neither capital nor reserve: it is not counted, and its posting is attributed.
            ->andWhere($q->expr()->neq('m.classification',
                $q->createNamedParameter(\OCA\LibreFinance\Domain\Accounting\ModuleJournalRequest::CLASSIFICATION)))
            ->orderBy('m.id', 'ASC')
            ->setMaxResults(self::MAX_ROWS + 1);
        if ($contactId > 0) {
            $q->andWhere($q->expr()->eq('m.contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        }
        $raw = $q->executeQuery()->fetchAllAssociative();
        if (count($raw) > self::MAX_ROWS) {
            throw new DomainException('report_scope_too_large');
        }
        $evidenceIds = array_map(static fn(array $r): string => (string)$r['evidence_id'], $raw);
        $active = $this->evidence->activeEvidenceIds($spaceId, $evidenceIds);
        // An imported member capital position is its own evidence ("import:hmcp:..."), available while it exists.
        if (array_filter($evidenceIds, static fn(string $id): bool
            => str_starts_with($id, MemberCapitalPositionService::EVIDENCE_PREFIX)) !== []) {
            $active += \OCP\Server::get(MemberCapitalPositionService::class)->availableImportEvidence($spaceId,
                $evidenceIds);
        }
        $rows = [];
        foreach ($raw as $r) {
            $amount = null;
            $problem = null;
            if ($r['amount_minor'] === null || $r['effective_on'] === null) {
                $problem = 'posting_unavailable';
            } elseif ($r['account_class'] !== 'equity') {
                $problem = 'not_equity_account';
            } elseif ((string)$r['currency'] !== $currency) {
                $problem = 'currency_mismatch';
            } elseif ($r['contact_name'] === null) {
                $problem = 'contact_unavailable';
            } elseif (!isset($active[(string)$r['evidence_id']])) {
                $problem = 'evidence_unavailable';
            }
            if ($r['amount_minor'] !== null) {
                $signed = self::integer($r['amount_minor']);
                if ($signed === PHP_INT_MIN) {
                    throw new DomainException('money_overflow');
                }
                // Credit-positive effect on equity; unavailable stays null, never zero.
                $amount = -$signed;
            }
            $rows[] = [
                'attributionId' => (int)$r['id'], 'postingId' => (int)$r['posting_id'],
                'journalId' => (int)($r['journal_id'] ?? 0), 'date' => (string)($r['effective_on'] ?? ''),
                'memo' => (string)($r['memo'] ?? ''), 'contactId' => (int)$r['contact_id'],
                'contactName' => (string)($r['contact_name'] ?? ''), 'year' => (int)$r['competence_year'],
                'month' => (int)$r['competence_month'], 'classification' => (string)$r['classification'],
                'origin' => (string)$r['origin'], 'evidenceId' => (string)$r['evidence_id'],
                'equityMinor' => $amount, 'problem' => $problem,
            ];
        }
        return $rows;
    }

    /**
     * Posted equity postings of the year (by effective date) without any attribution.
     *
     * @return array{0:list<array<string,mixed>>,1:int}
     */
    private function unattributed(int $spaceId, int $year, string $currency): array {
        $base = function (IQueryBuilder $q) use ($spaceId, $year): IQueryBuilder {
            return $q->from('lf_postings', 'p')
                ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
                ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
                ->leftJoin('p', 'lf_member_equity', 'm', 'm.posting_id = p.id AND m.space_id = p.space_id')
                ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('a.class', $q->createNamedParameter('equity')))
                ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
                ->andWhere($q->expr()->isNull('m.id'))
                ->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter(sprintf('%04d-01-01', $year))))
                ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter(sprintf('%04d-12-31', $year))));
        };
        $count = $this->db->getQueryBuilder();
        $count->selectAlias($count->createFunction('COUNT(p.id)'), 'n');
        $total = (int)$base($count)->executeQuery()->fetchOne();
        $q = $this->db->getQueryBuilder();
        $q->select('p.id', 'p.journal_id', 'p.amount_minor', 'p.currency', 'j.effective_on', 'j.memo');
        $raw = $base($q)->orderBy('p.id', 'ASC')->setMaxResults(self::UNRESOLVED_LIMIT)->executeQuery()->fetchAllAssociative();
        $items = [];
        foreach ($raw as $r) {
            $signed = self::integer($r['amount_minor']);
            if ($signed === PHP_INT_MIN) {
                throw new DomainException('money_overflow');
            }
            $items[] = [
                'postingId' => (int)$r['id'], 'journalId' => (int)$r['journal_id'],
                'date' => (string)$r['effective_on'], 'memo' => (string)$r['memo'],
                'amountMinor' => (string)(-$signed),
                'reason' => (string)$r['currency'] === $currency ? 'unattributed' : 'currency_mismatch',
                'attributionId' => null, 'contactId' => null,
            ];
        }
        return [$items, $total];
    }

    private function requireContact(int $spaceId, int $contactId): void {
        if ($contactId === 0) {
            return;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException('contact_not_found');
        }
    }

    private static function validate(int $year, int $contactId): void {
        if ($year < 2000 || $year > 2100) {
            throw new DomainException('invalid_year');
        }
        if ($contactId < 0) {
            throw new DomainException('invalid_filter');
        }
    }

    /** @param array<int,array<string,mixed>> $rows @param list<int> $indexes */
    private static function sum(array $rows, array $indexes): int {
        $total = 0;
        foreach ($indexes as $i) {
            $total = self::add($total, (int)$rows[$i]['equityMinor']);
        }
        return $total;
    }

    private static function integer(mixed $value): int {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || !preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value)
            || filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw new DomainException('money_overflow');
        }
        return (int)$value;
    }

    private static function add(int $left, int $right): int {
        if (($right > 0 && $left > PHP_INT_MAX - $right) || ($right < 0 && $left < PHP_INT_MIN - $right)) {
            throw new DomainException('money_overflow');
        }
        return $left + $right;
    }

    private static function sub(int $left, int $right): int {
        if ($right === PHP_INT_MIN) {
            throw new DomainException('money_overflow');
        }
        return self::add($left, -$right);
    }
}
