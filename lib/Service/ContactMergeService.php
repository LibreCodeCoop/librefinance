<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\ContactsMergedEvent;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;

/**
 * Merges duplicate contacts of one workspace into the one that is kept.
 *
 * Every reference moves to the kept contact, its empty data is completed from
 * the others, and the others are deleted. Posted journals do not name contacts,
 * so no financial fact changes: documents only point to the kept party.
 */
final class ContactMergeService {
    /** Core tables that keep a contact id: table => columns. Modules move theirs on ContactsMergedEvent. */
    public const REFERENCES = [
        'lf_journals' => ['attributed_contact_id'],
        'lf_member_capital_positions' => ['contact_id'],
        'lf_member_equity' => ['contact_id'],
        'lf_payee_destinations' => ['contact_id'],
        'lf_payment_batch_items' => ['contact_id'],
        'lf_portal_grants' => ['contact_id'],
        'lfi_invoice_lines' => ['attributed_contact_id'],
        'lfi_invoices' => ['contact_id', 'attributed_contact_id'],
        'lfi_party_snapshots' => ['contact_id'],
        'lfi_rec_templates' => ['contact_id'],
        'lfob_obligations' => ['contact_id'],
        'lfob_rec_templates' => ['contact_id'],
    ];
    private const MAX_MERGED = 50;
    private const KINDS = ['customer', 'vendor', 'both', 'payee'];

    public function __construct(
        private IDBConnection $db,
        private WriteService $writer,
        private AccessService $access,
        private CatalogService $catalog,
        private LogoStore $logos,
        private IEventDispatcher $events,
    ) {}

