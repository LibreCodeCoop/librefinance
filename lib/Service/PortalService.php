<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Domain\Documents\InvoicePdfService;
use OCA\LibreFinance\Domain\Evidence\EvidenceReference;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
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
    /** Files a document may have waiting for review at once. */
    private const MAX_PENDING = 20;
    /**
     * App value naming the technical identity that reads document files for the portal: a Nextcloud account
     * with read access to the files folder (for example a service account in the finance Team folder). Set
     * by the administrator (occ librefinance:portal:reader <uid>, which also checks its access). Without it
     * the portal lists file names as unknown and offers no download.
     */
    public const FILE_READER_KEY = 'portal_file_reader';

    public function __construct(
        private AccessService $access,
        private IDBConnection $db,
        private IUserManager $users,
        private ModuleService $modules,
        private DashboardLayoutService $layouts,
        private EvidenceService $evidence,
        private IAppConfig $appConfig,
        private IRootFolder $root,
        private FileStoreService $files,
        private InvoicePdfService $pdfs,
    ) {}

    /** @return array{grants:list<array{id:int,uid:string,displayName:string,accountEnabled:bool,contactId:int,contactName:string,contactKind:string,contactActive:bool,createdBy:string,createdAt:int}>} */
    public function grants(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'contacts.manage');
        return ['grants' => $this->grantRows($spaceId)];
    }

    /** @return array{grants:list<array{id:int,uid:string,displayName:string,accountEnabled:bool,contactId:int,contactName:string,contactKind:string,contactActive:bool,createdBy:string,createdAt:int}>} */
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

    /** @return array{grants:list<array{id:int,uid:string,displayName:string,accountEnabled:bool,contactId:int,contactName:string,contactKind:string,contactActive:bool,createdBy:string,createdAt:int}>} */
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
     * @return array{documents:list<array{id:int,kind:string,number:string,status:string,currency:string,issueOn:string,dueOn:string,totalMinor:int,paidMinor:int,remainingMinor:int,currencyPrecision:?int,pdfVersion:?int}>}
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
        $rows = $q->executeQuery()->fetchAllAssociative();
        $versions = $this->pdfs->portalVersions($spaceId, array_column(array_filter($rows,
            static fn(array $r): bool => $r['kind'] === 'invoice'), 'status', 'id'));
        foreach ($rows as $r) {
            $total = (int)$r['total_minor'];
            $paid = (int)$r['paid_minor'];
            $out[] = ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'number' => (string)$r['number'],
                'status' => (string)$r['status'], 'currency' => (string)$r['currency'],
                'issueOn' => (string)$r['issue_on'], 'dueOn' => (string)$r['due_on'], 'totalMinor' => $total,
                'paidMinor' => $paid, 'remainingMinor' => $r['status'] === 'cancelled' ? 0 : max(0, $total - $paid),
                'currencyPrecision' => self::precision((string)$r['currency']),
                'pdfVersion' => $versions[(int)$r['id']] ?? null];
        }
        return ['documents' => $out];
    }

    /**
     * The latest PDF the finance team made of a sales invoice of the granted contact.
     *
     * @return array{content:string,name:string}
     */
    public function pdf(int $spaceId, int $contactId, int $documentId): array {
        $this->requireDocument($spaceId, $contactId, $documentId);
        $q = $this->db->getQueryBuilder();
        $q->select('number', 'status', 'kind')->from('lfi_invoices')
            ->where($q->expr()->eq('id', $q->createNamedParameter($documentId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false || $row['kind'] !== 'invoice') {
            throw new DomainException('invoice_pdf_not_found');
        }
        return $this->pdfs->portalDownload($spaceId, $documentId, (string)$row['number'], (string)$row['status']);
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

    /**
     * Files linked to a document of the granted contact (active original evidence only).
     *
     * @return array{downloadable:bool,files:list<array{evidenceId:string,name:?string,createdAt:int}>}
     */
    public function files(int $spaceId, int $contactId, int $documentId): array {
        $this->requireDocument($spaceId, $contactId, $documentId);
        $reader = $this->reader();
        $folder = null;
        if ($reader !== null) {
            try {
                $folder = $this->root->getUserFolder($reader);
            } catch (\Throwable) {
                $folder = null;
            }
        }
        $q = $this->db->getQueryBuilder();
        $q->select('evidence_id', 'file_id', 'created_at')->from('lf_evidence')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('subject_type', $q->createNamedParameter('document')))
            ->andWhere($q->expr()->eq('subject_id', $q->createNamedParameter('invoice:' . $documentId)))
            ->andWhere($q->expr()->eq('state', $q->createNamedParameter('active')))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter(EvidenceReference::ORIGINAL)))
            ->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC');
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $name = null;
            try {
                $name = $folder?->getFirstNodeById((int)$r['file_id'])?->getName();
            } catch (\Throwable) {
                $name = null;
            }
            $out[] = ['evidenceId' => (string)$r['evidence_id'], 'name' => $name, 'createdAt' => (int)$r['created_at'],
                'review' => null];
        }
        // Files sent through the portal carry their review state (pending or accepted; a rejected file is revoked).
        if ($out !== []) {
            $u = $this->db->getQueryBuilder();
            $u->select('evidence_id', 'status')->from('lf_portal_uploads')
                ->where($u->expr()->eq('space_id', $u->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($u->expr()->eq('invoice_id', $u->createNamedParameter($documentId, IQueryBuilder::PARAM_INT)));
            $review = [];
            foreach ($u->executeQuery()->fetchAllAssociative() as $row) {
                $review[(string)$row['evidence_id']] = (string)$row['status'];
            }
            foreach ($out as $i => $file) {
                $out[$i]['review'] = $review[$file['evidenceId']] ?? null;
            }
        }
        return ['downloadable' => $folder !== null, 'files' => $out];
    }

    /**
     * The bytes of one file of a document of the granted contact, read through the technical identity, with
     * the same hash, version and revocation checks as a member download. The grant and the document are
     * re-checked at every point where a member download re-checks the workspace capability.
     *
     * @return array{content:string,name:string}
     */
    public function download(int $spaceId, int $contactId, int $documentId, string $evidenceId): array {
        $authorize = fn() => $this->requireDocument($spaceId, $contactId, $documentId);
        $authorize();
        $reader = $this->reader();
        if ($reader === null) {
            throw new DomainException('portal_files_unavailable');
        }
        $result = $this->evidence->downloadForPortal($spaceId, $evidenceId, 'document', 'invoice:' . $documentId,
            $reader, $authorize);
        $name = null;
        try {
            $q = $this->db->getQueryBuilder();
            $q->select('file_id')->from('lf_evidence')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('evidence_id', $q->createNamedParameter($evidenceId)));
            $fileId = $q->executeQuery()->fetchOne();
            $name = $fileId === false ? null : $this->root->getUserFolder($reader)->getFirstNodeById((int)$fileId)?->getName();
        } catch (\Throwable) {
            $name = null;
        }
        return ['content' => $result['content'], 'name' => $name ?? $result['name']];
    }

    /**
     * A file the portal account sends for a document of its granted contact (not a cancelled one), written by
     * the technical identity at the portal_upload layout path, linked to the document and kept waiting for the
     * finance team's review.
     *
     * @return array{upload:array{id:int,evidenceId:string,status:string,createdAt:int}}
     */
    public function upload(int $spaceId, int $contactId, int $documentId, string $originalName, string $content): array {
        $authorize = fn() => $this->requireDocument($spaceId, $contactId, $documentId, true);
        $authorize();
        $writer = $this->reader();
        if ($writer === null) {
            throw new DomainException('portal_files_unavailable');
        }
        // A document waits for at most MAX_PENDING files: the folder and the review queue stay bounded. Checked
        // here so a full queue writes nothing, and again under the document lock before anything commits.
        $this->requirePendingRoom($spaceId, $documentId);
        $uid = $this->access->uid();
        $row = null;
        // The evidence link and its review row commit together: a failure (or a crash) before the commit leaves
        // neither, so no linked file can stay outside the review queue. A failure before the commit also deletes
        // the file just written; once the link has committed the file is referenced and is never deleted (the
        // link answers a committed upload without throwing). A crash after the write but before the commit can
        // only leave an unlinked file. Both hooks run inside the link's write transaction, which reads no file
        // content.
        $begin = function () use ($spaceId, $documentId): void {
            // First statement of the transaction: concurrent uploads for the same document queue here, and the
            // count sees every review row committed by an upload that was waited for.
            $this->lockDocument($spaceId, $documentId);
            $this->requirePendingRoom($spaceId, $documentId);
        };
        $record = function (string $evidenceId) use ($spaceId, $documentId, $uid, &$row): void {
            $i = $this->db->getQueryBuilder();
            $i->insert('lf_portal_uploads')->values([
                'space_id' => $i->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'invoice_id' => $i->createNamedParameter($documentId, IQueryBuilder::PARAM_INT),
                'evidence_id' => $i->createNamedParameter($evidenceId),
                'uid' => $i->createNamedParameter($uid),
                'status' => $i->createNamedParameter('pending'),
                'created_at' => $i->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            $row = $this->uploadRow($spaceId, null, $evidenceId);
            if ($row === null) {
                throw new DomainException('file_write_failed');
            }
        };
        $stored = $this->files->storeForPortal($spaceId, $documentId, $writer, $originalName, $content, $authorize,
            $begin, $record);
        if ($row === null) {
            throw new DomainException('file_write_failed');
        }
        return ['upload' => ['id' => (int)$row['id'], 'evidenceId' => (string)$stored['evidence']['evidenceId'],
            'status' => (string)$row['status'], 'createdAt' => (int)$row['created_at']]];
    }

    /**
     * Files sent through the portal, newest first, for members who read evidence.
     *
     * @return array{uploads:list<array{id:int,documentId:int,documentNumber:string,contactId:int,contactName:string,evidenceId:string,uid:string,displayName:string,status:string,createdAt:int,reviewedBy:?string,reviewedAt:?int}>}
     */
    public function uploads(int $spaceId, ?string $status): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.read');
        if ($status !== null && !in_array($status, ['pending', 'accepted', 'rejected'], true)) {
            throw new DomainException('invalid_portal_upload_status');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('u.id', 'u.invoice_id', 'u.evidence_id', 'u.uid', 'u.status', 'u.created_at', 'u.reviewed_by',
            'u.reviewed_at', 'i.number', 'i.contact_id', 'c.name')
            ->from('lf_portal_uploads', 'u')
            ->innerJoin('u', 'lfi_invoices', 'i', $q->expr()->andX(
                $q->expr()->eq('i.id', 'u.invoice_id'), $q->expr()->eq('i.space_id', 'u.space_id')))
            ->leftJoin('i', 'lf_contacts', 'c', $q->expr()->andX(
                $q->expr()->eq('c.id', 'i.contact_id'), $q->expr()->eq('c.space_id', 'i.space_id')))
            ->where($q->expr()->eq('u.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('u.created_at', 'DESC')->addOrderBy('u.id', 'DESC')->setMaxResults(200);
        if ($status !== null) {
            $q->andWhere($q->expr()->eq('u.status', $q->createNamedParameter($status)));
        }
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $out[] = ['id' => (int)$r['id'], 'documentId' => (int)$r['invoice_id'], 'documentNumber' => (string)$r['number'],
                'contactId' => (int)$r['contact_id'], 'contactName' => (string)($r['name'] ?? ''),
                'evidenceId' => (string)$r['evidence_id'], 'uid' => (string)$r['uid'],
                'displayName' => $this->users->getDisplayName((string)$r['uid']) ?? (string)$r['uid'],
                'status' => (string)$r['status'], 'createdAt' => (int)$r['created_at'],
                'reviewedBy' => $r['reviewed_by'] === null ? null : (string)$r['reviewed_by'],
                'reviewedAt' => $r['reviewed_at'] === null ? null : (int)$r['reviewed_at']];
        }
        return ['uploads' => $out];
    }

    /**
     * Accept or reject a pending file sent through the portal. Rejecting revokes its evidence link (the file stays
     * in the folder for the record); a decided file cannot be decided again.
     *
     * @return array{uploads:list<array<string,mixed>>}
     */
    public function review(int $spaceId, int $uploadId, string $decision): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.revoke');
        $status = match ($decision) {
            'accept' => 'accepted',
            'reject' => 'rejected',
            default => throw new DomainException('invalid_portal_upload_decision'),
        };
        $row = $this->uploadRow($spaceId, $uploadId, null);
        if ($row === null) {
            throw new DomainException('portal_upload_not_found');
        }
        // The decision and the revocation commit together: a failed revocation leaves the file pending.
        $this->db->beginTransaction();
        try {
            $this->decide($spaceId, $uploadId, $status, (string)$row['evidence_id']);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->uploads($spaceId, null);
    }

    private function decide(int $spaceId, int $uploadId, string $status, string $evidenceId): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lf_portal_uploads')
            ->set('status', $q->createNamedParameter($status))
            ->set('reviewed_by', $q->createNamedParameter($this->access->uid()))
            ->set('reviewed_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($uploadId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter('pending')));
        // Only the request that moves it out of pending decides it.
        if ($q->executeStatement() !== 1) {
            throw new DomainException('portal_upload_decided');
        }
        if ($status === 'accepted') {
            // A file whose link a member already revoked cannot be accepted (the decision rolls back). The evidence
            // row is read with its lock (SELECT ... FOR UPDATE; on SQLite the update above already holds the
            // database write lock), so a concurrent revocation either committed first and is seen here, or waits
            // for this decision and revokes an accepted file.
            $e = $this->db->getQueryBuilder();
            $e->select('state')->from('lf_evidence')
                ->where($e->expr()->eq('space_id', $e->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($e->expr()->eq('evidence_id', $e->createNamedParameter($evidenceId)));
            if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
                $e->forUpdate();
            }
            if ($e->executeQuery()->fetchOne() !== 'active') {
                throw new DomainException('portal_upload_withdrawn');
            }
        }
        if ($status === 'rejected') {
            $this->evidence->revoke($spaceId, $evidenceId);
        }
    }

    private function requirePendingRoom(int $spaceId, int $documentId): void {
        $c = $this->db->getQueryBuilder();
        $c->select($c->func()->count('*'))->from('lf_portal_uploads')
            ->where($c->expr()->eq('space_id', $c->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($c->expr()->eq('invoice_id', $c->createNamedParameter($documentId, IQueryBuilder::PARAM_INT)))
            ->andWhere($c->expr()->eq('status', $c->createNamedParameter('pending')));
        if ((int)$c->executeQuery()->fetchOne() >= self::MAX_PENDING) {
            throw new DomainException('portal_upload_limit');
        }
    }

    /**
     * Row lock on the document for the current transaction: a same-value update (as the workspace lock in
     * EvidenceService), which takes the exclusive row lock on PostgreSQL, MySQL and MariaDB and the database
     * write lock on SQLite, so no FOR UPDATE support is needed. The link step re-checks the grant and the
     * document after the lock, so a document cancelled meanwhile refuses the upload.
     */
    private function lockDocument(int $spaceId, int $documentId): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_invoices')->set('id', 'id')
            ->where($q->expr()->eq('id', $q->createNamedParameter($documentId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
    }

    /** @return ?array<string,mixed> */
    private function uploadRow(int $spaceId, ?int $uploadId, ?string $evidenceId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'evidence_id', 'status', 'created_at')->from('lf_portal_uploads')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if ($uploadId !== null) {
            $q->andWhere($q->expr()->eq('id', $q->createNamedParameter($uploadId, IQueryBuilder::PARAM_INT)));
        }
        if ($evidenceId !== null) {
            $q->andWhere($q->expr()->eq('evidence_id', $q->createNamedParameter($evidenceId)));
        }
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /** A document of the granted contact that the portal shows (issued statuses only). */
    private function requireDocument(int $spaceId, int $contactId, int $documentId, bool $forUpload = false): void {
        $this->requireGrant($spaceId, $contactId);
        $q = $this->db->getQueryBuilder();
        $q->select('status')->from('lfi_invoices')
            ->where($q->expr()->eq('id', $q->createNamedParameter($documentId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(self::VISIBLE_STATUSES,
                IQueryBuilder::PARAM_STR_ARRAY)));
        $status = $q->executeQuery()->fetchOne();
        if ($status === false) {
            throw new DomainException('portal_document_not_found');
        }
        if ($forUpload && $status === 'cancelled') {
            throw new DomainException('portal_document_closed');
        }
    }

    /** The configured technical identity, when it names an existing, enabled account. */
    private function reader(): ?string {
        $uid = trim($this->appConfig->getValueString('librefinance', self::FILE_READER_KEY, ''));
        if ($uid === '') {
            return null;
        }
        // A disabled account is no reader: the portal behaves as if none were configured.
        $user = $this->users->get($uid);
        return $user !== null && $user->isEnabled() ? $user->getUID() : null;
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

    /** @return list<array{id:int,uid:string,displayName:string,accountEnabled:bool,contactId:int,contactName:string,contactKind:string,contactActive:bool,createdBy:string,createdAt:int}> */
    private function grantRows(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('g.id', 'g.uid', 'g.contact_id', 'c.name AS contact_name', 'c.kind AS contact_kind',
            'c.active AS contact_active', 'g.created_by', 'g.created_at')
            ->from('lf_portal_grants', 'g')
            ->innerJoin('g', 'lf_contacts', 'c', 'c.id = g.contact_id AND c.space_id = g.space_id')
            ->where($q->expr()->eq('g.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('c.name')->addOrderBy('g.uid')->addOrderBy('g.id');
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $uid = (string)$r['uid'];
            $out[] = ['id' => (int)$r['id'], 'uid' => $uid,
                'displayName' => $this->users->getDisplayName($uid) ?? $uid,
                'accountEnabled' => $this->users->get($uid)?->isEnabled() ?? false,
                'contactId' => (int)$r['contact_id'], 'contactName' => (string)$r['contact_name'],
                'contactKind' => (string)$r['contact_kind'], 'contactActive' => (bool)$r['contact_active'],
                'createdBy' => (string)$r['created_by'], 'createdAt' => (int)$r['created_at']];
        }
        return $out;
    }
}
