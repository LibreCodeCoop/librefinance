<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Files\PathTemplate;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\ForbiddenException;
use OCP\Files\InvalidPathException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Store an uploaded file where the workspace's file layout says, then link it as evidence of its record.
 *
 * The file is written as the person uploading, through their own Nextcloud access to the configured root
 * folder: nobody gains access to anything by uploading. The path comes only from the record (date, numbers,
 * names) and the kind's template; an existing file is never overwritten, a second file with the same name
 * gets " (2)", " (3)"... If the link is refused, the file just written is removed again.
 *
 * Records:
 * - receipt: a posted journal (subject movement / journal:<id>) that has a receipt number;
 * - supplier_document: a purchase document (subject document / invoice:<id> of kind bill).
 * NFS-e files are never uploaded here: the NFS-e module writes them through storeGenerated().
 * Files a portal account sends (portal_upload) are written by storeForPortal() through the technical identity.
 */
final class FileStoreService {
    public const KINDS = ['receipt', 'supplier_document'];
    /** Kinds written by extension modules, with the placeholders each may fill. */
    public const GENERATED_VALUES = ['nfse' => ['date', 'nfse_number', 'chave_acesso', 'rps_number', 'cnpj',
        'customer_name', 'customer_tax_id', 'description']];
    /** File types a portal account may send. */
    public const PORTAL_EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'xml'];
    /** File extensions each generated kind may have. */
    public const GENERATED_EXTENSIONS = ['nfse' => ['xml', 'pdf']];
    private const MAX_COLLISIONS = 100;

    public function __construct(
        private AccessService $access,
        private IDBConnection $db,
        private IRootFolder $root,
        private FileLayoutService $layouts,
        private ReceiptNumberService $receipts,
        private EvidenceService $evidence,
        private ILockingProvider $locks,
        private BusinessClock $clock,
    ) {}

    /**
     * @return array{path:string,evidence:array<string,mixed>}
     */
    public function store(int $spaceId, string $kind, string $subjectType, string $subjectId,
        string $originalName, string $content, ?string $description = null): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        $uid = $this->access->uid();
        if (!in_array($kind, self::KINDS, true)) {
            throw new DomainException('invalid_file_kind');
        }
        if ($content === '') {
            throw new DomainException('file_empty');
        }
        if (strlen($content) > EvidenceService::MAX_BYTES) {
            throw new DomainException('evidence_too_large');
        }
        if ($description !== null && (mb_strlen($description) > 120 || preg_match('/[\p{Cc}]/u', $description) === 1)) {
            throw new DomainException('invalid_file_values');
        }
        $values = $kind === 'receipt'
            ? $this->receiptValues($spaceId, $subjectType, $subjectId)
            : $this->supplierValues($spaceId, $subjectType, $subjectId);
        if ($description !== null && trim($description) !== '') {
            $values['description'] = $description;
        }
        return $this->writeAndLink($spaceId, $uid, $kind, $subjectType, $subjectId, $values,
            self::extension($originalName), $content);
    }

    /**
     * Store a file an extension module generated (today: the NFS-e XML and printable PDF) where the kind's
     * layout says, written as the person whose action produced it, and link it as evidence of the module's
     * own record. The module passes the placeholder values; only the kind's own placeholders are accepted.
     *
     * @param array<string,?string> $values
     * @return array{path:string,evidence:array<string,mixed>}
     */
    public function storeGenerated(int $spaceId, string $kind, string $subjectType, string $subjectId,
        array $values, string $extension, string $content): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        $uid = $this->access->uid();
        $allowed = self::GENERATED_VALUES[$kind] ?? null;
        if ($allowed === null) {
            throw new DomainException('invalid_file_kind');
        }
        if (!in_array($extension, self::GENERATED_EXTENSIONS[$kind] ?? [], true)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$/D', $subjectId) !== 1) {
            throw new DomainException('invalid_file_values');
        }
        if ($content === '') {
            throw new DomainException('file_empty');
        }
        if (strlen($content) > EvidenceService::MAX_BYTES) {
            throw new DomainException('evidence_too_large');
        }
        $clean = ['kind' => $kind];
        foreach ($values as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                throw new DomainException('invalid_file_values');
            }
            if ($value === null) {
                continue;
            }
            // Valid UTF-8, one line, no invisible format characters (a right-to-left override could fake an extension).
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 255
                || preg_match('/[\p{Cc}\p{Cf}]/u', $value) !== 0) {
                throw new DomainException('invalid_file_values');
            }
            if ($key === 'date' && (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $d) !== 1
                || !checkdate((int)$d[2], (int)$d[3], (int)$d[1]))) {
                throw new DomainException('invalid_file_date');
            }
            $clean[$key] = $value;
        }
        return $this->writeAndLink($spaceId, $uid, $kind, $subjectType, $subjectId, $clean, $extension, $content);
    }

    /**
     * Store a file a portal account sent for a document of its granted contact, written by the technical identity
     * ($writerUid, who needs to create files in the root folder) at the portal_upload layout path (root: its own,
     * else the receipts root) and linked as evidence of that document. The caller has checked the portal grant
     * and the document; $authorize re-checks them wherever a member link re-checks the workspace role.
     * $begin and $record run inside the link's write transaction (see EvidenceService::linkForPortal()), so the
     * review row commits with the link or not at all; whatever they throw also deletes the written file.
     *
     * @internal
     * @param callable():void $authorize
     * @param callable():void $begin
     * @param callable(string):void $record
     * @return array{path:string,evidence:array<string,mixed>}
     */
    public function storeForPortal(int $spaceId, int $invoiceId, string $writerUid, string $originalName,
        string $content, callable $authorize, callable $begin, callable $record): array {
        $extension = self::extension($originalName);
        if (!in_array($extension, self::PORTAL_EXTENSIONS, true)) {
            throw new DomainException('invalid_file_type');
        }
        if ($content === '') {
            throw new DomainException('file_empty');
        }
        if (strlen($content) > EvidenceService::MAX_BYTES) {
            throw new DomainException('evidence_too_large');
        }
        $document = $this->document($spaceId, $invoiceId);
        if ($document === null) {
            throw new DomainException('file_subject_not_found');
        }
        // The space's day (docs/DATES.md), so a late upload never lands in tomorrow's folder.
        $today = $this->clock->today($spaceId);
        $values = ['date' => $today, 'document_number' => (string)$document['number'],
            'contact' => $document['contact'] ?? null, 'contact_tax_id' => $document['contact_tax_id'] ?? null,
            'category' => $document['category'] ?? null, 'kind' => 'enviado pelo portal'];
        $subjectId = 'invoice:' . $invoiceId;
        return $this->writeAndLink($spaceId, $writerUid, 'portal_upload', 'document', $subjectId, $values, $extension,
            $content, fn(int $fileId): array => $this->evidence->linkForPortal($spaceId, $fileId, 'document', $subjectId,
                $writerUid, $authorize, $begin, $record));
    }

    /**
     * Copy a generated PDF version of a sales invoice to the workspace's folder and link it to the invoice. The
     * caller has read the invoice and its bytes with the invoicing capability.
     *
     * @return array{path:string,evidence:array<string,mixed>}
     */
    public function storeSalesInvoice(int $spaceId, int $invoiceId, string $version, string $content): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        $document = $this->document($spaceId, $invoiceId);
        if ($document === null || $document['kind'] !== 'invoice') {
            throw new DomainException('file_subject_not_found');
        }
        return $this->writeAndLink($spaceId, $this->access->uid(), 'sales_invoice', 'document', 'invoice:' . $invoiceId,
            ['date' => (string)$document['issue_on'], 'number' => $version, 'document_number' => (string)$document['number'],
                'contact' => $document['contact'] ?? null, 'contact_tax_id' => $document['contact_tax_id'] ?? null,
                'category' => $document['category'] ?? null, 'kind' => 'fatura'], 'pdf', $content);
    }

    /**
     * @param array<string,?string> $values
     * @param ?callable(int):array<string,mixed> $link Links the written file; a member link by default.
     * @return array{path:string,evidence:array<string,mixed>}
     */
    private function writeAndLink(int $spaceId, string $uid, string $kind, string $subjectType, string $subjectId,
        array $values, string $extension, string $content, ?callable $link = null): array {
        $values['space'] = $this->spaceName($spaceId);
        $target = $this->layouts->target($spaceId, $kind);
        if ($target['rootFileId'] === null && $kind === 'portal_upload') {
            $target['rootFileId'] = $this->layouts->target($spaceId, 'receipt')['rootFileId'];
        }
        if ($target['rootFileId'] === null) {
            throw new DomainException('file_root_not_configured');
        }
        $segments = PathTemplate::render($target['template'], $values);

        try {
            $node = $this->root->getUserFolder($uid)->getFirstNodeById($target['rootFileId']);
        } catch (\Throwable) {
            $node = null;
        }
        // Readable too: a create-only drop folder would take the file but refuse the evidence link.
        if (!$node instanceof Folder || !$node->isCreatable() || !$node->isReadable()) {
            // The same answer whether the folder is gone or simply not shared with this person.
            throw new DomainException('file_root_unavailable');
        }
        $folder = $node;
        $name = array_pop($segments);
        try {
            foreach ($segments as $segment) {
                $folder = $this->subfolder($folder, $segment);
            }
            $file = $this->newFile($folder, $name, $extension, $content);
        } catch (NotPermittedException|ForbiddenException) {
            // The storage refused the write although the folder looked writable (permissions changed
            // meanwhile, or a storage-level restriction): nothing was linked.
            throw new DomainException('file_root_unavailable');
        } catch (InvalidPathException) {
            throw new DomainException('invalid_file_values');
        } catch (LockedException|StorageNotAvailableException) {
            throw new DomainException('file_write_failed');
        }
        $commits = $this->evidence->linkCommits();
        try {
            $evidence = $link === null ? $this->evidence->link($spaceId, $file->getId(), $subjectType, $subjectId)
                : $link($file->getId());
        } catch (\Throwable $e) {
            if ($this->evidence->linkCommits() !== $commits) {
                // The link (and, for a portal upload, its review row) committed before something threw: the file
                // is referenced now and stays. The failure is reported, never undone by deleting a linked file.
                throw $e;
            }
            try {
                $file->delete();
            } catch (\Throwable) {
                // Nothing else to undo: the link was never written.
            }
            throw $e;
        }
        try {
            $path = (string)$this->root->getUserFolder($uid)->getRelativePath($file->getPath());
        } catch (\Throwable) {
            // The link is done: a path that cannot be read back now is not an error of the store.
            $path = '';
        }
        return ['path' => $path, 'evidence' => $evidence];
    }

    /** @return array<string,?string> */
    private function receiptValues(int $spaceId, string $subjectType, string $subjectId): array {
        if ($subjectType !== 'movement' || preg_match('/^journal:([1-9][0-9]{0,17})$/D', $subjectId, $m) !== 1) {
            throw new DomainException('invalid_file_subject');
        }
        $journalId = (int)$m[1];
        $q = $this->db->getQueryBuilder();
        $q->select('j.effective_on', 'j.memo', 'c.name AS category')
            ->from('lf_journals', 'j')
            ->leftJoin('j', 'lf_categories', 'c', $q->expr()->andX(
                $q->expr()->eq('c.id', 'j.category_id'), $q->expr()->eq('c.space_id', 'j.space_id')))
            ->where($q->expr()->eq('j.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')));
        $journal = $this->one($q);
        if ($journal === null) {
            throw new DomainException('file_subject_not_found');
        }
        $number = $this->receipts->forJournal($spaceId, $journalId);
        if ($number === null) {
            throw new DomainException('receipt_number_missing');
        }
        $values = ['date' => (string)$journal['effective_on'], 'number' => $number,
            'description' => (string)($journal['memo'] ?? ''), 'category' => $journal['category'] ?? null,
            'kind' => 'comprovante', 'bank_account' => $this->bankAccount($spaceId, $journalId)];
        $invoiceId = $this->invoiceOfJournal($spaceId, $journalId);
        if ($invoiceId !== null) {
            $document = $this->document($spaceId, $invoiceId);
            if ($document !== null) {
                $values['document_number'] = (string)$document['number'];
                $values['contact'] = $document['contact'] ?? null;
                $values['contact_tax_id'] = $document['contact_tax_id'] ?? null;
            }
        }
        return $values;
    }

    /** @return array<string,?string> */
    private function supplierValues(int $spaceId, string $subjectType, string $subjectId): array {
        if ($subjectType !== 'document' || preg_match('/^invoice:([1-9][0-9]{0,17})$/D', $subjectId, $m) !== 1) {
            throw new DomainException('invalid_file_subject');
        }
        $invoiceId = (int)$m[1];
        $document = $this->document($spaceId, $invoiceId);
        if ($document === null || $document['kind'] !== 'bill') {
            throw new DomainException('file_subject_not_found');
        }
        $line = $this->db->getQueryBuilder();
        $line->select('description')->from('lfi_invoice_lines')
            ->where($line->expr()->eq('space_id', $line->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($line->expr()->eq('invoice_id', $line->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('line_no', 'ASC')->setMaxResults(1);
        $first = $this->one($line);
        // The number of the document's first payment, when it has one: today's folders file the bill
        // under the same sequence as its receipt.
        $journals = $this->journalsOfInvoice($spaceId, $invoiceId);
        $numbers = $journals === [] ? [] : $this->receipts->forJournals($spaceId, $journals);
        return ['date' => (string)$document['issue_on'], 'document_number' => (string)$document['number'],
            'number' => $numbers === [] ? null : (string)$numbers[min(array_keys($numbers))],
            'description' => $first === null ? null : (string)$first['description'],
            'contact' => $document['contact'] ?? null, 'contact_tax_id' => $document['contact_tax_id'] ?? null,
            'category' => $document['category'] ?? null, 'kind' => 'documento'];
    }

    /** @return ?array<string,mixed> */
    private function document(int $spaceId, int $invoiceId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('i.number', 'i.kind', 'i.issue_on', 'p.name AS contact', 'p.tax_id AS contact_tax_id', 'c.name AS category')
            ->from('lfi_invoices', 'i')
            ->leftJoin('i', 'lf_contacts', 'p', $q->expr()->andX(
                $q->expr()->eq('p.id', 'i.contact_id'), $q->expr()->eq('p.space_id', 'i.space_id')))
            ->leftJoin('i', 'lf_categories', 'c', $q->expr()->andX(
                $q->expr()->eq('c.id', 'i.category_id'), $q->expr()->eq('c.space_id', 'i.space_id')))
            ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('i.id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        return $this->one($q);
    }

    private function invoiceOfJournal(int $spaceId, int $journalId): ?int {
        // Native payments only: an imported historical payment is posted under its source key and gets
        // its files through the migration, never by guessing here.
        foreach (['lfi_allocations'] as $table) {
            $q = $this->db->getQueryBuilder();
            $q->select('invoice_id')->from($table)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
                ->orderBy('id', 'ASC')->setMaxResults(1);
            $row = $this->one($q);
            if ($row !== null) {
                return (int)$row['invoice_id'];
            }
        }
        return null;
    }

    /** @return list<int> */
    private function journalsOfInvoice(int $spaceId, int $invoiceId): array {
        $out = [];
        foreach (['lfi_allocations'] as $table) {
            $q = $this->db->getQueryBuilder();
            $q->select('journal_id')->from($table)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNotNull('journal_id'))
                ->setMaxResults(200);
            $result = $q->executeQuery();
            foreach ($result->fetchAll() as $row) {
                $out[] = (int)$row['journal_id'];
            }
            $result->closeCursor();
        }
        return array_values(array_unique($out));
    }

    private function bankAccount(int $spaceId, int $journalId): ?string {
        $q = $this->db->getQueryBuilder();
        $q->select('a.name')->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_accounts', 'a', $q->expr()->andX(
                $q->expr()->eq('a.id', 'p.account_id'), $q->expr()->eq('a.space_id', 'p.space_id')))
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.is_bank', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->orderBy('p.id', 'ASC')->setMaxResults(1);
        $row = $this->one($q);
        return $row === null ? null : (string)$row['name'];
    }

    private function spaceName(int $spaceId): ?string {
        $q = $this->db->getQueryBuilder();
        $q->select('name')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $this->one($q);
        return $row === null ? null : (string)$row['name'];
    }

    /** @return ?array<string,mixed> */
    private function one(IQueryBuilder $q): ?array {
        $result = $q->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row === false ? null : $row;
    }

    private function subfolder(Folder $parent, string $name): Folder {
        if ($parent->nodeExists($name)) {
            $node = $parent->get($name);
            if (!$node instanceof Folder) {
                throw new DomainException('file_path_conflict');
            }
            return $node;
        }
        if (!$parent->isCreatable()) {
            throw new DomainException('file_root_unavailable');
        }
        try {
            return $parent->newFolder($name);
        } catch (NotPermittedException $e) {
            // Another upload may have created it a moment ago.
            if ($parent->nodeExists($name) && ($node = $parent->get($name)) instanceof Folder) {
                return $node;
            }
            throw $e;
        }
    }

    private function newFile(Folder $folder, string $name, string $extension, string $content): File {
        if (!$folder->isCreatable()) {
            throw new DomainException('file_root_unavailable');
        }
        $suffix = $extension === '' ? '' : '.' . $extension;
        // Choosing a free name and writing it is one step per folder: Folder::newFile would replace a
        // file created by a concurrent upload between the check and the write.
        $key = 'librefinance/filestore/' . $folder->getId();
        $this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        try {
            for ($n = 1; $n <= self::MAX_COLLISIONS; $n++) {
                $candidate = ($n === 1 ? $name : $name . ' (' . $n . ')') . $suffix;
                if ($folder->nodeExists($candidate)) {
                    continue;
                }
                $file = $folder->newFile($candidate, $content);
                if (!$file instanceof File) {
                    throw new DomainException('file_write_failed');
                }
                return $file;
            }
        } finally {
            $this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
        }
        throw new DomainException('file_path_conflict');
    }

    /** Lower-case extension of the uploaded name (letters and digits, up to 10), or none. */
    private static function extension(string $originalName): string {
        $dot = strrpos($originalName, '.');
        if ($dot === false) {
            return '';
        }
        $ext = strtolower(substr($originalName, $dot + 1));
        return preg_match('/^[a-z0-9]{1,10}$/D', $ext) === 1 ? $ext : '';
    }
}
