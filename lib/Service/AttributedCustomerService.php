<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Attributed customer: the customer a bill's cost, a sales invoice's revenue or a movement belongs to
 * when it is not the document's own contact (a hosting bill of a supplier demanded by one customer,
 * a sale to a parent company that is revenue of one of its sectors). It is management information
 * only: no amount, status, obligation or posting depends on it.
 *
 * Rules shared by documents, lines, movements and the supplier default: the attributed contact is an
 * active contact of the same workspace and is never the document's own contact. Callers check access.
 */
final class AttributedCustomerService {
    public function __construct(private IDBConnection $db) {}

    /**
     * A request value: null (none, or inherit for a line) or a positive integer. Numeric strings are
     * accepted because form posts and query strings carry them as text.
     */
    public static function parseId(mixed $value): ?int {
        if ($value === null) {
            return null;
        }
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/D', $value) === 1) {
            $value = (int)$value;
        }
        if (!is_int($value) || $value < 1 || $value > 2147483647) {
            throw new DomainException('invalid_attributed_contact');
        }
        return $value;
    }

    /**
     * The document's attributed customer at creation: the one asked for when the request names one
     * (null included), else for a bill the supplier's default, else none.
     */
    public static function forNewDocument(string $kind, bool $given, ?int $requested, ?int $supplierDefault): ?int {
        if ($given) {
            return $requested;
        }
        return $kind === 'bill' ? $supplierDefault : null;
    }

    /** The attribution of a line: its own when it has one, else the document's. */
    public static function effective(?int $line, ?int $document): ?int {
        return $line ?? $document;
    }

    /**
     * Refuses a contact that is missing, of another workspace, archived, or the document's own one.
     */
    public function requireAttributable(int $spaceId, int $contactId, ?int $documentContactId): void {
        if ($documentContactId !== null && $contactId === $documentContactId) {
            throw new DomainException('attributed_contact_same_as_document');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('active')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $active = $q->executeQuery()->fetchOne();
        if ($active === false || !(bool)$active) {
            throw new DomainException('attributed_contact_not_found');
        }
    }

    /**
     * Validates a document's attribution and the distinct attributions of its lines.
     *
     * @param list<?int> $lineIds
     */
    public function requireDocumentAttribution(int $spaceId, ?int $documentAttribution, array $lineIds,
        int $documentContactId): void {
        $ids = array_values(array_unique(array_filter([$documentAttribution, ...$lineIds],
            static fn(?int $id): bool => $id !== null)));
        foreach ($ids as $id) {
            $this->requireAttributable($spaceId, $id, $documentContactId);
        }
    }

    /**
     * The customer a supplier's new bills are attributed to by default, while it is still active and
     * not the supplier itself; null otherwise.
     */
    public function supplierDefault(int $spaceId, int $supplierId): ?int {
        $q = $this->db->getQueryBuilder();
        $q->select('d.id')->from('lf_contacts', 'c')
            ->innerJoin('c', 'lf_contacts', 'd', 'd.id = c.default_attributed_contact_id AND d.space_id = c.space_id')
            ->where($q->expr()->eq('c.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('c.id', $q->createNamedParameter($supplierId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('d.active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        $id = $q->executeQuery()->fetchOne();
        if ($id === false || $id === null || (int)$id === $supplierId) {
            return null;
        }
        return (int)$id;
    }
}
