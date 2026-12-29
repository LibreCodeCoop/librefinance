<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\BusinessClock;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Read-only management ageing of payables or receivables as of a cutoff.
 *
 * Outstanding = original amount minus only the settlements whose paid_on is on
 * or before the cutoff. The current paid_minor is used solely to PROVE that the
 * settlement history is complete; it is never used as a historical balance.
 * An imported document has no settlements: its dated source payments
 * (lfi_hist_payments) are its history, under the very same completeness proof.
 * A cancellation is dated only by its native audit event (exactly one
 * 'obligation.cancelled' row, no payment history): its UTC day on or before
 * the cutoff is a verified_cancelled zero; a later day means the title was
 * still open at the cutoff. Imported or occurrence cancellations without that
 * evidence, and titles whose settlement history does not add up, are reported
 * as evidence_unavailable, never as a verified zero balance. There is no
 * conversion, collection, reminder or posting.
 */
final class AgeingReportService {
    private const OBLIGATIONS_MODULE = 'librefinance_obligations';
    private const REPORTS_MODULE = 'librefinance_reports';
    private const PAGE_SIZE = 50;
    private const EXPORT_PAGE_SIZE = 250;
    private const CHUNK = 500;
    private const MAX_SCAN = 20000;

    /** Inclusive day boundaries of days past due; null means unbounded. */
    private const BUCKETS = [
        ['key' => 'not_due', 'fromDays' => null, 'toDays' => 0],
        ['key' => 'days_1_30', 'fromDays' => 1, 'toDays' => 30],
        ['key' => 'days_31_60', 'fromDays' => 31, 'toDays' => 60],
        ['key' => 'days_61_90', 'fromDays' => 61, 'toDays' => 90],
        ['key' => 'over_90', 'fromDays' => 91, 'toDays' => null],
    ];

    public function __construct(private FinanceApi $finance, private IDBConnection $db,
        private LedgerQueryBudget $budget, private BusinessClock $clock) {}

    /** @return array<string,mixed> */
    public function summary(int $spaceId, string $asOf, string $direction, int $partyId = 0,
        string $currency = ''): array {
        $scope = $this->scope($spaceId, $asOf, $direction, $partyId, $currency, false);
        return $this->budget->run($spaceId, fn(): array => $this->readSummary($scope));
    }

    /** @return array<string,mixed> */
    public function detail(int $spaceId, string $asOf, string $direction, int $partyId = 0,
        string $currency = '', int $afterId = 0, int $limit = self::PAGE_SIZE, bool $export = false,
        bool $openOnly = false): array {
        $scope = $this->scope($spaceId, $asOf, $direction, $partyId, $currency, $export);
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $max = $export ? self::EXPORT_PAGE_SIZE : self::PAGE_SIZE;
        if ($limit < 1 || $limit > $max) {
            throw new DomainException('invalid_limit');
        }
        return $this->budget->run($spaceId, fn(): array => $openOnly
            ? $this->readOpenDetail($scope, $afterId, $limit) : $this->readDetail($scope, $afterId, $limit));
    }

