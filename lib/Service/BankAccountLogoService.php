<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Icon of a bank or cash account. The image itself is validated and kept by LogoStore. */
final class BankAccountLogoService {
    public function __construct(private IDBConnection $db,
        private AccessService $access, private WriteService $writer,
        private LogoStore $store) {}

    public function upload(int $spaceId, int $accountId, string $imageBase64): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $this->requireAccount($spaceId, $accountId);
        $version = $this->store->save(LogoStore::ACCOUNT, $spaceId, $accountId, $imageBase64);
        $this->writer->update('lf_accounts',
            ['logo_version' => $version],
            ['id' => $accountId, 'space_id' => $spaceId]);
        $this->audit($spaceId, $accountId, 'account.logo_updated');
        return ['accountId' => $accountId, 'logoVersion' => $version];
    }

    /** @return array{content:string,mime:string} */
    public function read(int $spaceId, int $accountId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.read');
        $account = $this->requireAccount($spaceId, $accountId);
        if ($account['logo_version'] === null) throw new DomainException('account_logo_not_found');
        return $this->store->read(LogoStore::ACCOUNT, $spaceId, $accountId);
    }

    public function remove(int $spaceId, int $accountId): array {
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $this->requireAccount($spaceId, $accountId);
        $this->writer->update('lf_accounts', ['logo_version' => null],
            ['id' => $accountId, 'space_id' => $spaceId]);
        $this->store->delete(LogoStore::ACCOUNT, $spaceId, $accountId);
        $this->audit($spaceId, $accountId, 'account.logo_removed');
        return ['accountId' => $accountId, 'logoVersion' => null];
    }

    /** @return array{logo_version:int|null} */
    private function requireAccount(int $spaceId, int $accountId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('logo_version')->from('lf_accounts')
            ->where($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('is_bank', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        $account = $q->executeQuery()->fetchAssociative();
        if (!$account) throw new DomainException('account_not_found');
        return $account;
    }

    private function audit(int $spaceId, int $accountId, string $action): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId,
            'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => 'account', 'entity_id' => $accountId, 'occurred_at' => time()]);
    }
}
