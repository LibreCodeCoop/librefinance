<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Assets;

use DomainException;
use OCA\LibreFinance\Domain\Accounting\AccrualPlan;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\CategoryService;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\JournalClaimService;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Fixed asset register: cost, place, responsible person, useful life and straight-line depreciation.
 *
 * Nothing is posted by itself. The depreciation of the months still missing is shown first and posted only
 * when a manager approves exactly what was shown. A month of an asset, and the end of an asset, exist at
 * most once while they are in force: the database refuses a second one. What was posted is undone by
 * reversal, from the newest month back, and stays in the history.
 */
final class AssetService {
    /** Owner of the journals of the register; they are undone here and not one by one in the ledger. */
    public const OWNER = 'librefinance_assets';
    private const MAX_MINOR = 9000000000000;
    private const MAX_ASSETS = 5000;
    private const MAX_ROWS = 10000;
    private const MAX_LIFE = 1200;

    public function __construct(
        private AccessService $access,
        private LedgerService $ledger,
        private CategoryService $categories,
        private JournalClaimService $claims,
        private FiscalPeriodService $periods,
        private AccountReferenceGuard $accounts,
        private WriteService $write,
        private BusinessClock $clock,
        private IDBConnection $db,
    ) {}

    /** @return array{assets:list<array<string,mixed>>} */
    public function list(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $depreciated = $this->depreciated($spaceId);
        return ['assets' => array_map(fn(array $row): array => $this->present($row, $depreciated[$row['id']] ?? null),
            $this->rows($spaceId))];
    }

