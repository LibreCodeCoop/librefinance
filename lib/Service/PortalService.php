<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * The portal: a Nextcloud account (guest or regular) granted one contact of a workspace sees only that
 * contact's documents. A grant is not a membership: every workspace endpoint still refuses the account, and
 * the portal reads below are scoped by the grant, never by a role. Managers (contacts.manage) grant and
 * revoke; the account never chooses its own contact.
 *
 * Workspaces bound to a SaaS environment have no portal: their external recipients go through the audited
 * invitation flow, and their environment gates (suspension, review, governance) stay the only way in.
 */
final class PortalService {
    /** The only statuses a portal account sees: issued documents. Drafts, removed drafts, archived history and
     *  any status added later stay hidden. */
    private const VISIBLE_STATUSES = ['issued', 'partially_paid', 'paid', 'cancelled'];
    private const INVOICING = 'librefinance_invoicing';

    public function __construct(
        private AccessService $access,
        private IDBConnection $db,
        private IUserManager $users,
        private ModuleService $modules,
        private DashboardLayoutService $layouts,
    ) {}

    /** @return array{grants:list<array{id:int,uid:string,displayName:string,contactId:int,contactName:string,createdBy:string,createdAt:int}>} */
    public function grants(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'contacts.manage');
        return ['grants' => $this->grantRows($spaceId)];
    }

    /** @return array{grants:list<array{id:int,uid:string,displayName:string,contactId:int,contactName:string,createdBy:string,createdAt:int}>} */
    public function grant(int $spaceId, string $uid, int $contactId): array {
        $this->access->requireFinancialCapability($spaceId, 'contacts.manage');
        $by = $this->access->uid();
        if ($this->access->isSaasWorkspace($spaceId)) {
            throw new DomainException('portal_unavailable');
        }
        $this->requireActiveContact($spaceId, $contactId);
        if ($uid === '' || $this->users->get($uid) === null) {
            throw new DomainException('portal_user_not_found');
        }
        // Granting twice is the same grant.
        $this->db->insertIgnoreConflict('lf_portal_grants', ['space_id' => $spaceId, 'uid' => $uid,
            'contact_id' => $contactId, 'created_by' => $by, 'created_at' => time()]);
        return ['grants' => $this->grantRows($spaceId)];
    }

    /** @return array{grants:list<array{id:int,uid:string,displayName:string,contactId:int,contactName:string,createdBy:string,createdAt:int}>} */
    public function revoke(int $spaceId, int $grantId): array {
        $this->access->requireFinancialCapability($spaceId, 'contacts.manage');
        $q = $this->db->getQueryBuilder();
        $q->delete('lf_portal_grants')
            ->where($q->expr()->eq('id', $q->createNamedParameter($grantId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() === 0) {
            throw new DomainException('portal_grant_not_found');
        }
        return ['grants' => $this->grantRows($spaceId)];
    }

    /**
     * The caller's own grants, in workspaces that are still open and contacts that are still active.
     *
     * @return array{grants:list<array{spaceId:int,spaceName:string,contactId:int,contactName:string}>}
     */
    public function mine(): array {
        $uid = $this->access->uid();
        $q = $this->db->getQueryBuilder();
        $q->select('g.space_id', 's.name AS space_name', 'g.contact_id', 'c.name AS contact_name')
            ->from('lf_portal_grants', 'g')
            ->innerJoin('g', 'lf_spaces', 's', 's.id = g.space_id')
            ->innerJoin('g', 'lf_contacts', 'c', 'c.id = g.contact_id AND c.space_id = g.space_id')
            ->leftJoin('g', 'lf_environment_spaces', 'es', 'es.space_id = g.space_id')
            ->where($q->expr()->eq('g.uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('s.archived', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->eq('c.active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->isNull('es.space_id'))
            ->orderBy('s.name')->addOrderBy('c.name')->addOrderBy('g.id');
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            if (!$this->modules->isEnabledInSpace((int)$r['space_id'], self::INVOICING)) {
                continue;
            }
            $out[] = ['spaceId' => (int)$r['space_id'], 'spaceName' => (string)$r['space_name'],
                'contactId' => (int)$r['contact_id'], 'contactName' => (string)$r['contact_name']];
        }
        return ['grants' => $out];
    }

    /**
     * Documents (sales invoices and bills) of a granted contact, newest first, drafts and archived history left
     * out. Without a grant of the caller for that contact the answer is the same as for a contact that does
     * not exist.
     *
     * @return array{documents:list<array{id:int,kind:string,number:string,status:string,currency:string,issueOn:string,dueOn:string,totalMinor:int,paidMinor:int,remainingMinor:int,currencyPrecision:?int}>}
     */
    public function documents(int $spaceId, int $contactId): array {
        $this->requireGrant($spaceId, $contactId);
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'kind', 'number', 'status', 'currency', 'issue_on', 'due_on', 'total_minor', 'paid_minor')
            ->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(self::VISIBLE_STATUSES,
                IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('issue_on', 'DESC')->addOrderBy('id', 'DESC');
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $total = (int)$r['total_minor'];
            $paid = (int)$r['paid_minor'];
            $out[] = ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'number' => (string)$r['number'],
                'status' => (string)$r['status'], 'currency' => (string)$r['currency'],
                'issueOn' => (string)$r['issue_on'], 'dueOn' => (string)$r['due_on'], 'totalMinor' => $total,
                'paidMinor' => $paid, 'remainingMinor' => $r['status'] === 'cancelled' ? 0 : max(0, $total - $paid),
                'currencyPrecision' => self::precision((string)$r['currency'])];
        }
        return ['documents' => $out];
    }

    /**
     * The portal widget set of a workspace where the caller holds at least one grant.
     *
     * @return array{widgets:list<array{id:string,width:int,visible:bool}>}
     */
    public function layout(int $spaceId): array {
        $spaces = array_column($this->mine()['grants'], 'spaceId');
        if (!in_array($spaceId, $spaces, true)) {
            throw new DomainException('portal_grant_not_found');
        }
        return ['widgets' => $this->layouts->portalSet($spaceId)];
    }

    /** Minor-unit digits of a currency; null when unknown, so the client never guesses. */
    private static function precision(string $currency): ?int {
        try {
            return CurrencyMetadata::precision($currency);
        } catch (DomainException) {
            return null;
        }
    }

    /** The caller holds a grant for this contact in an open workspace, and the contact is still active. */
    public function requireGrant(int $spaceId, int $contactId): void {
        $uid = $this->access->uid();
        $q = $this->db->getQueryBuilder();
        $q->select('g.id')
            ->from('lf_portal_grants', 'g')
            ->innerJoin('g', 'lf_spaces', 's', 's.id = g.space_id')
            ->innerJoin('g', 'lf_contacts', 'c', 'c.id = g.contact_id AND c.space_id = g.space_id')
            ->leftJoin('g', 'lf_environment_spaces', 'es', 'es.space_id = g.space_id')
            ->where($q->expr()->eq('g.uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('g.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('g.contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('s.archived', $q->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->eq('c.active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->isNull('es.space_id'))
            ->setMaxResults(1);
        if ($q->executeQuery()->fetchOne() === false || !$this->modules->isEnabledInSpace($spaceId, self::INVOICING)) {
            throw new DomainException('portal_grant_not_found');
        }
    }

    private function requireActiveContact(int $spaceId, int $contactId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_contacts')
            ->where($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException('contact_not_found');
        }
    }

    /** A deleted account loses every portal grant, so a re-created account with the same id inherits nothing. */
    public function forgetUser(string $uid): void {
        $q = $this->db->getQueryBuilder();
        $q->delete('lf_portal_grants')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
        $q->executeStatement();
    }

    /** @return list<array{id:int,uid:string,displayName:string,contactId:int,contactName:string,createdBy:string,createdAt:int}> */
    private function grantRows(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('g.id', 'g.uid', 'g.contact_id', 'c.name AS contact_name', 'g.created_by', 'g.created_at')
            ->from('lf_portal_grants', 'g')
            ->innerJoin('g', 'lf_contacts', 'c', 'c.id = g.contact_id AND c.space_id = g.space_id')
            ->where($q->expr()->eq('g.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('c.name')->addOrderBy('g.uid')->addOrderBy('g.id');
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $uid = (string)$r['uid'];
            $out[] = ['id' => (int)$r['id'], 'uid' => $uid,
                'displayName' => $this->users->getDisplayName($uid) ?? $uid,
                'contactId' => (int)$r['contact_id'], 'contactName' => (string)$r['contact_name'],
                'createdBy' => (string)$r['created_by'], 'createdAt' => (int)$r['created_at']];
        }
        return $out;
    }
}
