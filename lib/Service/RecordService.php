<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Records\RecordLink;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * One invoice, payable or receivable, for links in other Nextcloud apps. The access rules of every
 * integration are here: a person sees a record only with access to its workspace at that moment.
 */
class RecordService {
    public function __construct(private FinanceApi $finance, private BusinessClock $clock, private IDBConnection $db,
        private IURLGenerator $urls, private IUserManager $users, private IUserSession $session) {}

    /** @return array{record:string,kind:string,id:int,number:string,status:string,dueOn:string,url:string} */
    public function read(int $spaceId, string $record): array {
        $link = RecordLink::of($spaceId, $record) ?? throw new DomainException('record_not_found');
        [$module, $capability, $table, $number] = $link->type === 'invoice'
            ? ['librefinance_invoicing', 'invoice.read', 'lfi_invoices', 'number']
            : ['librefinance_obligations', 'obligations.read', 'lfob_obligations', 'reference'];
        $this->finance->requireModuleCapability($spaceId, $module, $capability);
        $q = $this->db->getQueryBuilder();
        $q->select('kind', 'status', 'due_on', $number)->from($table)
            ->where($q->expr()->eq('id', $q->createNamedParameter($link->id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false || $row['status'] === 'removed') {
            throw new DomainException('record_not_found');
        }
        $status = (string)$row['status'];
        if (in_array($status, ['issued', 'partially_paid', 'open', 'partial'], true) && (string)$row['due_on'] < $this->clock->today($spaceId)) {
            $status = 'overdue';
        }
        return ['record' => $link->record(), 'kind' => (string)$row['kind'], 'id' => $link->id, 'number' => (string)$row[$number],
            'status' => $status, 'dueOn' => (string)$row['due_on'], 'url' => $this->url($link)];
    }

    /** Whether another person could open the record now. */
    public function canRead(string $uid, int $spaceId, string $record): bool {
        $user = $this->users->get($uid);
        if ($user === null || !$user->isEnabled()) {
            return false;
        }
        $previous = $this->session->getUser();
        try {
            $this->session->setVolatileActiveUser($user);
            $this->read($spaceId, $record);
            return true;
        } catch (DomainException) {
            return false;
        } finally {
            $this->session->setVolatileActiveUser($previous);
        }
    }

    public function url(RecordLink $link): string {
        return $this->urls->linkToRouteAbsolute('librefinance.page.index', $link->query());
    }
}
