<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Logo of a company. The image itself is validated and kept by LogoStore. */
final class CompanyLogoService {
    public function __construct(private IDBConnection $db,
        private AccessService $access, private WriteService $writer,
        private LogoStore $store) {}

    public function upload(int $spaceId, int $companyId, string $imageBase64): array {
        $this->access->requireFinancialCapability($spaceId, 'companies.manage');
        $this->requireCompany($spaceId, $companyId);
        $version = $this->store->save(LogoStore::COMPANY, $spaceId, $companyId, $imageBase64);
        $this->writer->update('lf_companies',
            ['logo_version' => $version, 'updated_at' => time()],
            ['id' => $companyId, 'space_id' => $spaceId]);
        $this->audit($spaceId, $companyId, 'company.logo_updated');
        return ['companyId' => $companyId, 'logoVersion' => $version];
    }

    /** @return array{content:string,mime:string} */
    public function read(int $spaceId, int $companyId): array {
        $this->access->requireFinancialCapability($spaceId, 'companies.read');
        $company = $this->requireCompany($spaceId, $companyId);
        if ($company['logo_version'] === null) throw new DomainException('company_logo_not_found');
        return $this->store->read(LogoStore::COMPANY, $spaceId, $companyId);
    }

    public function remove(int $spaceId, int $companyId): array {
        $this->access->requireFinancialCapability($spaceId, 'companies.manage');
        $this->requireCompany($spaceId, $companyId);
        $this->writer->update('lf_companies', ['logo_version' => null, 'updated_at' => time()],
            ['id' => $companyId, 'space_id' => $spaceId]);
        $this->store->delete(LogoStore::COMPANY, $spaceId, $companyId);
        $this->audit($spaceId, $companyId, 'company.logo_removed');
        return ['companyId' => $companyId, 'logoVersion' => null];
    }

    /** @return array{logo_version:int|null} */
    private function requireCompany(int $spaceId, int $companyId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('logo_version')->from('lf_companies')
            ->where($q->expr()->eq('id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $company = $q->executeQuery()->fetchAssociative();
        if (!$company) throw new DomainException('company_not_found');
        return $company;
    }

    private function audit(int $spaceId, int $companyId, string $action): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId,
            'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => 'company', 'entity_id' => $companyId, 'occurred_at' => time()]);
    }
}