    /**
     * Read-only per-currency outstanding for migration controls, built on the
     * very same classification and settlement-through-cutoff logic as the
     * ageing totals. Each obligation is classified once; unverified ones are
     * never folded into a total. Diagnostics ids are the lowest identifiers.
     *
     * @return array<string,array{outstanding:string,verified:int,verifiedCancelled:int,
     *     unverified:array<string,int>,unverifiedIds:list<int>}> Keyed by currency, sorted.
     */
    public function controlScan(int $spaceId, string $cutoff, string $direction, int $idLimit = 20): array {
        $scope = $this->scope($spaceId, $cutoff, $direction, 0, '', false);
        return $this->budget->run($spaceId, function () use ($scope, $idLimit): array {
            $currencies = [];
            $afterId = 0;
            $scanned = 0;
            do {
                $rows = $this->obligations($scope, $afterId, self::CHUNK)->executeQuery()->fetchAllAssociative();
                $scanned += count($rows);
                if ($scanned > self::MAX_SCAN) {
                    throw new DomainException('ageing_scope_too_large');
                }
                // classify() omits verified-effective cancellations; their
                // currency still has a verifiable zero outstanding, so the
                // scope must be present (every row yields an item or is
                // such a verified omission).
                foreach ($rows as $row) {
                    $currencies[(string)$row['currency']] ??= self::controlAccumulator();
                }
                foreach ($this->classify($scope, $rows) as $item) {
                    $cur = $item['currency'];
                    $currencies[$cur] ??= self::controlAccumulator();
                    if ($item['state'] === 'evidence_unavailable') {
                        $reason = (string)$item['unavailableReason'];
                        $currencies[$cur]['unverified'][$reason] = ($currencies[$cur]['unverified'][$reason] ?? 0) + 1;
                        if (count($currencies[$cur]['unverifiedIds']) < $idLimit) {
                            $currencies[$cur]['unverifiedIds'][] = (int)$item['id'];
                        }
                    } else {
                        $currencies[$cur]['verified']++;
                        if ($item['state'] === 'verified_cancelled') {
                            $currencies[$cur]['verifiedCancelled']++;
                        }
                        $currencies[$cur]['outstanding'] = self::add(
                            $currencies[$cur]['outstanding'], (int)$item['outstandingMinor']);
                    }
                }
                if ($rows !== []) {
                    $afterId = (int)end($rows)['id'];
                }
            } while (count($rows) === self::CHUNK);
            ksort($currencies);
            foreach ($currencies as &$entry) {
                ksort($entry['unverified']);
            }
            unset($entry);
            return $currencies;
        });
    }

    /**
     * Single definition of the per-currency control accumulator.
     *
     * @return array{outstanding:string,verified:int,verifiedCancelled:int,
     *     unverified:array<string,int>,unverifiedIds:list<int>}
     */
    private static function controlAccumulator(): array {
        return ['outstanding' => '0', 'verified' => 0, 'verifiedCancelled' => 0,
            'unverified' => [], 'unverifiedIds' => []];
    }

