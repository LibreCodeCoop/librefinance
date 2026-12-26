<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use OCA\LibreFinance\PublicAPI\ResolveLegacyCustomerEvent;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;

/**
 * Moves the legacy custom fields that named the customer of a document or movement (field keys
 * customer_cnpj, the customer's tax id, and sector) to the native attributed customer. A dry run
 * unless applied; idempotent; one transaction per workspace. A value that names no single contact is
 * reported and left alone, and an entity that already has another attributed customer is a conflict.
 * A legacy value naming the document's own contact needs no attribution and is reported as such.
 */
final class LegacyAttributedCustomerMigration {
    public const TAX_ID_KEY = 'customer_cnpj';
    public const SECTOR_KEY = 'sector';
    public const KINDS = ['bill', 'invoice', 'journal'];
    private const ACTOR = 'occ';

    public function __construct(
        private IDBConnection $db,
        private IEventDispatcher $events,
    ) {}

    /** Digits only: the legacy values were typed with and without punctuation. */
    public static function digits(string $value): string {
        return (string)preg_replace('/\D+/', '', $value);
    }

    /**
     * A tax id as the rest of the system compares it: without whitespace and punctuation, upper-cased,
     * letters and digits only (alphanumeric CNPJ and foreign ids keep their letters).
     */
    public static function normalizeTaxId(string $value): string {
        return (string)preg_replace('/[^0-9A-Z]+/', '', strtoupper($value));
    }

    /**
     * The contact a legacy value names. With a sector, only a module answer that is one contact of the
     * workspace resolves it: the tax id alone names the customer, not its sector, so it is never the
     * fallback then. Without a sector, the single contact whose normalized tax id is the same.
     *
     * @param list<int> $answers contacts the module listeners answered for the sector
     * @param array<string,list<int>> $byTaxId contact ids of the workspace by normalized tax id
     * @param string $taxId the legacy tax id, normalized (normalizeTaxId)
     * @param array<int,true> $contacts every contact id of the workspace
     * @param string $sector the legacy sector, trimmed; empty when there is none
     * @return array{status:'resolved'|'unknown'|'ambiguous'|'sector_unresolved',contactId:?int}
     */
    public static function resolve(array $answers, array $byTaxId, string $taxId, array $contacts, string $sector = ''): array {
        $answers = array_values(array_unique(array_filter($answers, static fn(int $id): bool => isset($contacts[$id]))));
        if (count($answers) === 1) {
            return ['status' => 'resolved', 'contactId' => $answers[0]];
        }
        if (count($answers) > 1) {
            return ['status' => 'ambiguous', 'contactId' => null];
        }
        if ($sector !== '') {
            return ['status' => 'sector_unresolved', 'contactId' => null];
        }
        $found = $taxId === '' ? [] : array_values(array_unique($byTaxId[$taxId] ?? []));
        return match (count($found)) {
            0 => ['status' => 'unknown', 'contactId' => null],
            1 => ['status' => 'resolved', 'contactId' => $found[0]],
            default => ['status' => 'ambiguous', 'contactId' => null],
        };
    }

    /**
     * What applying a resolved contact does to an entity: set it (empty), nothing (already the same,
     * or the document's own contact on an unattributed document, which needs no attribution) or a
     * conflict (another one is set).
     *
     * @return 'migrate'|'already'|'own_contact'|'conflict'
     */
    public static function plan(?int $current, int $resolved, ?int $documentContact): string {
        if ($current === $resolved) {
            return 'already';
        }
        if ($current === null && $resolved === $documentContact) {
            return 'own_contact';
        }
        if ($current !== null) {
            return 'conflict';
        }
        return 'migrate';
    }

