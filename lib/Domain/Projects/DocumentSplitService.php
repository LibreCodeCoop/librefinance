<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Projects;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\DimensionService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * Division of an issued document among the values of a dimension, such as projects.
 *
 * It is a management classification: the ledger does not change and the division can be corrected at any
 * time. Drafts are not divided because their total can still change.
 */
final class DocumentSplitService {
    private const MODULE = 'librefinance_invoicing';
    private const MAX_PARTS = 50;

    public function __construct(
        private FinanceApi $finance,
        private DimensionService $dimensions,
        private WriteService $write,
        private IDBConnection $db,
        private IUserSession $session,
    ) {}

    /** @return array<string,mixed> */
    public function show(int $spaceId, int $invoiceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $invoice = $this->invoice($spaceId, $invoiceId);
        $q = $this->db->getQueryBuilder();
        $q->select('s.definition_id', 's.value_id', 's.amount_minor', 'v.label')->from('lfi_dim_splits', 's')
            ->leftJoin('s', 'lf_dim_values', 'v', 'v.id = s.value_id AND v.space_id = s.space_id')
            ->where($q->expr()->eq('s.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('s.invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('s.definition_id', 'ASC')->addOrderBy('s.id', 'ASC');
        return ['invoiceId' => $invoiceId, 'version' => (int)$invoice['version'], 'totalMinor' => (int)$invoice['total_minor'],
            'currency' => (string)$invoice['currency'], 'parts' => array_map(static fn(array $r): array => [
                'definitionId' => (int)$r['definition_id'], 'valueId' => (int)$r['value_id'],
                'label' => (string)$r['label'], 'amountMinor' => (int)$r['amount_minor']],
                $q->executeQuery()->fetchAllAssociative())];
    }

    /**
     * Divide a document in one dimension, replacing what was there; no parts leaves it unassigned.
     *
     * @param list<array<string,mixed>> $parts
     * @return array<string,mixed>
     */
    public function replace(int $spaceId, int $invoiceId, int $definitionId, array $parts, int $expectedVersion): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        if (count($parts) > self::MAX_PARTS) {
            throw new DomainException('document_split_invalid');
        }
        $this->db->beginTransaction();
        try {
            $invoice = $this->invoice($spaceId, $invoiceId);
            if (!in_array($invoice['status'], ['issued', 'partially_paid', 'paid'], true)) {
                throw new DomainException('invoice_not_issued');
            }
            $amounts = [];
            foreach ($parts as $part) {
                $valueId = is_array($part) ? ($part['valueId'] ?? null) : null;
                $amount = is_array($part) ? ($part['amountMinor'] ?? null) : null;
                if (!is_int($valueId) || !is_int($amount) || $amount < 1 || $amount > (int)$invoice['total_minor']
                    || isset($amounts[$valueId])) {
                    throw new DomainException('document_split_invalid');
                }
                $amounts[$valueId] = $amount;
            }
            if ($amounts !== [] && array_sum($amounts) !== (int)$invoice['total_minor']) {
                throw new DomainException('document_split_unbalanced');
            }
            foreach (array_keys($amounts) as $valueId) {
                $value = $this->dimensions->resolveForAllocation($spaceId, $definitionId, $valueId, (string)$invoice['issue_on']);
                // A value and one above it would count the same amount twice in a tree.
                if (array_intersect($value['ancestorIds'], array_keys($amounts)) !== []) {
                    throw new DomainException('document_split_invalid');
                }
            }
            $u = $this->db->getQueryBuilder();
            $u->update('lfi_invoices')->set('version', $u->createNamedParameter($expectedVersion + 1, IQueryBuilder::PARAM_INT))
                ->where($u->expr()->eq('space_id', $u->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($u->expr()->eq('id', $u->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($u->expr()->eq('version', $u->createNamedParameter($expectedVersion, IQueryBuilder::PARAM_INT)));
            if ($u->executeStatement() !== 1) {
                throw new DomainException('invoice_concurrent_change');
            }
            $d = $this->db->getQueryBuilder();
            $d->delete('lfi_dim_splits')
                ->where($d->expr()->eq('space_id', $d->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($d->expr()->eq('invoice_id', $d->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($d->expr()->eq('definition_id', $d->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            foreach ($amounts as $valueId => $amount) {
                $this->write->insert('lfi_dim_splits', ['space_id' => $spaceId, 'invoice_id' => $invoiceId,
                    'definition_id' => $definitionId, 'value_id' => $valueId, 'amount_minor' => $amount]);
            }
            $this->write->insert('lfi_audit', ['space_id' => $spaceId, 'invoice_id' => $invoiceId, 'action' => 'invoice.split_changed',
                'actor_uid' => $this->session->getUser()?->getUID() ?? throw new DomainException('authentication_required'),
                'occurred_at' => time()]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->show($spaceId, $invoiceId);
    }

    /** @return array<string,mixed> */
    private function invoice(int $spaceId, int $invoiceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('status', 'issue_on', 'total_minor', 'currency', 'version')->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: throw new DomainException('invoice_not_found');
    }
}
