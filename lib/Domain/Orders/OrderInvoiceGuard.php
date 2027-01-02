<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Orders;

use DomainException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The last check of an invoice that came from an order: a draft can be edited, so issuing it looks again. Called by
 * InvoiceService inside the transaction that issues, after it has checked access.
 */
final class OrderInvoiceGuard {
    public function __construct(private IDBConnection $db) {}

    public function assertWithinOrder(int $spaceId, int $invoiceId): void {
        $q = $this->query('lfi_order_events', 'e', $spaceId);
        $q->select('e.id', 'e.excess_reason')->andWhere($q->expr()->eq('e.invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $event = $q->executeQuery()->fetchAssociative();
        if ($event === false || $event['excess_reason'] !== null) {
            return;
        }
        $q = $this->query('lfi_order_parts', 'p', $spaceId);
        $q->select('l.description', 'p.quantity')
            ->innerJoin('p', 'lfi_order_lines', 'l', $q->expr()->andX($q->expr()->eq('l.id', 'p.line_id'), $q->expr()->eq('l.space_id', 'p.space_id')))
            ->andWhere($q->expr()->eq('p.event_id', $q->createNamedParameter((int)$event['id'], IQueryBuilder::PARAM_INT)));
        $taken = self::sum($q);
        $q = $this->query('lfi_invoice_lines', 'i', $spaceId);
        $q->select('i.description', 'i.quantity')->andWhere($q->expr()->eq('i.invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        if (OrderQuantities::grew($taken, self::sum($q))) {
            throw new DomainException('order_quantity_exceeded');
        }
    }

    private function query(string $table, string $alias, int $spaceId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->from($table, $alias)->where($q->expr()->eq($alias . '.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q;
    }

    /** @return array<string,int> */
    private static function sum(IQueryBuilder $q): array {
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $out[(string)$row['description']] = ($out[(string)$row['description']] ?? 0) + (int)$row['quantity'];
        }
        return $out;
    }
}
