<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Logo or photo of a contact. The image itself is validated and kept by LogoStore. */
final class ContactLogoService {
    public function __construct(private IDBConnection $db,
        private AccessService $access, private WriteService $writer,
        private LogoStore $store) {}

    public function upload(int $spaceId, int $contactId, string $imageBase64): array {
        $this->access->requireFinancialCapability($spaceId, 'contacts.manage');
        $this->requireContact($spaceId, $contactId);
        $version = $this->store->save(LogoStore::CONTACT, $spaceId, $contactId, $imageBase64);
        $this->writer->update('lf_contacts',
            ['logo_version' => $version],
            ['id' => $contactId, 'space_id' => $spaceId]);
        $this->audit($spaceId, $contactId, 'contact.logo_updated');
        return ['contactId' => $contactId, 'logoVersion' => $version];
    }

    /** @return array{content:string,mime:string} */
    public function read(int $spaceId, int $contactId): array {
        $this->access->requireFinancialCapability($spaceId, 'contacts.read');
        $contact = $this->requireContact($spaceId, $contactId);
        if ($contact['logo_version'] === null) throw new DomainException('contact_logo_not_found');
        return $this->store->read(LogoStore::CONTACT, $spaceId, $contactId);
    }

    public function remove(int $spaceId, int $contactId): array {
        $this->access->requireFinancialCapability($spaceId, 'contacts.manage');
        $this->requireContact($spaceId, $contactId);
        $this->writer->update('lf_contacts', ['logo_version' => null],
            ['id' => $contactId, 'space_id' => $spaceId]);
        $this->store->delete(LogoStore::CONTACT, $spaceId, $contactId);
        $this->audit($spaceId, $contactId, 'contact.logo_removed');
        return ['contactId' => $contactId, 'logoVersion' => null];
    }

    /** @return array{logo_version:int|null} */
    private function requireContact(int $spaceId, int $contactId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('logo_version')->from('lf_contacts')
            ->where($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $contact = $q->executeQuery()->fetchAssociative();
        if (!$contact) throw new DomainException('contact_not_found');
        return $contact;
    }

    private function audit(int $spaceId, int $contactId, string $action): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId,
            'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => 'contact', 'entity_id' => $contactId, 'occurred_at' => time()]);
    }
}
