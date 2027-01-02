<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use OCP\DB\QueryBuilder\IParameter;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The sale or purchase a journal pays, or whose payment it reverses. The payment
 * journal keeps no category or contact of its own: both belong to the document,
 * and reading them from there keeps them right when the document is reclassified.
 */
final class DocumentJournals {
    private const CHUNK = 500;
    private const REVERSALS = 'lfi_allocation_reversals';
    /**
     * Where a journal meets the document it pays. A reversed payment leaves lfi_allocations, so both of its
     * journals come from the history. A row there with reversal journal 0 was only unlinked: the money moved
     * for something else and no longer belongs to that document. The refund of a credit note belongs to the
     * document it credits.
     */
    private const LINKS = [['lfi_allocations', 'journal_id'], [self::REVERSALS, 'journal_id'],
        [self::REVERSALS, 'reversal_journal_id'], ['lfi_credit_uses', 'journal_id'],
        ['lfi_credit_uses', 'reversal_journal_id']];

    /**
     * A journal shared by several documents answers only what all of them agree on.
     *
     * @param list<int> $journalIds
     * @return array<int,array{invoiceId:?int,categoryId:?int,contactName:?string}>
     */
    public static function of(IDBConnection $db, int $spaceId, array $journalIds): array {
        $found = [];
        foreach (array_chunk(array_values(array_unique($journalIds)), self::CHUNK) as $ids) {
            foreach (self::LINKS as [$table, $column]) {
                $q = $db->getQueryBuilder();
                $q->selectAlias('al.' . $column, 'ref')->selectAlias('i.id', 'invoice_id')
                    ->addSelect('i.category_id', 'c.name')
                    ->from($table, 'al')
                    ->innerJoin('al', 'lfi_invoices', 'i', 'i.id = al.invoice_id AND i.space_id = al.space_id')
                    ->leftJoin('i', 'lf_contacts', 'c', 'c.id = i.contact_id AND c.space_id = i.space_id')
                    ->where($q->expr()->eq('al.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->in('al.' . $column, $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
                if ($table === self::REVERSALS) {
                    $q->andWhere($q->expr()->gt('al.reversal_journal_id', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
                }
                foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                    $document = [
                        'invoiceId' => (int)$row['invoice_id'],
                        'categoryId' => $row['category_id'] === null ? null : (int)$row['category_id'],
                        'contactName' => $row['name'] === null ? null : (string)$row['name'],
                    ];
                    $ref = (int)$row['ref'];
                    foreach ($document as $field => $value) {
                        if (isset($found[$ref]) && $found[$ref][$field] !== $value) {
                            $document[$field] = null;
                        }
                    }
                    $found[$ref] = $document;
                }
            }
        }
        return $found;
    }

    /** SQL for the journals that pay, or reverse a payment of, a document of these categories. */
    public static function inCategories(IDBConnection $db, IQueryBuilder $outer, int $spaceId, string|IParameter $categories): array {
        $sql = [];
        foreach (self::LINKS as [$table, $column]) {
            $sub = $db->getQueryBuilder();
            $sub->select('dj.' . $column)->from($table, 'dj')
                ->innerJoin('dj', 'lfi_invoices', 'di', 'di.id = dj.invoice_id AND di.space_id = dj.space_id')
                ->where($sub->expr()->eq('dj.space_id', $outer->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($sub->expr()->isNotNull('dj.' . $column))
                ->andWhere($sub->expr()->in('di.category_id', $categories));
            if ($table === self::REVERSALS) {
                $sub->andWhere($sub->expr()->gt('dj.reversal_journal_id', $outer->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
            }
            $sql[] = $sub->getSQL();
        }
        return $sql;
    }
}