    /** @return array<string,mixed> the asset with its history */
    public function show(int $spaceId, int $assetId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        $asset = $this->asset($spaceId, $assetId);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfa_movements')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('asset_id', $q->createNamedParameter($assetId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC');
        return $this->present($asset, $this->depreciated($spaceId, $assetId)[$assetId] ?? null) + [
            'movements' => array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'kind' => (string)$r['kind'],
                'effectiveOn' => (string)$r['effective_on'], 'amountMinor' => (int)$r['amount_minor'],
                'journalId' => self::nullable($r['journal_id']), 'note' => (string)$r['note'],
                'changes' => $r['changes'] === null ? [] : json_decode((string)$r['changes'], true, 8, JSON_THROW_ON_ERROR),
                'undoneOn' => $r['undone_on'] === null ? null : (string)$r['undone_on'],
                'reversalJournalId' => self::nullable($r['reversal_journal_id'])], $q->executeQuery()->fetchAllAssociative())];
    }

    /**
     * Register an asset. With a funding account its cost is posted now; without one the cost, and what was
     * depreciated before, are already in the ledger.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function register(int $spaceId, array $data, string $operationKey): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        if (preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D', $operationKey) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
        $asset = ['name' => self::text($data['name'], 160) ?? throw new DomainException('invalid_name'),
            'reference' => self::text($data['reference'], 64), 'location' => self::text($data['location'], 160),
            'responsible' => self::text($data['responsible'], 160), 'cost_minor' => $data['costMinor'],
            'residual_minor' => $data['residualMinor'], 'life_months' => $data['lifeMonths'],
            'acquired_on' => self::date($data['acquiredOn']), 'in_service_on' => self::date($data['inServiceOn']),
            'opening_minor' => $data['openingMinor'], 'opening_months' => $data['openingMonths'],
            'asset_account_id' => $data['assetAccountId'], 'accumulated_account_id' => $data['accumulatedAccountId'],
            'category_id' => $data['categoryId'],
            'asset_condition' => AssetCustody::choice($data['condition'], AssetCustody::CONDITIONS),
            'situation' => AssetCustody::choice($data['situation'], AssetCustody::SITUATIONS)];
        $rest = $asset['cost_minor'] - $asset['residual_minor'] - $asset['opening_minor'];
        if ($asset['cost_minor'] < 1 || $asset['cost_minor'] > self::MAX_MINOR || $asset['residual_minor'] < 0
            || $asset['opening_minor'] < 0 || $rest < 0 || $asset['life_months'] < 1 || $asset['life_months'] > self::MAX_LIFE
            || $asset['opening_months'] < 0 || $asset['opening_months'] > $asset['life_months']
            || ($asset['opening_minor'] > 0 && $asset['opening_months'] === 0)
            // The last month leaves nothing to depreciate, and nothing left needs no more months.
            || ($asset['opening_months'] === $asset['life_months'] && $rest > 0)
            || $asset['in_service_on'] < $asset['acquired_on']) {
            throw new DomainException('invalid_asset');
        }
        $funding = (int)$data['fundingAccountId'];
        $postOn = $data['postOn'] === '' ? $asset['acquired_on'] : self::date($data['postOn']);
        if ($asset['asset_account_id'] === $asset['accumulated_account_id'] || $funding < 0
            || in_array($funding, [$asset['asset_account_id'], $asset['accumulated_account_id']], true)) {
            throw new DomainException('asset_account_incompatible');
        }
        $hash = hash('sha256', json_encode([$asset, $funding, $postOn], JSON_THROW_ON_ERROR));
        $replay = fn(): ?int => $this->registered($spaceId, $operationKey, $hash);
        return $this->atomic(function () use ($spaceId, $asset, $funding, $postOn, $operationKey, $hash): array {
            foreach (['asset_account_id', 'accumulated_account_id'] as $column) {
                $this->requireAssetAccount($spaceId, $asset[$column]);
            }
            $this->requireCategory($spaceId, $asset['category_id'], 'expense');
            $currency = $this->currency($spaceId);
            $this->requireFreeReference($spaceId, $asset['reference']);
            try {
                $this->write->insert('lfa_assets', $asset + ['reference_key' => AssetCustody::key($asset['reference']),
                    'space_id' => $spaceId, 'currency' => $currency, 'status' => 'active',
                    'revision' => 1, 'operation_key' => $operationKey, 'request_hash' => $hash,
                    'created_by' => $this->access->uid(), 'created_at' => time()]);
            } catch (\OCP\DB\Exception $e) {
                // An equal request that won the race is found by its key afterwards and answered as a retry.
                throw $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION
                    ? new DomainException('asset_reference_in_use', previous: $e) : $e;
            }
            $id = (int)$this->registered($spaceId, $operationKey, $hash);
            $journal = null;
            if ($funding > 0) {
                $legs = [AccrualPlan::leg($asset['asset_account_id'], $asset['cost_minor'])];
                if ($asset['opening_minor'] > 0) {
                    $legs[] = AccrualPlan::leg($asset['accumulated_account_id'], -$asset['opening_minor']);
                }
                if ($asset['cost_minor'] > $asset['opening_minor']) {
                    $legs[] = AccrualPlan::leg($funding, $asset['opening_minor'] - $asset['cost_minor']);
                }
                $journal = $this->post($spaceId, $postOn, 'Bem: ' . $asset['name'], 'asset:' . $id . ':cost', $legs, null, 'asset:' . $id);
            }
            $this->movement($spaceId, $id, 'acquisition', $journal === null ? $asset['acquired_on'] : $postOn,
                $asset['cost_minor'], $journal, null, 'start:' . $id);
            return $this->show($spaceId, $id);
        }, $replay, fn(int $id): array => $this->show($spaceId, $id));
    }

    /**
     * Change the description, condition or situation, or move the asset to another place or person, keeping what
     * it was. Only the physical side changes: nothing is posted. A null condition or situation stays as it is.
     *
     * @return array<string,mixed>
     */
    public function transfer(int $spaceId, int $assetId, int $expectedRevision, string $name, string $reference, string $location,
        string $responsible, string $movedOn, string $note, ?string $condition = null, ?string $situation = null): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.post');
        $new = ['name' => self::text($name, 160) ?? throw new DomainException('invalid_name'), 'reference' => self::text($reference, 64),
            'location' => self::text($location, 160), 'responsible' => self::text($responsible, 160)];
        if ($condition !== null) {
            $new['asset_condition'] = AssetCustody::choice($condition, AssetCustody::CONDITIONS);
        }
        if ($situation !== null) {
            $new['situation'] = AssetCustody::choice($situation, AssetCustody::SITUATIONS);
        }
        self::date($movedOn);
        $note = (string)self::text($note, 400);
        return $this->atomic(function () use ($spaceId, $assetId, $expectedRevision, $new, $movedOn, $note): array {
            $asset = $this->asset($spaceId, $assetId);
            if ($asset['status'] !== 'active') {
                throw new DomainException('asset_not_active');
            }
            $changes = AssetCustody::changes($asset, $new);
            if ($asset['reference'] !== $new['reference']) {
                $this->requireFreeReference($spaceId, $new['reference'], $assetId);
                $new['reference_key'] = AssetCustody::key($new['reference']);
            }
            $this->change($spaceId, $assetId, $expectedRevision, $new);
            if ($changes !== []) {
                $moved = array_intersect(array_column($changes, 'field'), ['location', 'responsible']) !== [];
                $this->movement($spaceId, $assetId, $moved ? 'transfer' : 'update', $movedOn, 0, null, $note, null, $changes);
            }
            return $this->show($spaceId, $assetId);
        });
    }

    /**
     * What is still to be depreciated through a month: one entry per month, category and account.
     *
     * @return array<string,mixed>
     */
    public function preview(int $spaceId, string $through): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $through) !== 1) {
            throw new DomainException('invalid_month');
        }
        if ($through > substr($this->clock->today($spaceId), 0, 7)) {
            throw new DomainException('asset_month_in_future');
        }
        $entries = [];
        $assets = [];
        $total = 0;
        $count = 0;
        $done = $this->depreciated($spaceId);
        foreach ($this->rows($spaceId, 'active') as $asset) {
            $months = $asset['life_months'] - $asset['opening_months'];
            $rest = $asset['cost_minor'] - $asset['residual_minor'] - $asset['opening_minor'];
            $first = DepreciationPlan::month($asset['in_service_on'], $asset['opening_months']);
            $posted = $done[$asset['id']]['count'] ?? 0;
            $last = min($months, DepreciationPlan::between($first, $through) + 1);
            for ($number = $posted + 1; $number <= $last; ++$number) {
                if (++$count > self::MAX_ROWS) {
                    throw new DomainException('asset_scope_too_large');
                }
                $amount = DepreciationPlan::amount($rest, $months, $number);
                $month = DepreciationPlan::month($first, $number - 1);
                $key = $month . ':' . $asset['category_id'] . ':' . $asset['accumulated_account_id'];
                $entries[$key] ??= ['month' => $month, 'postingDate' => DepreciationPlan::lastDay($month),
                    'categoryId' => $asset['category_id'], 'accumulatedAccountId' => $asset['accumulated_account_id'],
                    'amountMinor' => 0, 'assets' => []];
                $entries[$key]['amountMinor'] += $amount;
                $entries[$key]['assets'][] = ['assetId' => $asset['id'], 'name' => $asset['name'], 'amountMinor' => $amount];
                $assets[$asset['id']] = $asset['revision'];
                $total += $amount;
            }
        }
        ksort($entries);
        return ['through' => $through, 'currency' => $this->currency($spaceId), 'totalMinor' => $total,
            'entries' => array_values($entries),
            'previewHash' => hash('sha256', json_encode([$through, $assets, array_values($entries)], JSON_THROW_ON_ERROR))];
    }

    /**
     * Post exactly what the preview showed, or nothing.
     *
     * @return array<string,mixed>
     */
    public function approve(int $spaceId, string $through, string $previewHash): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        return $this->atomic(function () use ($spaceId, $through, $previewHash): array {
            $plan = $this->preview($spaceId, $through);
            if (!hash_equals($plan['previewHash'], $previewHash)) {
                throw new DomainException('asset_preview_changed');
            }
            if ($plan['entries'] === []) {
                throw new DomainException('asset_nothing_to_depreciate');
            }
            $revisions = array_column($this->rows($spaceId, 'active'), 'revision', 'id');
            // A second approval, a transfer or a write-off at the same time waits here and then finds another revision.
            foreach (array_unique(array_column(array_merge(...array_column($plan['entries'], 'assets')), 'assetId')) as $id) {
                $this->change($spaceId, $id, $revisions[$id], []);
            }
            foreach ($plan['entries'] as $entry) {
                $journal = null;
                if ($entry['amountMinor'] > 0) {
                    $account = $this->categories->resolveForPosting($spaceId, $entry['categoryId']);
                    // One of the assets names the entry, so its key is unique for as long as the entry exists.
                    $serial = $this->serial($spaceId, $entry['assets'][0]['assetId']);
                    $reference = 'asset:' . $entry['assets'][0]['assetId'];
                    $journal = $this->post($spaceId, $entry['postingDate'], 'Depreciação ' . $entry['month'],
                        $reference . ':dep:' . $entry['month'] . ':' . $serial,
                        [AccrualPlan::leg($account, $entry['amountMinor']), AccrualPlan::leg($entry['accumulatedAccountId'], -$entry['amountMinor'])],
                        $entry['categoryId'], $reference);
                }
                foreach ($entry['assets'] as $part) {
                    $this->movement($spaceId, $part['assetId'], 'depreciation', $entry['postingDate'], $part['amountMinor'], $journal, null,
                        'dep:' . $part['assetId'] . ':' . $entry['month']);
                }
            }
            return ['through' => $through, 'entries' => count($plan['entries']), 'totalMinor' => $plan['totalMinor']];
        });
    }

    /**
     * Undo the newest month of depreciation of the workspace, all its assets together.
     *
     * @return array<string,mixed>
     */
    public function undoMonth(int $spaceId, string $month): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        return $this->atomic(function () use ($spaceId, $month): array {
            $q = $this->db->getQueryBuilder();
            $q->select($q->createFunction('MAX(effective_on)'))->from('lfa_movements')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('kind', $q->createNamedParameter('depreciation')))
                ->andWhere($q->expr()->isNull('undone_on'));
            $newest = $q->executeQuery()->fetchOne();
            if (!is_string($newest) || substr($newest, 0, 7) !== $month) {
                throw new DomainException('asset_not_newest_month');
            }
            $rows = $this->inForce($spaceId, 'depreciation', $newest);
            $active = array_column($this->rows($spaceId, 'active'), 'revision', 'id');
            foreach ($rows as $row) {
                if (!isset($active[(int)$row['asset_id']])) {
                    throw new DomainException('asset_not_active');
                }
                $this->change($spaceId, (int)$row['asset_id'], $active[(int)$row['asset_id']], []);
            }
            $this->undo($spaceId, $rows);
            return ['month' => $month, 'assets' => count($rows), 'totalMinor' => array_sum(array_map('intval', array_column($rows, 'amount_minor')))];
        });
    }

    /**
     * End an asset: write it off, or sell it. Cost and accumulated depreciation leave the ledger, the money of
     * a sale enters its account, and the difference is a gain or a loss in the category given.
     *
     * @return array<string,mixed>
     */
    public function dispose(int $spaceId, int $assetId, int $expectedRevision, string $kind, string $endedOn, int $proceedsMinor,
        int $proceedsAccountId, int $categoryId, string $note): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        self::date($endedOn);
        $note = self::text($note, 1000);
        if (!in_array($kind, ['write_off', 'sale'], true) || $proceedsMinor < 0 || $proceedsMinor > self::MAX_MINOR
            || ($kind === 'sale') !== ($proceedsMinor > 0) || ($proceedsMinor > 0) !== ($proceedsAccountId > 0)) {
            throw new DomainException('invalid_asset_disposal');
        }
        return $this->atomic(function () use ($spaceId, $assetId, $expectedRevision, $kind, $endedOn, $proceedsMinor, $proceedsAccountId,
            $categoryId, $note): array {
            $asset = $this->asset($spaceId, $assetId);
            if ($asset['status'] !== 'active') {
                throw new DomainException('asset_not_active');
            }
            if ($endedOn < $asset['acquired_on'] || $endedOn > $this->clock->today($spaceId)) {
                throw new DomainException('invalid_asset_disposal');
            }
            $done = $this->depreciated($spaceId, $assetId)[$assetId] ?? ['count' => 0, 'total' => 0];
            $first = DepreciationPlan::month($asset['in_service_on'], $asset['opening_months']);
            // Every whole month before the end is depreciated, and the month of the end is not.
            $due = max(0, min($asset['life_months'] - $asset['opening_months'], DepreciationPlan::between($first, $endedOn)));
            if ($done['count'] !== $due) {
                throw new DomainException($done['count'] < $due ? 'asset_depreciation_pending' : 'asset_depreciation_ahead');
            }
            $this->change($spaceId, $assetId, $expectedRevision, ['status' => $kind === 'sale' ? 'sold' : 'written_off', 'ended_on' => $endedOn]);
            $accumulated = $asset['opening_minor'] + $done['total'];
            $result = $proceedsMinor - ($asset['cost_minor'] - $accumulated);
            $legs = [[$asset['accumulated_account_id'], $accumulated], [$proceedsAccountId, $proceedsMinor], [$asset['asset_account_id'], -$asset['cost_minor']]];
            $category = null;
            if ($result !== 0) {
                if ($categoryId < 1) {
                    throw new DomainException('category_not_found');
                }
                $category = $categoryId;
                $this->requireCategory($spaceId, $category, $result > 0 ? 'income' : 'expense');
                $legs[] = [$this->categories->resolveForPosting($spaceId, $category), -$result];
            }
            $used = array_column(array_filter($legs, static fn(array $leg): bool => $leg[1] !== 0), 0);
            if (count($used) !== count(array_unique($used))) {
                throw new DomainException('asset_account_incompatible');
            }
            $journal = $this->post($spaceId, $endedOn, ($kind === 'sale' ? 'Venda de bem: ' : 'Baixa de bem: ') . $asset['name'],
                'asset:' . $assetId . ':end:' . $expectedRevision,
                array_map(static fn(array $leg): array => AccrualPlan::leg($leg[0], $leg[1]),
                    array_values(array_filter($legs, static fn(array $leg): bool => $leg[1] !== 0))), $category, 'asset:' . $assetId);
            $this->movement($spaceId, $assetId, $kind, $endedOn, $proceedsMinor, $journal, $note, 'end:' . $assetId);
            return $this->show($spaceId, $assetId);
        });
    }

    /** @return array<string,mixed> the asset, in use again */
    public function undoDisposal(int $spaceId, int $assetId, int $expectedRevision): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        return $this->atomic(function () use ($spaceId, $assetId, $expectedRevision): array {
            $asset = $this->asset($spaceId, $assetId);
            if (!in_array($asset['status'], ['sold', 'written_off'], true)) {
                throw new DomainException('asset_not_ended');
            }
            $this->change($spaceId, $assetId, $expectedRevision, ['status' => 'active', 'ended_on' => null]);
            $this->undo($spaceId, $this->inForce($spaceId, $asset['status'] === 'sold' ? 'sale' : 'write_off', null, $assetId));
            return $this->show($spaceId, $assetId);
        });
    }

    /** @return array<string,mixed> an asset registered by mistake, before any depreciation, with its entry reversed */
    public function remove(int $spaceId, int $assetId, int $expectedRevision): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.reverse');
        return $this->atomic(function () use ($spaceId, $assetId, $expectedRevision): array {
            $asset = $this->asset($spaceId, $assetId);
            if ($asset['status'] !== 'active') {
                throw new DomainException('asset_not_active');
            }
            if ($this->depreciated($spaceId, $assetId) !== []) {
                throw new DomainException('asset_has_depreciation');
            }
            $this->change($spaceId, $assetId, $expectedRevision, ['status' => 'removed', 'reference_key' => null]);
            $this->undo($spaceId, $this->inForce($spaceId, 'acquisition', null, $assetId));
            return $this->show($spaceId, $assetId);
        });
    }

    /**
     * The register beside the ledger, by account.
     *
     * @return array{currency:string,accounts:list<array{accountId:int,name:string,registerMinor:int,ledgerMinor:int,differenceMinor:int}>}
     */
    public function reconciliation(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        // One statement for the ledger side, read after the register: a posting between both shows as a
        // difference of that moment, never as a false match.
        $register = [];
        $done = $this->depreciated($spaceId);
        foreach ($this->rows($spaceId) as $asset) {
            foreach (['asset_account_id' => $asset['cost_minor'],
                'accumulated_account_id' => -$asset['opening_minor'] - ($done[$asset['id']]['total'] ?? 0)] as $column => $amount) {
                $register[$asset[$column]] = ($register[$asset[$column]] ?? 0) + ($asset['status'] === 'active' ? $amount : 0);
            }
        }
        $accounts = [];
        foreach (array_chunk(array_keys($register), 500) as $ids) {
            $q = $this->db->getQueryBuilder();
            $q->select('a.id', 'a.name')->selectAlias($q->createFunction('COALESCE(SUM(p.amount_minor), 0)'), 'total')
                ->from('lf_accounts', 'a')
                ->leftJoin('a', 'lf_postings', 'p', 'p.account_id = a.id AND p.space_id = a.space_id')
                ->where($q->expr()->eq('a.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('a.id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
                ->groupBy('a.id', 'a.name');
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $accounts[] = ['accountId' => (int)$row['id'], 'name' => (string)$row['name'],
                    'registerMinor' => $register[(int)$row['id']], 'ledgerMinor' => (int)$row['total'],
                    'differenceMinor' => (int)$row['total'] - $register[(int)$row['id']]];
            }
        }
        usort($accounts, static fn(array $a, array $b): int => $a['accountId'] <=> $b['accountId']);
        return ['currency' => $this->currency($spaceId), 'accounts' => $accounts];
    }

    /** @param array{count:int,total:int,last:string}|null $done */
    private function present(array $asset, ?array $done): array {
        $accumulated = $asset['opening_minor'] + ($done['total'] ?? 0);
        $rest = $asset['cost_minor'] - $asset['residual_minor'] - $asset['opening_minor'];
        $months = $asset['life_months'] - $asset['opening_months'];
        return ['id' => $asset['id'], 'name' => $asset['name'], 'reference' => $asset['reference'], 'location' => $asset['location'],
            'responsible' => $asset['responsible'], 'condition' => $asset['asset_condition'], 'situation' => $asset['situation'],
            'currency' => $asset['currency'], 'costMinor' => $asset['cost_minor'],
            'residualMinor' => $asset['residual_minor'], 'lifeMonths' => $asset['life_months'], 'acquiredOn' => $asset['acquired_on'],
            'inServiceOn' => $asset['in_service_on'], 'openingMinor' => $asset['opening_minor'], 'openingMonths' => $asset['opening_months'],
            'assetAccountId' => $asset['asset_account_id'], 'accumulatedAccountId' => $asset['accumulated_account_id'],
            'categoryId' => $asset['category_id'], 'status' => $asset['status'], 'endedOn' => $asset['ended_on'],
            'revision' => $asset['revision'], 'depreciatedMonths' => $asset['opening_months'] + ($done['count'] ?? 0),
            'depreciatedThrough' => isset($done['last']) ? substr($done['last'], 0, 7) : null,
            'accumulatedMinor' => $accumulated, 'bookMinor' => $asset['cost_minor'] - $accumulated,
            'nextMinor' => $asset['status'] === 'active' ? DepreciationPlan::amount($rest, $months, ($done['count'] ?? 0) + 1) : 0];
    }

    /** @return list<array<string,mixed>> */
    private function rows(int $spaceId, ?string $status = null): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfa_assets')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($status === null ? $q->expr()->neq('status', $q->createNamedParameter('removed'))
                : $q->expr()->eq('status', $q->createNamedParameter($status)))
            ->orderBy('id', 'ASC')->setMaxResults(self::MAX_ASSETS + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        if (count($rows) > self::MAX_ASSETS) {
            throw new DomainException('asset_scope_too_large');
        }
        return array_map(self::typed(...), $rows);
    }

    /** @return array<string,mixed> */
    private function asset(int $spaceId, int $assetId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfa_assets')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($assetId, IQueryBuilder::PARAM_INT)));
        return self::typed($q->executeQuery()->fetchAssociative() ?: throw new DomainException('asset_not_found'));
    }

    /** @return array<string,mixed> */
    private static function typed(array $row): array {
        foreach (['id', 'cost_minor', 'residual_minor', 'life_months', 'opening_minor', 'opening_months', 'asset_account_id',
            'accumulated_account_id', 'category_id', 'revision'] as $column) {
            $row[$column] = (int)$row[$column];
        }
        return $row;
    }

    /** @return array<int,array{count:int,total:int,last:string}> depreciation in force, by asset */
    private function depreciated(int $spaceId, ?int $assetId = null): array {
        $q = $this->db->getQueryBuilder();
        $q->select('asset_id')->selectAlias($q->func()->count('*'), 'months')
            ->selectAlias($q->createFunction('SUM(amount_minor)'), 'total')->selectAlias($q->createFunction('MAX(effective_on)'), 'last')
            ->from('lfa_movements')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter('depreciation')))
            ->andWhere($q->expr()->isNull('undone_on'))->groupBy('asset_id');
        if ($assetId !== null) {
            $q->andWhere($q->expr()->eq('asset_id', $q->createNamedParameter($assetId, IQueryBuilder::PARAM_INT)));
        }
        $done = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $done[(int)$row['asset_id']] = ['count' => (int)$row['months'], 'total' => (int)$row['total'], 'last' => (string)$row['last']];
        }
        return $done;
    }

    /** @return list<array<string,mixed>> movements of one kind that were not undone */
    private function inForce(int $spaceId, string $kind, ?string $on, ?int $assetId = null): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'asset_id', 'amount_minor', 'journal_id')->from('lfa_movements')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)))->andWhere($q->expr()->isNull('undone_on'));
        if ($on !== null) {
            $q->andWhere($q->expr()->eq('effective_on', $q->createNamedParameter($on)));
        }
        if ($assetId !== null) {
            $q->andWhere($q->expr()->eq('asset_id', $q->createNamedParameter($assetId, IQueryBuilder::PARAM_INT)));
        }
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @param list<array<string,mixed>> $movements */
    private function undo(int $spaceId, array $movements): void {
        $reversals = [];
        $today = $this->clock->today($spaceId);
        foreach ($movements as $row) {
            $journal = self::nullable($row['journal_id']);
            if ($journal !== null) {
                $reversals[$journal] ??= (int)$this->ledger->reverse($spaceId, $journal, [self::OWNER])['id'];
            }
            $q = $this->db->getQueryBuilder();
            $q->update('lfa_movements')->set('active_key', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->set('undone_on', $q->createNamedParameter($today))->set('undone_by', $q->createNamedParameter($this->access->uid()))
                ->set('reversal_journal_id', $journal === null ? $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
                    : $q->createNamedParameter($reversals[$journal], IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id', $q->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNull('undone_on'));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('concurrent_change');
            }
        }
    }

    /** @param list<array{field:string,from:?string,to:?string}> $changes */
    private function movement(int $spaceId, int $assetId, string $kind, string $on, int $amountMinor, ?int $journalId, ?string $note,
        ?string $activeKey, array $changes = []): void {
        try {
            $this->write->insert('lfa_movements', ['space_id' => $spaceId, 'asset_id' => $assetId, 'kind' => $kind, 'effective_on' => $on,
                'amount_minor' => $amountMinor, 'journal_id' => $journalId, 'note' => $note, 'active_key' => $activeKey,
                'changes' => $changes === [] ? null : json_encode($changes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_by' => $this->access->uid(), 'created_at' => time()]);
        } catch (\OCP\DB\Exception $e) {
            throw $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION
                ? new DomainException('concurrent_change', previous: $e) : $e;
        }
    }

    /** @param array<string,?string> $values */
    private function change(int $spaceId, int $assetId, int $expectedRevision, array $values): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfa_assets')->set('revision', $q->createNamedParameter($expectedRevision + 1, IQueryBuilder::PARAM_INT));
        foreach ($values as $column => $value) {
            $q->set($column, $q->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR));
        }
        $q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($assetId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('revision', $q->createNamedParameter($expectedRevision, IQueryBuilder::PARAM_INT)));
        try {
            $changed = $q->executeStatement();
        } catch (\OCP\DB\Exception $e) {
            throw $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION
                ? new DomainException('asset_reference_in_use', previous: $e) : $e;
        }
        if ($changed !== 1) {
            throw new DomainException('concurrent_change');
        }
    }

    /** @param list<array<string,mixed>> $legs */
    private function post(int $spaceId, string $date, string $memo, string $key, array $legs, ?int $categoryId, string $reference): int {
        $this->periods->assertPostingAllowed($spaceId, $date);
        $journal = $this->ledger->postJournal($spaceId, $date, mb_substr($memo, 0, 255), $key, $legs, $categoryId);
        if (($journal['replayed'] ?? false) === true) {
            throw new DomainException('idempotency_conflict');
        }
        $this->claims->claim($spaceId, (int)$journal['id'], self::OWNER, $reference);
        return (int)$journal['id'];
    }

    /** How many movements an asset ever had: makes the key of a new entry differ from one that was undone. */
    private function serial(int $spaceId, int $assetId): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->count('*'))->from('lfa_movements')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('asset_id', $q->createNamedParameter($assetId, IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    }

    private function registered(int $spaceId, string $operationKey, string $hash): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'request_hash')->from('lfa_assets')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('operation_key', $q->createNamedParameter($operationKey)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            return null;
        }
        return hash_equals((string)$row['request_hash'], $hash) ? (int)$row['id'] : throw new DomainException('idempotency_conflict');
    }

    /** A tag names one asset of the workspace. The database refuses the second of two requests at the same time. */
    private function requireFreeReference(int $spaceId, ?string $reference, int $assetId = 0): void {
        $key = AssetCustody::key($reference);
        if ($key === null) {
            return;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lfa_assets')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('reference_key', $q->createNamedParameter($key)))
            ->andWhere($q->expr()->neq('id', $q->createNamedParameter($assetId, IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() !== false) {
            throw new DomainException('asset_reference_in_use');
        }
    }

    private function requireAssetAccount(int $spaceId, int $accountId): void {
        $this->accounts->reserve($spaceId, $accountId);
        $q = $this->db->getQueryBuilder();
        $q->select('class', 'kind', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false || $row['class'] !== 'asset' || $row['kind'] !== 'leaf' || (bool)$row['is_bank']) {
            throw new DomainException('asset_account_incompatible');
        }
    }

    /** The category must post to a result account: depreciation, gains and losses belong to the income statement. */
    private function requireCategory(int $spaceId, int $categoryId, string $kind): void {
        $accountId = $this->categories->resolveForPosting($spaceId, $categoryId);
        $q = $this->db->getQueryBuilder();
        $q->select('c.kind', 'a.class')->from('lf_categories', 'c')
            ->innerJoin('c', 'lf_accounts', 'a', 'a.space_id = c.space_id AND a.id = ' . $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('c.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('c.id', $q->createNamedParameter($categoryId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false || $row['kind'] !== $kind || $row['class'] !== ($kind === 'income' ? 'revenue' : 'expense')) {
            throw new DomainException('asset_category_incompatible');
        }
    }

    private function currency(int $spaceId): string {
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return (string)($q->executeQuery()->fetchOne() ?: throw new DomainException('space_not_found'));
    }

    /**
     * One transaction, repeated while the database only asks to try again.
     *
     * @template T of array
     * @param \Closure():T $work
     * @param null|\Closure():?int $replay the asset an earlier equal request created
     * @param null|\Closure(int):T $present
     * @return T
     */
    private function atomic(\Closure $work, ?\Closure $replay = null, ?\Closure $present = null): array {
        for ($attempt = 0; ; ++$attempt) {
            $recorded = $replay === null ? null : $replay();
            if ($recorded !== null && $present !== null) {
                return $present($recorded);
            }
            $this->db->beginTransaction();
            try {
                $result = $work();
                $this->db->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                $busy = AccountReferenceGuard::isRetryableLockFailure($e)
                    || ($e instanceof DomainException && FiscalPeriodService::isRetryableBusy($e));
                if ($busy && $attempt < 19) {
                    usleep(30000);
                    continue;
                }
                $recorded = $replay === null ? null : $replay();
                if ($recorded !== null && $present !== null) {
                    return $present($recorded);
                }
                throw $busy && !($e instanceof DomainException) ? new DomainException('account_reference_busy', previous: $e) : $e;
            }
        }
    }

    private static function nullable(mixed $id): ?int {
        return $id === null ? null : (int)$id;
    }

    private static function text(string $value, int $max): ?string {
        $value = trim($value);
        if (mb_strlen($value) > $max || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value) === 1) {
            throw new DomainException('invalid_text');
        }
        return $value === '' ? null : $value;
    }

    private static function date(string $value): string {
        $date = str_contains($value, "\0") ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
        return $value;
    }
}
