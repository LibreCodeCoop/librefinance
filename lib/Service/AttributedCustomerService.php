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
     * The attributedContactId of a request that sets the attribution: the key must be present (an
     * explicit null clears); a missing key is refused instead of silently clearing.
     *
     * @param array<array-key,mixed> $params
     */
    public static function requiredId(array $params): ?int {
        if (!array_key_exists('attributedContactId', $params)) {
            throw new DomainException('invalid_attributed_contact');
        }
        return self::parseId($params['attributedContactId']);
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

    /**
     * The attributed customers of request lines (null where a line inherits), parsed like a document's.
     * A line that is not an object is left to the line validation.
     *
     * @param array<array-key,mixed> $lines
     * @return list<?int>
     */
    public static function lineIds(array $lines): array {
        $out = [];
        foreach ($lines as $line) {
            $out[] = is_array($line) ? self::parseId($line['attributedContactId'] ?? null) : null;
        }
        return $out;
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
     * The attributions of a draft edit that must pass the active-contact check: the document's when it
     * differs from the stored one, and each line's that is neither the stored value of the same line
     * nor already stored on the document (its own or a line's). References kept unchanged, even to a
     * contact archived since, do not block editing the draft.
     *
     * @param list<?int> $lineIds the lines of the edit, in order
     * @param list<?int> $storedLineIds the stored lines, in order
     * @return list<int> distinct ids to check
     */
    public static function changedIds(?int $document, array $lineIds, ?int $storedDocument,
        array $storedLineIds): array {
        $stored = array_fill_keys(array_filter([$storedDocument, ...$storedLineIds],
            static fn(?int $id): bool => $id !== null), true);
        $out = [];
        if ($document !== null && $document !== $storedDocument) {
            $out[$document] = true;
        }
        foreach (array_values($lineIds) as $i => $id) {
            if ($id === null || ($storedLineIds[$i] ?? null) === $id || isset($stored[$id])) {
                continue;
            }
            $out[$id] = true;
        }
        return array_keys($out);
    }

    /**
     * Validates the attributions of a draft edit: none may be the document's own contact, and the
     * changed ones (changedIds) must be active contacts of the workspace.
     *
     * @param list<?int> $lineIds
     * @param list<?int> $storedLineIds
     */
    public function requireDocumentAttributionChange(int $spaceId, ?int $documentAttribution, array $lineIds,
        int $documentContactId, ?int $storedDocument, array $storedLineIds): void {
        foreach ([$documentAttribution, ...$lineIds] as $id) {
            if ($id === $documentContactId) {
                throw new DomainException('attributed_contact_same_as_document');
            }
        }
        foreach (self::changedIds($documentAttribution, $lineIds, $storedDocument, $storedLineIds) as $id) {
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
