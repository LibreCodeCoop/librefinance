<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Documents;

use DomainException;
use OCA\LibreFinance\Service\LogoStore;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IAppData;
use OCP\Files\GenericFileException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IDBConnection;

/**
 * Who issued an invoice, as it was on that day: the workspace's own company data and logo, copied once and
 * never changed, next to the customer's lfi_party_snapshots. Callers check access first.
 */
final class IssuerSnapshotService {
    public const WITH_ISSUE = 'issue';
    public const WITH_FIRST_PDF = 'first_pdf';
    private const COMPANY_COLUMNS = ['legal_name', 'trade_name', 'country', 'tax_id', 'municipal_registration',
        'state_registration', 'contact_email', 'contact_phone', 'website', 'address_line1', 'address_line2', 'city',
        'region', 'postal_code'];

    public function __construct(
        private IDBConnection $db,
        private WriteService $writer,
        private DocumentSettingsService $settings,
        private LogoStore $logos,
        private IAppData $appData,
    ) {}

    /** The stored snapshot of an invoice, or null. @return ?array<string,mixed> */
    public function find(int $spaceId, int $invoiceId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('identity', 'captured_with', 'created_at')->from('lfi_issuer_snapshots')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : json_decode((string)$row['identity'], true, 8, JSON_THROW_ON_ERROR)
            + ['capturedWith' => (string)$row['captured_with'], 'capturedAt' => (int)$row['created_at']];
    }

    /**
     * Copy the current issuer to the invoice, once. Without an issuer to copy (no company, or several and none
     * chosen in the document settings) nothing is stored and null is returned.
     *
     * @return ?array<string,mixed>
     */
    public function capture(int $spaceId, int $invoiceId, string $with, string $uid): ?array {
        $stored = $this->find($spaceId, $invoiceId);
        if ($stored !== null) {
            return $stored;
        }
        $identity = $this->current($spaceId);
        if ($identity === null) {
            return null;
        }
        try {
            $this->writer->insert('lfi_issuer_snapshots', ['space_id' => $spaceId, 'invoice_id' => $invoiceId,
                'identity' => json_encode($identity, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'captured_with' => $with,
                'created_by' => $uid, 'created_at' => time()]);
        } catch (DbException $e) {
            if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            throw new DomainException('invoice_concurrent_change', previous: $e);
        }
        return $this->find($spaceId, $invoiceId);
    }

    /** The issuer as it is now, for a draft preview. @return ?array<string,mixed> */
    public function current(int $spaceId): ?array {
        $chosen = $this->settings->read($spaceId)['companyId'];
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'logo_version', ...self::COMPANY_COLUMNS)->from('lf_companies')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->setMaxResults(2);
        if ($chosen !== null) {
            $q->andWhere($q->expr()->eq('id', $q->createNamedParameter($chosen, IQueryBuilder::PARAM_INT)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        if (count($rows) !== 1) {
            return null;
        }
        $row = $rows[0];
        return self::identity($row) + ['companyId' => (int)$row['id'],
            'logo' => $row['logo_version'] === null ? null : $this->keepLogo($spaceId, (int)$row['id'])];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    public static function identity(array $row): array {
        $get = static fn(string $column): ?string => ($row[$column] ?? null) === null || $row[$column] === '' ? null : (string)$row[$column];
        return ['name' => (string)$row['legal_name'],
            'tradeName' => $get('trade_name') === $row['legal_name'] ? null : $get('trade_name'), 'taxId' => $get('tax_id'),
            'municipalRegistration' => $get('municipal_registration'), 'stateRegistration' => $get('state_registration'),
            'address' => self::addressLines($get('address_line1'), $get('address_line2'), $get('city'), $get('region'),
                $get('postal_code'), $get('country')),
            'contact' => array_values(array_filter([$get('contact_email'), $get('contact_phone'), $get('website')]))];
    }

    /** @return list<string> */
    public static function addressLines(?string $line1, ?string $line2, ?string $city, ?string $region,
        ?string $postalCode, ?string $country): array {
        $place = implode(' - ', array_filter([$city, $region]));
        return array_values(array_filter([$line1, $line2, implode(', ', array_filter([$place, $postalCode, $country]))],
            static fn(?string $line): bool => $line !== null && $line !== ''));
    }

    /** A logo kept for documents as a data: URI, or null when it is gone or was never set. */
    public function logoDataUri(int $spaceId, ?string $hash): ?string {
        if ($hash === null || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
            return null;
        }
        try {
            $content = $this->appData->getFolder('document-logos-' . $spaceId)->getFile($hash)->getContent();
        } catch (NotFoundException) {
            return null;
        }
        return hash_equals($hash, hash('sha256', $content)) ? 'data:image/png;base64,' . base64_encode($content) : null;
    }

    /** Keeps the logo under the hash of its bytes, so replacing it never changes issued documents. */
    private function keepLogo(int $spaceId, int $companyId): ?string {
        try {
            $png = self::toPng($this->logos->read(LogoStore::COMPANY, $spaceId, $companyId)['content']);
        } catch (DomainException) {
            return null; // the image is gone or no longer readable
        }
        if ($png === null) {
            return null;
        }
        $hash = hash('sha256', $png);
        try {
            try {
                $folder = $this->appData->getFolder('document-logos-' . $spaceId);
            } catch (NotFoundException) {
                $folder = $this->appData->newFolder('document-logos-' . $spaceId);
            }
            if (!$folder->fileExists($hash)) {
                $folder->newFile($hash, $png);
            }
        } catch (NotPermittedException | GenericFileException) {
            return null; // a document without its image is better than an invoice that cannot be issued
        }
        return $hash;
    }

    /** One plain opaque PNG for any accepted logo (PNG, JPEG or WebP), at most 600 pixels wide. */
    private static function toPng(string $content): ?string {
        $image = function_exists('imagecreatefromstring') ? @imagecreatefromstring($content) : false;
        if ($image === false) {
            return null;
        }
        $width = min(600, imagesx($image));
        $height = max(1, (int)round(imagesy($image) * $width / imagesx($image)));
        $flat = imagecreatetruecolor($width, $height);
        imagefill($flat, 0, 0, (int)imagecolorallocate($flat, 255, 255, 255));
        imagecopyresampled($flat, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        ob_start();
        imagepng($flat);
        $png = ob_get_clean();
        return is_string($png) && $png !== '' ? $png : null;
    }
}
