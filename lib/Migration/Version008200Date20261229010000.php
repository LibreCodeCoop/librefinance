<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Receivables and payables created from a sale or purchase were named in English
 * ("Invoice 10", "Bill 10"). Renames only the ones that still have that exact text.
 */
final class Version008200Date20261229010000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $after = 0;
        do {
            $q = $this->db->getQueryBuilder();
            $q->select('o.id', 'o.description', 'i.number', 'i.kind')->from('lfob_obligations', 'o')
                ->innerJoin('o', 'lf_invoice_obligation_links', 'l', 'l.obligation_id = o.id AND l.space_id = o.space_id')
                ->innerJoin('l', 'lfi_invoices', 'i', 'i.id = l.invoice_id AND i.space_id = l.space_id')
                ->where($q->expr()->gt('o.id', $q->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
                ->orderBy('o.id', 'ASC')->setMaxResults(500);
            $rows = $q->executeQuery()->fetchAllAssociative();
            foreach ($rows as $row) {
                $after = (int)$row['id'];
                $sale = $row['kind'] === 'invoice';
                if ((string)$row['description'] !== ($sale ? 'Invoice ' : 'Bill ') . $row['number']) {
                    continue;
                }
                $u = $this->db->getQueryBuilder();
                $u->update('lfob_obligations')
                    ->set('description', $u->createNamedParameter(($sale ? 'Venda ' : 'Compra ') . $row['number']))
                    ->where($u->expr()->eq('id', $u->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
            }
        } while (count($rows) === 500);
    }
}