    /**
     * @param list<int> $contactIds the contacts merged into $contactId and then deleted
     * @return array{contact: array<string,mixed>, mergedIds: list<int>}
     */
    public function merge(int $spaceId, int $contactId, array $contactIds): array {
        $this->access->requireFinancialCapability($spaceId, 'contacts.manage');
        $merged = [];
        foreach ($contactIds as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new DomainException('invalid_contact_merge');
            }
            $merged[$id] = $id;
        }
        unset($merged[$contactId]);
        $merged = array_values($merged);
        if ($merged === [] || count($merged) > self::MAX_MERGED) {
            throw new DomainException('invalid_contact_merge');
        }
        $logoFrom = null;
        $this->db->beginTransaction();
        try {
            $this->lockWorkspace($spaceId);
            $kept = $this->find($spaceId, $contactId) ?? throw new DomainException('contact_not_found');
            $others = [];
            foreach ($merged as $id) {
                $others[] = $this->find($spaceId, $id) ?? throw new DomainException('contact_not_found');
            }
            $values = self::mergedValues($kept, $others);
            if (($values['logo_version'] ?? null) !== null) {
                $logoFrom = (int)$values['logo_from'];
            }
            unset($values['logo_from']);
            if ($values !== []) {
                $this->writer->update('lf_contacts', $values, ['id' => $contactId, 'space_id' => $spaceId]);
            }
            foreach (self::REFERENCES as $table => $columns) {
                if ($table === 'lf_portal_grants') {
                    $this->moveGrants($spaceId, $contactId, $merged);
                    continue;
                }
                foreach ($columns as $column) {
                    $this->repoint($table, $column, $spaceId, $contactId, $merged);
                }
            }
            $this->repoint('lf_contacts', 'default_attributed_contact_id', $spaceId, $contactId, $merged);
            $this->dropSelfAttribution($spaceId, $contactId);
            $this->repointTemplateLines($spaceId, $contactId, $merged);
            $this->moveCustomValues($spaceId, $contactId, $merged);
            $this->repointContactValues($spaceId, $contactId, $merged);
            $this->moveImportMappings($spaceId, $contactId, $merged);
            $this->events->dispatchTyped(new ContactsMergedEvent($spaceId, $contactId, $merged));
            $q = $this->db->getQueryBuilder();
            $q->delete('lf_contacts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('id', $q->createNamedParameter($merged, IQueryBuilder::PARAM_INT_ARRAY)));
            $q->executeStatement();
            foreach ($merged as $id) {
                $this->audit($spaceId, 'contact.merged_into', $id);
            }
            $this->audit($spaceId, 'contact.merged', $contactId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        // Files are outside the transaction: copy the kept logo first, then drop the merged ones.
        if ($logoFrom !== null) {
            try {
                $image = $this->logos->read(LogoStore::CONTACT, $spaceId, $logoFrom);
                $version = $this->logos->save(LogoStore::CONTACT, $spaceId, $contactId, base64_encode($image['content']));
                $this->writer->update('lf_contacts', ['logo_version' => $version], ['id' => $contactId, 'space_id' => $spaceId]);
            } catch (DomainException) {
                $this->writer->update('lf_contacts', ['logo_version' => null], ['id' => $contactId, 'space_id' => $spaceId]);
            }
        }
        foreach ($merged as $id) {
            $this->logos->delete(LogoStore::CONTACT, $spaceId, $id);
        }
        return ['contact' => $this->catalog->contact($spaceId, $contactId), 'mergedIds' => $merged];
    }

    /**
     * Columns of the kept contact that change: kind covers what any of them does, the kept
     * contact's empty data is filled from the first other one that has it, and it stays active
     * if any of them is.
     *
     * @param array<string,mixed> $kept
     * @param list<array<string,mixed>> $others
     * @return array<string,scalar|null>
     */
    public static function mergedValues(array $kept, array $others): array {
        $values = [];
        $kind = self::mergedKind((string)$kept['kind'], array_map(static fn(array $c): string => (string)$c['kind'], $others));
        if ($kind !== $kept['kind']) {
            $values['kind'] = $kind;
        }
        $accounts = array_unique(array_filter(array_map(static fn(array $c): string => (string)($c['user_id'] ?? ''),
            [$kept, ...$others]), static fn(string $uid): bool => $uid !== ''));
        if (count($accounts) > 1) {
            // Each person keeps their own account: merging two people's contacts is a mistake.
            throw new DomainException('contact_merge_account_conflict');
        }
        if (self::blank($kept['user_id'] ?? null) && $accounts !== []) {
            $values['user_id'] = reset($accounts);
        }
        foreach (['email', 'tax_id', 'contact_person', 'phone', 'website'] as $column) {
            if (!self::blank($kept[$column] ?? null)) {
                continue;
            }
            foreach ($others as $other) {
                if (!self::blank($other[$column] ?? null)) {
                    $values[$column] = $other[$column];
                    break;
                }
            }
        }
        // An address is taken whole, never mixed from two contacts.
        foreach (['billingAddress', 'shippingAddress'] as $address) {
            $columns = ContactProfile::addressColumns($address);
            if (!self::emptyColumns($kept, $columns)) {
                continue;
            }
            foreach ($others as $other) {
                if (!self::emptyColumns($other, $columns)) {
                    foreach ($columns as $column) {
                        $values[$column] = $other[$column] ?? null;
                    }
                    break;
                }
            }
        }
        if (!(bool)$kept['active'] && array_filter($others, static fn(array $c): bool => (bool)$c['active']) !== []) {
            $values['active'] = true;
        }
        // The kept supplier takes a merged one's default customer when it has none of its own; a default
        // naming any of the merged contacts would become the kept contact itself and says nothing.
        $mergedIds = array_map(static fn(array $c): int => (int)$c['id'], $others);
        $own = self::nullableId($kept['default_attributed_contact_id'] ?? null);
        if ($own === null || $own === (int)$kept['id'] || in_array($own, $mergedIds, true)) {
            foreach ($others as $other) {
                $default = self::nullableId($other['default_attributed_contact_id'] ?? null);
                if ($default !== null && $default !== (int)$kept['id'] && !in_array($default, $mergedIds, true)) {
                    $values['default_attributed_contact_id'] = $default;
                    break;
                }
            }
        }
        if (($kept['logo_version'] ?? null) === null) {
            foreach ($others as $other) {
                if (($other['logo_version'] ?? null) !== null) {
                    $values['logo_version'] = (int)$other['logo_version'];
                    $values['logo_from'] = (int)$other['id'];
                    break;
                }
            }
        }
        return $values;
    }

    /**
     * Selling and buying sides add up to "both"; on one side the kept kind stays
     * (a payee stays a payee), otherwise the side's kind is taken.
     *
     * @param list<string> $others
     */
    public static function mergedKind(string $kept, array $others): string {
        foreach ([$kept, ...$others] as $kind) {
            if (!in_array($kind, self::KINDS, true)) {
                throw new DomainException('invalid_contact_kind');
            }
        }
        $all = [$kept, ...$others];
        $sells = array_intersect($all, ['customer', 'both']) !== [];
        $buys = array_intersect($all, ['vendor', 'both', 'payee']) !== [];
        if ($sells && $buys) {
            return 'both';
        }
        if ($sells) {
            return 'customer';
        }
        return in_array($kept, ['vendor', 'payee'], true) ? $kept : 'vendor';
    }

    private static function nullableId(mixed $value): ?int {
        return $value === null || $value === '' ? null : (int)$value;
    }

    /**
     * The lines of a recurring template after a merge: an attributed customer that was merged names the
     * kept contact, and one that is now the template's own contact is dropped (the line inherits again).
     *
     * @param list<mixed> $lines
     * @param list<int> $merged
     * @return list<mixed>
     */
    public static function repointLines(array $lines, int $contactId, array $merged, int $templateContactId): array {
        foreach ($lines as $i => $line) {
            if (!is_array($line) || !array_key_exists('attributedContactId', $line)) {
                continue;
            }
            $value = $line['attributedContactId'];
            if (is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/D', $value) === 1) {
                $value = (int)$value;
            }
            if (!is_int($value)) {
                continue;
            }
            if (in_array($value, $merged, true)) {
                $value = $contactId;
            }
            if ($value === $templateContactId) {
                unset($line['attributedContactId']);
            } else {
                $line['attributedContactId'] = $value;
            }
            $lines[$i] = $line;
        }
        return $lines;
    }

    /**
     * Recurring templates keep their lines as JSON: the attributed customers inside them move like the
     * document columns do. Runs after the template contact columns were repointed.
     *
     * @param list<int> $merged
     */
    private function repointTemplateLines(int $spaceId, int $contactId, array $merged): void {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'contact_id', 'lines_json')->from('lfi_rec_templates')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->like('lines_json', $q->createNamedParameter('%attributedContactId%')));
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $lines = json_decode((string)$row['lines_json'], true);
            if (!is_array($lines)) {
                continue;
            }
            $next = self::repointLines(array_values($lines), $contactId, $merged, (int)$row['contact_id']);
            if ($next === array_values($lines)) {
                continue;
            }
            $u = $this->db->getQueryBuilder();
            $u->update('lfi_rec_templates')
                ->set('lines_json', $u->createNamedParameter(json_encode($next, JSON_THROW_ON_ERROR)))
                ->where($u->expr()->eq('space_id', $u->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($u->expr()->eq('id', $u->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
            $u->executeStatement();
        }
    }

    private static function blank(mixed $value): bool {
        return $value === null || trim((string)$value) === '';
    }

    /** @param list<string> $columns */
    private static function emptyColumns(array $row, array $columns): bool {
        foreach ($columns as $column) {
            if (!self::blank($row[$column] ?? null)) {
                return false;
            }
        }
        return true;
    }

    /** @param list<int> $merged */
    private function repoint(string $table, string $column, int $spaceId, int $contactId, array $merged): void {
        $q = $this->db->getQueryBuilder();
        $q->update($table)->set($column, $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in($column, $q->createNamedParameter($merged, IQueryBuilder::PARAM_INT_ARRAY)));
        $q->executeStatement();
    }

    /**
     * A document of the kept contact attributed to a merged one would now be attributed to itself, and
     * the kept supplier could default to itself: those attributions no longer say anything and are cleared.
     */
    private function dropSelfAttribution(int $spaceId, int $contactId): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_invoices')->set('attributed_contact_id', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('attributed_contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
        $s = $this->db->getQueryBuilder();
        $s->select('id')->from('lfi_invoices')
            ->where($s->expr()->eq('space_id', $s->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($s->expr()->eq('contact_id', $s->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $ids = array_map('intval', $s->executeQuery()->fetchFirstColumn());
        foreach (array_chunk($ids, 500) as $part) {
            $l = $this->db->getQueryBuilder();
            $l->update('lfi_invoice_lines')->set('attributed_contact_id', $l->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
                ->where($l->expr()->eq('space_id', $l->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($l->expr()->in('invoice_id', $l->createNamedParameter($part, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($l->expr()->eq('attributed_contact_id', $l->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
            $l->executeStatement();
        }
        $c = $this->db->getQueryBuilder();
        $c->update('lf_contacts')->set('default_attributed_contact_id', $c->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
            ->where($c->expr()->eq('space_id', $c->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($c->expr()->eq('id', $c->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($c->expr()->eq('default_attributed_contact_id', $c->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $c->executeStatement();
    }

    /** One grant per account: a grant the kept contact already has is not repeated. @param list<int> $merged */
    private function moveGrants(int $spaceId, int $contactId, array $merged): void {
        $q = $this->db->getQueryBuilder();
        $q->select('uid', 'created_by', 'created_at')->from('lf_portal_grants')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('contact_id', $q->createNamedParameter($merged, IQueryBuilder::PARAM_INT_ARRAY)));
        foreach ($q->executeQuery()->fetchAllAssociative() as $grant) {
            $this->db->insertIgnoreConflict('lf_portal_grants', ['space_id' => $spaceId, 'uid' => $grant['uid'],
                'contact_id' => $contactId, 'created_by' => $grant['created_by'], 'created_at' => (int)$grant['created_at']]);
        }
        $d = $this->db->getQueryBuilder();
        $d->delete('lf_portal_grants')
            ->where($d->expr()->eq('space_id', $d->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($d->expr()->in('contact_id', $d->createNamedParameter($merged, IQueryBuilder::PARAM_INT_ARRAY)));
        $d->executeStatement();
    }

    /** The kept contact's own values win; a field it has no value for takes the first merged one's. @param list<int> $merged */
    private function moveCustomValues(int $spaceId, int $contactId, array $merged): void {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'entity_id', 'field_id')->from('lf_custom_values')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('entity_kind', $q->createNamedParameter('contact')))
            ->andWhere($q->expr()->in('entity_id', $q->createNamedParameter([$contactId, ...$merged], IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('id');
        $rows = $q->executeQuery()->fetchAllAssociative();
        $taken = [];
        foreach ($rows as $row) {
            if ((int)$row['entity_id'] === $contactId) {
                $taken[(int)$row['field_id']] = true;
            }
        }
        $order = array_flip($merged);
        usort($rows, static fn(array $a, array $b): int => [$order[(int)$a['entity_id']] ?? -1, (int)$a['id']]
            <=> [$order[(int)$b['entity_id']] ?? -1, (int)$b['id']]);
        foreach ($rows as $row) {
            if ((int)$row['entity_id'] === $contactId) {
                continue;
            }
            $field = (int)$row['field_id'];
            if (isset($taken[$field])) {
                $d = $this->db->getQueryBuilder();
                $d->delete('lf_custom_values')
                    ->where($d->expr()->eq('id', $d->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
                $d->executeStatement();
                continue;
            }
            $taken[$field] = true;
            $this->writer->update('lf_custom_values', ['entity_id' => $contactId], ['id' => (int)$row['id']]);
        }
    }

    /** Values of contact fields (custom fields of type contact) that named a merged contact name the kept one. */
    private function repointContactValues(int $spaceId, int $contactId, array $merged): void {
        $f = $this->db->getQueryBuilder();
        $f->select('id')->from('lf_custom_fields')
            ->where($f->expr()->eq('space_id', $f->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($f->expr()->eq('field_type', $f->createNamedParameter('contact')));
        $fields = array_map('intval', $f->executeQuery()->fetchFirstColumn());
        if ($fields === []) {
            return;
        }
        $q = $this->db->getQueryBuilder();
        $q->update('lf_custom_values')
            ->set('value_json', $q->createNamedParameter(json_encode($contactId, JSON_THROW_ON_ERROR)))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('field_id', $q->createNamedParameter($fields, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->in('value_json', $q->createNamedParameter(
                array_map(static fn(int $id): string => json_encode($id, JSON_THROW_ON_ERROR), $merged),
                IQueryBuilder::PARAM_STR_ARRAY)));
        $q->executeStatement();
    }

    /** A later import of the same source records lands on the kept contact, never re-creating a merged one. @param list<int> $merged */
    private function moveImportMappings(int $spaceId, int $contactId, array $merged): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfm_records')->set('target_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter('contact')))
            ->andWhere($q->expr()->in('target_id', $q->createNamedParameter($merged, IQueryBuilder::PARAM_INT_ARRAY)));
        $q->executeStatement();
    }

    /** @return array<string,mixed>|null */
    private function find(int $spaceId, int $id): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** Same-value UPDATE of the workspace row: merges and edits of one workspace's contacts run one at a time. */
    private function lockWorkspace(int $spaceId): void {
        $u = $this->db->getQueryBuilder();
        $u->update('lf_spaces')->set('id', 'id')
            ->where($u->expr()->eq('id', $u->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if ($u->executeStatement() === 0) {
            throw new DomainException('space_not_found');
        }
    }

    private function audit(int $spaceId, string $action, int $id): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(),
            'action' => $action, 'entity' => 'contact', 'entity_id' => $id, 'occurred_at' => time()]);
    }
}