    /**
     * One scope/cutoff builder shared by totals, detail and export.
     *
     * @return array{spaceId:int,asOf:string,direction:string,partyId:int,currency:string}
     */
    private function scope(int $spaceId, string $asOf, string $direction, int $partyId,
        string $currency, bool $export): array {
        $this->finance->requireModuleCapability($spaceId, self::OBLIGATIONS_MODULE, 'obligations.read');
        if ($export) {
            $this->finance->requireModuleCapability($spaceId, self::REPORTS_MODULE, 'reports.export');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $asOf);
        if ($parsed === false || $parsed->format('Y-m-d') !== $asOf) {
            throw new DomainException('invalid_date');
        }
        if (!in_array($direction, ['payable', 'receivable'], true)) {
            throw new DomainException('invalid_kind');
        }
        if ($currency !== '' && !preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new DomainException('invalid_currency');
        }
        if ($partyId < 0) {
            throw new DomainException('contact_not_found');
        }
        if ($partyId > 0) {
            // Party scope: the party must belong to THIS workspace.
            $this->finance->requireModuleCapability($spaceId, self::OBLIGATIONS_MODULE, 'contacts.read');
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lf_contacts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($partyId, IQueryBuilder::PARAM_INT)));
            if ($q->executeQuery()->fetchOne() === false) {
                throw new DomainException('contact_not_found');
            }
        }
        return ['spaceId' => $spaceId, 'asOf' => $asOf, 'direction' => $direction,
            'partyId' => $partyId, 'currency' => $currency];
    }

    /** @param array<string,mixed> $scope */
    private function obligations(array $scope, int $afterId, int $limit): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'reference', 'description', 'contact_id', 'amount_minor', 'paid_minor',
            'currency', 'issued_on', 'due_on', 'status')
            ->from('lfob_obligations')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($scope['spaceId'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter($scope['direction'])))
            // Only obligations effective (issued) by the cutoff.
            ->andWhere($q->expr()->lte('issued_on', $q->createNamedParameter($scope['asOf'])))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults($limit);
        if ($scope['partyId'] > 0) {
            $q->andWhere($q->expr()->eq('contact_id',
                $q->createNamedParameter($scope['partyId'], IQueryBuilder::PARAM_INT)));
        }
        if ($scope['currency'] !== '') {
            $q->andWhere($q->expr()->eq('currency', $q->createNamedParameter($scope['currency'])));
        }
        return $q;
    }

    /**
     * @param array<string,mixed> $scope
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function classify(array $scope, array $rows): array {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $sums = $this->settled($scope['spaceId'], $ids, $scope['asOf']);
        $links = $this->links($scope['spaceId'], $ids);
        $imported = $this->importedPayments($scope['spaceId'], array_values($links), $scope['asOf']);
        $current = $this->currentPaid($scope['spaceId'], $ids);
        $verifiedCancelled = $this->verifiedCancelledInvoices($scope['spaceId'], array_values($links));
        $cutoffEnd = (new \DateTimeImmutable($scope['asOf'], new \DateTimeZone('UTC')))
            ->modify('+1 day')->getTimestamp() - 1;
        $cancelledIds = [];
        foreach ($rows as $row) {
            if ($row['status'] === 'cancelled') {
                $cancelledIds[] = (int)$row['id'];
            }
        }
        $cancellations = $cancelledIds === [] ? [] : $this->cancellations($scope['spaceId'], $cancelledIds);
        $out = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $amount = (int)$row['amount_minor'];
            $source = $imported[$links[$id] ?? 0] ?? ['all' => 0, 'upTo' => 0];
            $totalSettled = ($sums[$id]['all'] ?? 0) + $source['all'];
            $settledByCutoff = ($sums[$id]['upTo'] ?? 0) + $source['upTo'];
            $evidence = 'verified';
            $reason = null;
            $cancelledByCutoff = false;
            // The immutable settlement rows must add up to the stored paid
            // amount, both as first read and when re-read after the sums;
            // otherwise some payment has no dated evidence or changed meanwhile.
            // A commercially cancelled document (issue #374) is verified by
            // three independent facts: the obligation is cancelled and unpaid
            // with no settlement, its linked document is cancelled, and that
            // cancellation has its audit row. Such an obligation is not a
            // receivable/payable and is excluded rather than reported.
            // The exclusion applies only from the audited cancellation date: for
            // an earlier cutoff the title was still outstanding, so it is kept
            // and classified by its settlement evidence.
            $cancelledAt = isset($links[$id]) ? ($verifiedCancelled[$links[$id]] ?? null) : null;
            $effective = $cancelledAt !== null && $cancelledAt <= $cutoffEnd;
            $cleanCancelled = $totalSettled === 0 && (int)$row['paid_minor'] === 0
                && ($current[$id] ?? null) === 0;
            if ($row['status'] === 'cancelled' && $cancelledAt !== null && $cleanCancelled) {
                if ($effective) {
                    continue;
                }
            } elseif ($row['status'] === 'cancelled') {
                // A native cancellation is evidenced only by exactly one
                // recorded audit event on an obligation with no payment history.
                $events = $cancellations[$id] ?? [];
                if ($events === []) {
                    $evidence = 'evidence_unavailable';
                    $reason = 'cancelled_without_effective_date';
                } elseif (!$cleanCancelled) {
                    $evidence = 'evidence_unavailable';
                    $reason = 'settlement_history_incomplete';
                } elseif (count($events) !== 1) {
                    $evidence = 'evidence_unavailable';
                    $reason = 'cancelled_without_verified_evidence';
                } else {
                    $cancelledByCutoff = $this->clock->dateOf($events[0], $scope['spaceId']) <= $scope['asOf'];
                }
            } elseif ($totalSettled !== (int)$row['paid_minor'] || $totalSettled > $amount
                || ($current[$id] ?? null) !== $totalSettled) {
                $evidence = 'evidence_unavailable';
                $reason = 'settlement_history_incomplete';
            }
            if ($evidence !== 'verified') {
                $outstanding = null;
            } elseif ($cancelledByCutoff) {
                $outstanding = 0;
            } else {
                $outstanding = $amount - $settledByCutoff;
            }
            $days = null;
            $bucket = null;
            if ($outstanding !== null && $outstanding > 0) {
                $due = new \DateTimeImmutable((string)$row['due_on'], new \DateTimeZone('UTC'));
                $cut = new \DateTimeImmutable($scope['asOf'], new \DateTimeZone('UTC'));
                $days = (int)$due->diff($cut)->format('%r%a');
                $bucket = self::bucketFor($days);
            }
            if ($evidence !== 'verified') {
                $state = 'evidence_unavailable';
            } elseif ($cancelledByCutoff) {
                $state = 'verified_cancelled';
            } else {
                $state = $outstanding === 0 ? 'verified_zero' : 'outstanding';
            }
            $out[] = [
                'id' => $id, 'reference' => (string)$row['reference'],
                'description' => (string)$row['description'],
                'partyId' => $row['contact_id'] === null ? null : (int)$row['contact_id'],
                'linkedInvoiceId' => $links[$id] ?? null,
                'currency' => (string)$row['currency'],
                'issuedOn' => (string)$row['issued_on'], 'dueOn' => (string)$row['due_on'],
                'amountMinor' => $amount,
                'settledByCutoffMinor' => $evidence === 'verified' ? $settledByCutoff : null,
                'outstandingMinor' => $outstanding,
                'daysPastDue' => $days, 'bucket' => $bucket,
                'state' => $state, 'unavailableReason' => $reason,
            ];
        }
        return $out;
    }

    public static function bucketFor(int $daysPastDue): string {
        foreach (self::BUCKETS as $bucket) {
            if (($bucket['fromDays'] === null || $daysPastDue >= $bucket['fromDays'])
                && ($bucket['toDays'] === null || $daysPastDue <= $bucket['toDays'])) {
                return $bucket['key'];
            }
        }
        throw new \LogicException('unreachable_bucket');
    }

    /**
     * Both sums are computed by one statement over the same settlement rows,
     * so the all-time and cutoff totals can never come from mixed states.
     *
     * @param list<int> $ids
     * @return array<int,array{all:int,upTo:int}>
     */
    private function settled(int $spaceId, array $ids, string $through): array {
        $q = $this->db->getQueryBuilder();
        $cutoff = $q->createNamedParameter($through);
        $q->select('obligation_id')
            ->selectAlias($q->createFunction('SUM(amount_minor)'), 'all_minor')
            ->selectAlias($q->createFunction('SUM(CASE WHEN paid_on <= ' . $cutoff
                . ' THEN amount_minor ELSE 0 END)'), 'up_to_minor')
            ->from('lfob_settlements')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('obligation_id',
                $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->groupBy('obligation_id');
        $sums = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $sums[(int)$row['obligation_id']] = ['all' => (int)$row['all_minor'], 'upTo' => (int)$row['up_to_minor']];
        }
        return $sums;
    }

    /**
     * Dated source payments of imported documents, summed like settled().
     * An imported payment always has the direction of its document.
     *
     * @param list<int> $invoiceIds
     * @return array<int,array{all:int,upTo:int}> by document identifier
     */
    private function importedPayments(int $spaceId, array $invoiceIds, string $through): array {
        if ($invoiceIds === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $cutoff = $q->createNamedParameter($through);
        $q->select('invoice_id')
            ->selectAlias($q->createFunction('SUM(amount_minor)'), 'all_minor')
            ->selectAlias($q->createFunction('SUM(CASE WHEN booking_date <= ' . $cutoff
                . ' THEN amount_minor ELSE 0 END)'), 'up_to_minor')
            ->from('lfi_hist_payments')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('invoice_id',
                $q->createNamedParameter($invoiceIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->groupBy('invoice_id');
        $sums = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $sums[(int)$row['invoice_id']] = ['all' => (int)$row['all_minor'], 'upTo' => (int)$row['up_to_minor']];
        }
        return $sums;
    }

    /**
     * Current stored paid amounts, re-read after the settlement sums so a
     * settlement committed in between is detected.
     *
     * @param list<int> $ids
     * @return array<int,int>
     */
    private function currentPaid(int $spaceId, array $ids): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'paid_minor')->from('lfob_obligations')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        $paid = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $paid[(int)$row['id']] = (int)$row['paid_minor'];
        }
        return $paid;
    }

    /**
     * Recorded native cancellation events (audit rows written by
     * ObligationService::cancel in the cancelling transaction), by obligation.
     *
     * @param list<int> $ids
     * @return array<int,list<int>> occurred_at epoch seconds, ascending
     */
    private function cancellations(int $spaceId, array $ids): array {
        $q = $this->db->getQueryBuilder();
        $q->select('obligation_id', 'occurred_at')->from('lfob_audit')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('action', $q->createNamedParameter('obligation.cancelled')))
            ->andWhere($q->expr()->in('obligation_id',
                $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('occurred_at', 'ASC')->addOrderBy('id', 'ASC');
        $events = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $events[(int)$row['obligation_id']][] = (int)$row['occurred_at'];
        }
        return $events;
    }

    /**
     * An invoice-linked obligation is counted once: the report reads the
     * obligation rows only and merely annotates the (unique) link.
     *
     * @param list<int> $ids
     * @return array<int,int>
     */
    private function links(int $spaceId, array $ids): array {
        $q = $this->db->getQueryBuilder();
        $q->select('obligation_id', 'invoice_id')->from('lf_invoice_obligation_links')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('obligation_id',
                $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        $links = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $link) {
            $links[(int)$link['obligation_id']] = (int)$link['invoice_id'];
        }
        return $links;
    }

    /**
     * Documents whose status is cancelled AND that carry an invoice.cancelled
     * audit row. Returns the earliest cancellation timestamp per document id.
     *
     * @param list<int> $invoiceIds
     * @return array<int,int>
     */
    private function verifiedCancelledInvoices(int $spaceId, array $invoiceIds): array {
        if ($invoiceIds === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('i.id')->from('lfi_invoices', 'i')
            ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('i.id', $q->createNamedParameter($invoiceIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->eq('i.status', $q->createNamedParameter('cancelled')));
        $cancelled = array_map('intval', $q->executeQuery()->fetchFirstColumn());
        if ($cancelled === []) {
            return [];
        }
        $a = $this->db->getQueryBuilder();
        $a->select('invoice_id', 'occurred_at')->from('lfi_audit')
            ->where($a->expr()->eq('space_id', $a->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($a->expr()->in('invoice_id', $a->createNamedParameter($cancelled, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($a->expr()->eq('action', $a->createNamedParameter('invoice.cancelled')));
        $verified = [];
        foreach ($a->executeQuery()->fetchAllAssociative() as $audit) {
            $invoiceId = (int)$audit['invoice_id'];
            $at = (int)$audit['occurred_at'];
            if (!isset($verified[$invoiceId]) || $at < $verified[$invoiceId]) {
                $verified[$invoiceId] = $at;
            }
        }
        return $verified;
    }

    /**
     * @param array<string,mixed> $scope
     * @return array<string,mixed>
     */
    private function readSummary(array $scope): array {
        $currencies = [];
        $afterId = 0;
        $scanned = 0;
        do {
            $rows = $this->obligations($scope, $afterId, self::CHUNK)->executeQuery()->fetchAllAssociative();
            $scanned += count($rows);
            if ($scanned > self::MAX_SCAN) {
                throw new DomainException('ageing_scope_too_large');
            }
            foreach ($this->classify($scope, $rows) as $item) {
                $cur = $item['currency'];
                $currencies[$cur] ??= self::emptyCurrency($cur);
                $entry = &$currencies[$cur];
                $entry['obligationCount']++;
                if ($item['state'] === 'evidence_unavailable') {
                    $entry['evidenceUnavailable']['count']++;
                    $entry['evidenceUnavailable']['originalAmountMinor'] = self::add(
                        $entry['evidenceUnavailable']['originalAmountMinor'], $item['amountMinor']);
                } elseif ($item['state'] === 'verified_cancelled') {
                    $entry['verifiedCancelledCount']++;
                } elseif ($item['state'] === 'verified_zero') {
                    $entry['verifiedZeroCount']++;
                } else {
                    foreach ($entry['buckets'] as &$bucket) {
                        if ($bucket['key'] === $item['bucket']) {
                            $bucket['count']++;
                            $bucket['outstandingMinor'] = self::add($bucket['outstandingMinor'], $item['outstandingMinor']);
                        }
                    }
                    unset($bucket);
                    $entry['outstandingMinor'] = self::add($entry['outstandingMinor'], $item['outstandingMinor']);
                }
                unset($entry);
            }
            if ($rows !== []) {
                $afterId = (int)end($rows)['id'];
            }
        } while (count($rows) === self::CHUNK);
        ksort($currencies);
        return [
            'asOf' => $scope['asOf'], 'direction' => $scope['direction'],
            'partyId' => $scope['partyId'] > 0 ? $scope['partyId'] : null,
            'currencyFilter' => $scope['currency'] !== '' ? $scope['currency'] : null,
            'basis' => 'original_amount_less_settlements_paid_on_or_before_cutoff',
            'bucketBoundaries' => self::BUCKETS,
            'currencies' => array_values($currencies),
        ];
    }

    /** @return array<string,mixed> */
    private static function emptyCurrency(string $currency): array {
        return [
            'currency' => $currency, 'obligationCount' => 0, 'outstandingMinor' => '0',
            'verifiedZeroCount' => 0, 'verifiedCancelledCount' => 0,
            'evidenceUnavailable' => ['count' => 0, 'originalAmountMinor' => '0'],
            'buckets' => array_map(static fn(array $b): array => [
                'key' => $b['key'], 'fromDays' => $b['fromDays'], 'toDays' => $b['toDays'],
                'count' => 0, 'outstandingMinor' => '0'], self::BUCKETS),
        ];
    }

    /** Exact integer addition; overflow is an error, never a float. */
    private static function add(string $total, int $amount): string {
        // Row amounts are capped by the obligation limit and the scan is
        // bounded, so the native integer cannot overflow here.
        return (string)((int)$total + $amount);
    }

    /**
     * @param array<string,mixed> $scope
     * @return array<string,mixed>
     */
    private function readDetail(array $scope, int $afterId, int $limit): array {
        $this->requireCursor($scope, $afterId);
        $rows = $this->obligations($scope, $afterId, $limit + 1)->executeQuery()->fetchAllAssociative();
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return self::detailPage($scope, $this->classify($scope, $rows), $hasMore ? (int)end($rows)['id'] : null);
    }

    /**
     * Only the titles that still matter at the cutoff: with an outstanding balance, or with a
     * balance that cannot be proven (never hidden). Settled and cancelled titles are skipped.
     *
     * @param array<string,mixed> $scope
     * @return array<string,mixed>
     */
    private function readOpenDetail(array $scope, int $afterId, int $limit): array {
        $this->requireCursor($scope, $afterId);
        $items = [];
        $scanned = 0;
        do {
            $rows = $this->obligations($scope, $afterId, self::CHUNK)->executeQuery()->fetchAllAssociative();
            $scanned += count($rows);
            if ($scanned > self::MAX_SCAN) {
                throw new DomainException('ageing_scope_too_large');
            }
            foreach ($this->classify($scope, $rows) as $item) {
                if (!in_array($item['state'], ['outstanding', 'evidence_unavailable'], true)) {
                    continue;
                }
                if (count($items) === $limit) {
                    return self::detailPage($scope, $items, (int)end($items)['id']);
                }
                $items[] = $item;
            }
            if ($rows !== []) {
                $afterId = (int)end($rows)['id'];
            }
        } while (count($rows) === self::CHUNK);
        return self::detailPage($scope, $items, null);
    }

    /** @param array<string,mixed> $scope */
    private function requireCursor(array $scope, int $afterId): void {
        if ($afterId > 0) {
            $probe = $this->obligations($scope, $afterId - 1, 1)->executeQuery()->fetchAssociative();
            if ($probe === false || (int)$probe['id'] !== $afterId) {
                // The cursor must be a row of exactly this scope and cutoff.
                throw new DomainException('invalid_cursor');
            }
        }
    }

    /**
     * @param array<string,mixed> $scope
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    private static function detailPage(array $scope, array $items, ?int $nextAfterId): array {
        return [
            'asOf' => $scope['asOf'], 'direction' => $scope['direction'],
            'partyId' => $scope['partyId'] > 0 ? $scope['partyId'] : null,
            'currencyFilter' => $scope['currency'] !== '' ? $scope['currency'] : null,
            'items' => $items,
            'nextAfterId' => $nextAfterId,
        ];
    }
}
