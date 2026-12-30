<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Documents;

use DomainException;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Defaults a workspace prints on its customer documents: language, issuer, bank details, notes and footer. */
final class DocumentSettingsService {
    public const BANK_LIMITS = ['holder' => 180, 'bank' => 180, 'iban' => 42, 'account' => 60, 'swift' => 11, 'details' => 500];
    public const NOTES_LIMIT = 2000;
    public const FOOTER_LIMIT = 300;

    public function __construct(
        private IDBConnection $db,
        private AccessService $access,
        private WriteService $writer,
    ) {}

    /** @return array{language:string,companyId:?int,bank:array<string,?string>,notes:?string,footer:?string} */
    public function settings(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'invoice.read');
        return $this->read($spaceId);
    }

    /**
     * @param array<string,mixed> $input
     * @return array{language:string,companyId:?int,bank:array<string,?string>,notes:?string,footer:?string}
     */
    public function save(int $spaceId, array $input): array {
        $this->access->requireFinancialCapability($spaceId, 'workspace.configure');
        $settings = self::normalize($input);
        if ($settings['companyId'] !== null) {
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lf_companies')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($settings['companyId'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
            if ($q->executeQuery()->fetchOne() === false) {
                throw new DomainException('company_not_found');
            }
        }
        $values = ['settings' => json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'updated_by' => $this->access->uid(), 'updated_at' => time()];
        // One row per workspace: concurrent first saves meet at the same row and the last one wins.
        $this->db->insertIgnoreConflict('lfi_pdf_settings', ['space_id' => $spaceId] + $values);
        $this->writer->update('lfi_pdf_settings', $values, ['space_id' => $spaceId]);
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(),
            'action' => 'document_settings.updated', 'entity' => 'space', 'entity_id' => $spaceId, 'occurred_at' => time()]);
        return $settings;
    }

    /**
     * Settings for a caller that has already checked its own access.
     *
     * @return array{language:string,companyId:?int,bank:array<string,?string>,notes:?string,footer:?string}
     */
    public function read(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('settings')->from('lfi_pdf_settings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $stored = $q->executeQuery()->fetchOne();
        return self::normalize($stored === false ? [] : json_decode((string)$stored, true, 8, JSON_THROW_ON_ERROR));
    }

    /** Language chosen for one customer, null for the workspace's. */
    public function contactLanguage(int $spaceId, int $contactId): ?string {
        $q = $this->db->getQueryBuilder();
        $q->select('document_language')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $language = $q->executeQuery()->fetchOne();
        return is_string($language) && in_array($language, DocumentText::LANGUAGES, true) ? $language : null;
    }

    /** @return array{contactId:int,language:?string} */
    public function saveContactLanguage(int $spaceId, int $contactId, ?string $language): array {
        $this->access->requireFinancialCapability($spaceId, 'contacts.manage');
        if ($language !== null) {
            DocumentText::requireLanguage($language);
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException('contact_not_found');
        }
        $this->writer->update('lf_contacts', ['document_language' => $language], ['id' => $contactId, 'space_id' => $spaceId]);
        return ['contactId' => $contactId, 'language' => $language];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{language:string,companyId:?int,bank:array<string,?string>,notes:?string,footer:?string}
     */
    public static function normalize(array $input): array {
        $bankInput = $input['bank'] ?? [];
        $company = $input['companyId'] ?? null;
        if (array_diff(array_keys($input), ['language', 'companyId', 'bank', 'notes', 'footer']) !== []
            || !is_array($bankInput) || array_diff(array_keys($bankInput), array_keys(self::BANK_LIMITS)) !== []
            || ($company !== null && (!is_int($company) || $company < 1)) || !is_string($input['language'] ?? 'pt_BR')) {
            throw new DomainException('invalid_document_settings');
        }
        $bank = [];
        foreach (self::BANK_LIMITS as $field => $limit) {
            $bank[$field] = self::text($bankInput[$field] ?? null, $limit, $field === 'details');
        }
        if ($bank['iban'] !== null) {
            $iban = strtoupper(str_replace(' ', '', $bank['iban']));
            if (!self::validIban($iban)) {
                throw new DomainException('invalid_document_iban');
            }
            $bank['iban'] = trim(chunk_split($iban, 4, ' '));
        }
        if ($bank['swift'] !== null) {
            $bank['swift'] = strtoupper($bank['swift']);
            if (preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/D', $bank['swift']) !== 1) {
                throw new DomainException('invalid_document_swift');
            }
        }
        return ['language' => DocumentText::requireLanguage($input['language'] ?? 'pt_BR'), 'companyId' => $company,
            'bank' => $bank, 'notes' => self::text($input['notes'] ?? null, self::NOTES_LIMIT, true),
            'footer' => self::text($input['footer'] ?? null, self::FOOTER_LIMIT, true)];
    }

    /** Trimmed bounded text without control characters; empty is null. */
    public static function text(mixed $value, int $limit, bool $lines): ?string {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new DomainException('invalid_document_text');
        }
        $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
        if (mb_strlen($value) > $limit || preg_match('/[\p{Cc}]/u', $lines ? str_replace("\n", '', $value) : $value) === 1) {
            throw new DomainException('invalid_document_text');
        }
        return $value === '' ? null : $value;
    }

    /** ISO 13616 shape and ISO 7064 MOD 97-10 check digits. */
    private static function validIban(string $iban): bool {
        if (preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/D', $iban) !== 1) {
            return false;
        }
        $rest = 0;
        foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $char) {
            $value = ctype_digit($char) ? (int)$char : ord($char) - 55;
            $rest = ($rest * ($value > 9 ? 100 : 10) + $value) % 97;
        }
        return $rest === 1;
    }
}
