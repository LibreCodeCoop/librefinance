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
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * Where a workspace writes its files in Nextcloud: per file kind, a path template (PathTemplate) and a
 * root folder. A kind without a saved row uses the built-in default (today's layout, lowest impact) and
 * has no root folder yet. A template change applies to files written afterwards only: links point to
 * files, never to paths, so nothing already written moves.
 *
 * The root folder is chosen by the person configuring, through their own Nextcloud access: it must be a
 * folder they can see and create files in. This never widens anyone's access to it.
 */
final class FileLayoutService {
    public const KINDS = ['receipt', 'supplier_document', 'nfse', 'portal_upload', 'sales_invoice'];
    public const DEFAULTS = [
        'receipt' => '{year}_Comprovantes de Pagamento/{month} - {month_name}/{number} - {description}_{yyyymm}_CP',
        'supplier_document' => '{year}_Comprovantes de Pagamento/{month} - {month_name}/{number} - {description}_{yyyymm}',
        'nfse' => '{year}_Comprovantes de Pagamento/{month} - {month_name}/NFSe/{nfse_number}',
        // Files sent through the portal, waiting for review, next to the month's receipts.
        'portal_upload' => '{year}_Comprovantes de Pagamento/{month} - {month_name}/Portal/{document_number} - {contact?cliente}_{yyyymmdd}',
        // PDF of a sales invoice; {number} is its version (v1, v2...).
        'sales_invoice' => '{year}_Faturas/{month} - {month_name}/{document_number} - {contact?cliente} - {number}',
    ];
    /** Values every record of a kind has, besides its date. */
    private const GUARANTEED = ['receipt' => ['number'], 'supplier_document' => [], 'nfse' => ['nfse_number'],
        'portal_upload' => ['document_number'], 'sales_invoice' => ['document_number', 'number']];
    /** Example values for a preview without a record: synthetic, clearly not real. */
    public const EXAMPLE = ['date' => '2026-11-05', 'number' => '343', 'document_number' => 'NF 1234',
        'description' => 'Exemplo', 'category' => 'Impostos', 'contact' => 'Fornecedor Exemplo',
        'contact_tax_id' => '00.000.000/0001-00', 'bank_account' => 'Banco', 'kind' => 'comprovante',
        'space' => 'Espaco', 'cnpj' => '00.000.000/0001-00', 'nfse_number' => '2026000123',
        'chave_acesso' => '00000000000000000000000000000000000000000000000000', 'rps_number' => '123',
        'customer_name' => 'Cliente Exemplo', 'customer_tax_id' => '000.000.000-00'];

    public function __construct(
        private AccessService $access,
        private IDBConnection $db,
        private IUserSession $session,
        private IRootFolder $root,
    ) {}

    /** @return array{layouts:list<array{kind:string,template:string,isDefault:bool,rootFileId:?int,rootPath:?string}>} */
    public function settings(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        return $this->view($spaceId);
    }

    /**
     * Save one kind's template and, when given, its root folder (a folder the caller can create files in).
     *
     * @return array{layouts:list<array{kind:string,template:string,isDefault:bool,rootFileId:?int,rootPath:?string}>}
     */
    public function configure(int $spaceId, string $kind, string $template, ?int $rootFileId): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.configure');
        self::requireKind($kind);
        PathTemplate::validate($template);
        // A file name must survive a record that has only what every record of this kind has (its date and,
        // for receipts and NFS-e, their number): optional values alone may vanish.
        PathTemplate::render($template, self::EXAMPLE);
        PathTemplate::render($template, ['date' => self::EXAMPLE['date']] + array_intersect_key(self::EXAMPLE,
            array_flip(self::GUARANTEED[$kind])));
        $uid = $this->uid();
        if ($rootFileId !== null) {
            $this->requireWritableFolder($uid, $rootFileId);
        }
        // A row per (space, kind) is created once; concurrent first saves meet at the same row (last one wins).
        $this->db->insertIgnoreConflict('lf_file_layouts', ['space_id' => $spaceId, 'kind' => $kind,
            'template' => self::DEFAULTS[$kind], 'updated_by' => $uid, 'updated_at' => time()]);
        $q = $this->db->getQueryBuilder();
        $q->update('lf_file_layouts')
            ->set('template', $q->createNamedParameter($template))
            ->set('updated_by', $q->createNamedParameter($uid))
            ->set('updated_at', $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)));
        if ($rootFileId !== null) {
            $q->set('root_file_id', $q->createNamedParameter($rootFileId, IQueryBuilder::PARAM_INT));
        }
        $q->executeStatement();
        return $this->view($spaceId);
    }

    /**
     * The path a file of this kind would get, without touching any file: the saved (or given) template with
     * the given values, or with synthetic example values when none are given.
     *
     * @param array<string,mixed> $values placeholder values and 'date' (YYYY-MM-DD)
     * @return array{kind:string,template:string,segments:list<string>,path:string,example:bool}
     */
    public function preview(int $spaceId, string $kind, ?string $template, array $values): array {
        $this->access->requireFinancialCapability($spaceId, 'ledger.read');
        self::requireKind($kind);
        $template ??= $this->template($spaceId, $kind);
        $allowed = [...PathTemplate::FIELD_PLACEHOLDERS, 'date'];
        foreach ($values as $name => $value) {
            if (!in_array($name, $allowed, true) || (!is_string($value) && $value !== null)
                || (is_string($value) && mb_strlen($value) > 255)) {
                throw new DomainException('invalid_file_values');
            }
        }
        $example = $values === [];
        $segments = PathTemplate::render($template, $example ? self::EXAMPLE : $values);
        return ['kind' => $kind, 'template' => $template, 'segments' => $segments,
            'path' => implode('/', $segments), 'example' => $example];
    }

    /** The template in force for a kind (saved, else the default). */
    public function template(int $spaceId, string $kind): string {
        self::requireKind($kind);
        return $this->row($spaceId, $kind)['template'] ?? self::DEFAULTS[$kind];
    }

    /**
     * Template and root folder in force for a kind, for a writer that has already checked its own
     * capability. The root is null until someone configures it.
     *
     * @return array{template:string,rootFileId:?int}
     */
    public function target(int $spaceId, string $kind): array {
        self::requireKind($kind);
        $row = $this->row($spaceId, $kind);
        return ['template' => $row['template'] ?? self::DEFAULTS[$kind], 'rootFileId' => $row['root_file_id'] ?? null];
    }

    /** @return array{layouts:list<array{kind:string,template:string,isDefault:bool,rootFileId:?int,rootPath:?string}>} */
    private function view(int $spaceId): array {
        $uid = $this->session->getUser()?->getUID();
        $out = [];
        foreach (self::KINDS as $kind) {
            $row = $this->row($spaceId, $kind);
            $rootFileId = isset($row['root_file_id']) ? (int)$row['root_file_id'] : null;
            $out[] = ['kind' => $kind, 'template' => $row['template'] ?? self::DEFAULTS[$kind],
                'isDefault' => $row === null, 'rootFileId' => $rootFileId,
                // Shown only when the reader can see the folder themselves; the id alone reveals no name.
                'rootPath' => $rootFileId !== null && $uid !== null ? $this->visiblePath($uid, $rootFileId) : null];
        }
        return ['layouts' => $out];
    }

    /** @return ?array{template:string,root_file_id:?int} */
    private function row(int $spaceId, string $kind): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('template', 'root_file_id')->from('lf_file_layouts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)));
        $result = $q->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return null;
        }
        return ['template' => (string)$row['template'],
            'root_file_id' => $row['root_file_id'] === null ? null : (int)$row['root_file_id']];
    }

    private function requireWritableFolder(string $uid, int $fileId): void {
        if ($fileId < 1) {
            throw new DomainException('invalid_file_root');
        }
        try {
            $node = $this->root->getUserFolder($uid)->getFirstNodeById($fileId);
        } catch (\Throwable) {
            $node = null; // no home folder or no access: the same answer as any other unusable id
        }
        if (!$node instanceof Folder || !$node->isCreatable()) {
            throw new DomainException('invalid_file_root');
        }
    }

    private function visiblePath(string $uid, int $fileId): ?string {
        try {
            $folder = $this->root->getUserFolder($uid);
            $node = $folder->getFirstNodeById($fileId);
            return $node === null ? null : $folder->getRelativePath($node->getPath());
        } catch (\Throwable) {
            return null;
        }
    }

    private static function requireKind(string $kind): void {
        if (!in_array($kind, self::KINDS, true)) {
            throw new DomainException('invalid_file_kind');
        }
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