    /** A stored value as text, or null when it is not a scalar. */
    public static function text(string $json): ?string {
        $value = json_decode($json, true);
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }
        return is_string($value) ? trim($value) : null;
    }

    /**
     * @return array{counts:array<string,array{migrated:int,already:int,own_contact:int,unresolved:int,conflicts:int}>,
     *     unresolved:list<array{kind:string,id:int,number:string,value:string,reason:string}>,
     *     conflicts:list<array{kind:string,id:int,number:string,value:string,current:?int,resolved:int}>,
     *     fieldsDeleted:bool,fieldsKept:?string}
     */
    public function run(int $spaceId, bool $apply, bool $deleteFields, bool $force): array {
        $counts = array_fill_keys(self::KINDS, ['migrated' => 0, 'already' => 0, 'own_contact' => 0, 'unresolved' => 0, 'conflicts' => 0]);
        $unresolved = $conflicts = [];
        $fields = $this->fields($spaceId);
        $deleted = false;
        $kept = null;
        if ($apply) {
            $this->db->beginTransaction();
        }
        try {
            $records = $this->records($spaceId, $fields);
            $entities = $this->entities($spaceId, $records);
            [$byTaxId, $contacts] = $this->contactIndex($spaceId);
            foreach ($records as $key => $record) {
                [$kind, $id] = explode(':', $key);
                $id = (int)$id;
                $entity = $entities[$kind][$id] ?? null;
                $number = $entity === null ? '' : $entity['number'];
                $value = $record['taxId'] ?? '';
                $reason = match (true) {
                    $entity === null => 'entity_missing',
                    $record['taxId'] === null => 'no_tax_id',
                    default => null,
                };
                $resolved = null;
                if ($reason === null) {
                    $answers = [];
                    $sector = (string)($record['sector'] ?? '');
                    if ($sector !== '') {
                        $event = new ResolveLegacyCustomerEvent($spaceId, (string)$record['taxId'], $sector);
                        $this->events->dispatchTyped($event);
                        $answers = $event->answers();
                    }
                    $result = self::resolve($answers, $byTaxId, self::normalizeTaxId((string)$record['taxId']),
                        $contacts, $sector);
                    $resolved = $result['contactId'];
                    $reason = $resolved === null ? $result['status'] : null;
                }
                if ($resolved === null) {
                    $counts[$kind]['unresolved']++;
                    $unresolved[] = ['kind' => $kind, 'id' => $id, 'number' => $number, 'value' => $value,
                        'reason' => (string)$reason];
                    continue;
                }
                $plan = self::plan($entity['current'], $resolved, $entity['contact']);
                if ($plan === 'conflict') {
                    $counts[$kind]['conflicts']++;
                    $conflicts[] = ['kind' => $kind, 'id' => $id, 'number' => $number, 'value' => $value,
                        'current' => $entity['current'], 'resolved' => $resolved];
                    continue;
                }
                if ($plan === 'already' || $plan === 'own_contact') {
                    $counts[$kind][$plan]++;
                    continue;
                }
                if ($apply && !$this->write($spaceId, $kind, $id, $resolved, $entity)) {
                    $counts[$kind]['conflicts']++;
                    $conflicts[] = ['kind' => $kind, 'id' => $id, 'number' => $number, 'value' => $value,
                        'current' => null, 'resolved' => $resolved];
                    continue;
                }
                $counts[$kind]['migrated']++;
            }
            if ($deleteFields) {
                if (!$apply) {
                    $kept = 'apply_required';
                } elseif (!$force && ($unresolved !== [] || $conflicts !== [])) {
                    $kept = 'unresolved_rows';
                } else {
                    $this->deleteFields($spaceId, array_keys($fields));
                    $deleted = $fields !== [];
                }
            }
            if ($apply) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($apply) {
                $this->db->rollBack();
            }
            throw $e;
        }
        return ['counts' => $counts, 'unresolved' => $unresolved, 'conflicts' => $conflicts,
            'fieldsDeleted' => $deleted, 'fieldsKept' => $kept];
    }

    /** @return array<int,array{kind:string,key:string}> the legacy field definitions of the workspace by id */
    private function fields(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'entity_kind', 'field_key')->from('lf_custom_fields')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('entity_kind', $q->createNamedParameter(self::KINDS, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->in('field_key', $q->createNamedParameter([self::TAX_ID_KEY, self::SECTOR_KEY],
                IQueryBuilder::PARAM_STR_ARRAY)));
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $out[(int)$row['id']] = ['kind' => (string)$row['entity_kind'], 'key' => (string)$row['field_key']];
        }
        return $out;
    }

    /**
     * Legacy values grouped by entity ("kind:id"), in a stable order.
     *
     * @param array<int,array{kind:string,key:string}> $fields
     * @return array<string,array{taxId:?string,sector:?string}>
     */
    private function records(int $spaceId, array $fields): array {
        if ($fields === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('entity_kind', 'entity_id', 'field_id', 'value_json')->from('lf_custom_values')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('field_id', $q->createNamedParameter(array_keys($fields), IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('entity_kind', 'ASC')->addOrderBy('entity_id', 'ASC');
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $field = $fields[(int)$row['field_id']];
            if ($field['kind'] !== (string)$row['entity_kind']) {
                continue;
            }
            $key = $field['kind'] . ':' . (int)$row['entity_id'];
            $out[$key] ??= ['taxId' => null, 'sector' => null];
            $text = self::text((string)$row['value_json']);
            $text = $text === '' ? null : $text;
            $out[$key][$field['key'] === self::TAX_ID_KEY ? 'taxId' : 'sector'] = $text;
        }
        // An entity whose legacy fields are all empty says nothing.
        return array_filter($out, static fn(array $r): bool => $r['taxId'] !== null || $r['sector'] !== null);
    }

    /**
     * @param array<string,array{taxId:?string,sector:?string}> $records
     * @return array<string,array<int,array{number:string,current:?int,contact:?int,version:int}>>
     */
    private function entities(int $spaceId, array $records): array {
        $ids = array_fill_keys(self::KINDS, []);
        foreach (array_keys($records) as $key) {
            [$kind, $id] = explode(':', $key);
            $ids[$kind][] = (int)$id;
        }
        $out = array_fill_keys(self::KINDS, []);
        foreach (['bill', 'invoice'] as $kind) {
            foreach (array_chunk($ids[$kind], 500) as $part) {
                $q = $this->db->getQueryBuilder();
                $q->select('id', 'number', 'contact_id', 'attributed_contact_id', 'version')->from('lfi_invoices')
                    ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)))
                    ->andWhere($q->expr()->in('id', $q->createNamedParameter($part, IQueryBuilder::PARAM_INT_ARRAY)));
                foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                    $out[$kind][(int)$row['id']] = ['number' => (string)$row['number'],
                        'current' => $row['attributed_contact_id'] === null ? null : (int)$row['attributed_contact_id'],
                        'contact' => $row['contact_id'] === null ? null : (int)$row['contact_id'],
                        'version' => (int)$row['version']];
                }
            }
        }
        foreach (array_chunk($ids['journal'], 500) as $part) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'attributed_contact_id')->from('lf_journals')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('id', $q->createNamedParameter($part, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $out['journal'][(int)$row['id']] = ['number' => '#' . (int)$row['id'],
                    'current' => $row['attributed_contact_id'] === null ? null : (int)$row['attributed_contact_id'],
                    'contact' => null, 'version' => 0];
            }
        }
        return $out;
    }

    /**
     * Every contact of the workspace, active or archived, and the ids by normalized tax id.
     *
     * @return array{0:array<string,list<int>>,1:array<int,true>}
     */
    private function contactIndex(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'tax_id')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $byTaxId = $all = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $id = (int)$row['id'];
            $all[$id] = true;
            $taxId = self::normalizeTaxId((string)($row['tax_id'] ?? ''));
            if ($taxId !== '') {
                $byTaxId[$taxId][] = $id;
            }
        }
        return [$byTaxId, $all];
    }

    /**
     * Sets the attributed customer of one still unattributed entity; false when it changed meanwhile.
     *
     * @param array{number:string,current:?int,contact:?int,version:int} $entity
     */
    private function write(int $spaceId, string $kind, int $id, int $contactId, array $entity): bool {
        $q = $this->db->getQueryBuilder();
        if ($kind === 'journal') {
            $q->update('lf_journals');
        } else {
            // A document revision, like any other attribution change.
            $q->update('lfi_invoices')
                ->set('version', $q->createNamedParameter($entity['version'] + 1, IQueryBuilder::PARAM_INT))
                ->andWhere($q->expr()->eq('version', $q->createNamedParameter($entity['version'], IQueryBuilder::PARAM_INT)));
        }
        $q->set('attributed_contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('attributed_contact_id'));
        if ($q->executeStatement() !== 1) {
            return false;
        }
        $a = $this->db->getQueryBuilder();
        if ($kind === 'journal') {
            $a->insert('lf_audit')->values([
                'space_id' => $a->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'actor_uid' => $a->createNamedParameter(self::ACTOR),
                'action' => $a->createNamedParameter('journal.attributed_contact_migrated'),
                'entity' => $a->createNamedParameter('journal'),
                'entity_id' => $a->createNamedParameter($id, IQueryBuilder::PARAM_INT),
                'occurred_at' => $a->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            ]);
        } else {
            $a->insert('lfi_audit')->values([
                'space_id' => $a->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'invoice_id' => $a->createNamedParameter($id, IQueryBuilder::PARAM_INT),
                'action' => $a->createNamedParameter('invoice.attributed_contact_migrated'),
                'actor_uid' => $a->createNamedParameter(self::ACTOR),
                'occurred_at' => $a->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            ]);
        }
        $a->executeStatement();
        return true;
    }

    /** @param list<int> $fieldIds */
    private function deleteFields(int $spaceId, array $fieldIds): void {
        if ($fieldIds === []) {
            return;
        }
        $v = $this->db->getQueryBuilder();
        $v->delete('lf_custom_values')
            ->where($v->expr()->eq('space_id', $v->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($v->expr()->in('field_id', $v->createNamedParameter($fieldIds, IQueryBuilder::PARAM_INT_ARRAY)));
        $v->executeStatement();
        $f = $this->db->getQueryBuilder();
        $f->delete('lf_custom_fields')
            ->where($f->expr()->eq('space_id', $f->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($f->expr()->in('id', $f->createNamedParameter($fieldIds, IQueryBuilder::PARAM_INT_ARRAY)));
        $f->executeStatement();
    }
}
