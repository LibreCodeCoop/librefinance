<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Evidence\EvidenceReference;
use OCP\App\IAppManager;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Which linked file has a signature request in LibreSign. Only the number is here: the browser
 * talks to the REST API of LibreSign as the person, and the status is always read there.
 */
class SignatureService {
    /** How long a request without an answer from LibreSign belongs to whoever started it. */
    private const PENDING_SECONDS = 600;

    public function __construct(private EvidenceService $evidence, private AccessService $access, private BusinessClock $clock,
        private IDBConnection $db, private IAppManager $apps) {}

    /**
     * Requests of the files linked to one record. A file that the person cannot open is left out.
     *
     * @return array{available:bool,requests:list<array{id:int,evidenceId:string,fileId:int,requestId:?int,changed:bool,createdBy:string,createdAt:int,mine:bool,removable:bool}>}
     */
    public function list(int $spaceId, string $subjectType, string $subjectId): array {
        $role = $this->access->requireFinancialCapability($spaceId, 'evidence.read');
        $q = $this->db->getQueryBuilder();
        $q->select('s.*')->from('lfk_signatures', 's')
            ->innerJoin('s', 'lf_evidence', 'e', $q->expr()->andX($q->expr()->eq('e.space_id', 's.space_id'), $q->expr()->eq('e.evidence_id', 's.evidence_id')))
            ->where($q->expr()->eq('s.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('e.subject_type', $q->createNamedParameter($subjectType)))
            ->andWhere($q->expr()->eq('e.subject_id', $q->createNamedParameter($subjectId)))
            ->andWhere($q->expr()->eq('e.state', $q->createNamedParameter('active')))
            ->orderBy('s.id', 'ASC');
        $requests = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $file = $this->evidence->read($spaceId, (string)$row['evidence_id']);
            if (!isset($file['fileId'])) {
                continue;
            }
            $mine = $row['created_by'] === $this->access->uid();
            $requests[] = ['id' => (int)$row['id'], 'evidenceId' => (string)$row['evidence_id'], 'fileId' => (int)$file['fileId'],
                'requestId' => $row['request_id'] === null ? null : (int)$row['request_id'],
                // The linked version and its SHA-256 never change: any other content is a change.
                'changed' => $file['status'] !== EvidenceReference::AVAILABLE,
                'createdBy' => (string)$row['created_by'], 'createdAt' => (int)$row['created_at'], 'mine' => $mine,
                'removable' => $mine || in_array($role, ['owner', 'manager'], true)];
        }
        return ['available' => $this->available(), 'requests' => $requests];
    }

    /**
     * Reserves the file for one request, before anything is sent to LibreSign. The same person
     * can try again after a failure; nobody else can start another request meanwhile.
     *
     * @return array{id:int}
     */
    public function start(int $spaceId, string $evidenceId): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        if (!$this->available()) {
            throw new DomainException('libresign_unavailable');
        }
        $file = $this->evidence->read($spaceId, $evidenceId);
        if (!isset($file['fileId']) || $file['status'] !== EvidenceReference::AVAILABLE) {
            throw new DomainException('signature_file_unavailable');
        }
        $uid = $this->access->uid();
        $now = $this->clock->timestamp();
        $q = $this->db->getQueryBuilder();
        try {
            $q->insert('lfk_signatures')->values(['space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'evidence_id' => $q->createNamedParameter($evidenceId), 'created_by' => $q->createNamedParameter($uid),
                'created_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)])->executeStatement();
            return ['id' => (int)$q->getLastInsertId()];
        } catch (DbException $e) {
            if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
        }
        $q = $this->db->getQueryBuilder();
        $row = $q->select('*')->from('lfk_signatures')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('evidence_id', $q->createNamedParameter($evidenceId)))->executeQuery()->fetchAssociative();
        if ($row === false || $row['request_id'] !== null) {
            throw new DomainException('signature_already_requested');
        }
        if ($row['created_by'] === $uid) {
            return ['id' => (int)$row['id']];
        }
        // Abandoned by somebody else: only one person takes it over.
        $q = $this->db->getQueryBuilder();
        $q->update('lfk_signatures')->set('created_by', $q->createNamedParameter($uid))
            ->set('created_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('request_id'))
            ->andWhere($q->expr()->eq('created_by', $q->createNamedParameter((string)$row['created_by'])))
            ->andWhere($q->expr()->lt('created_at', $q->createNamedParameter($now - self::PENDING_SECONDS, IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() !== 1) {
            throw new DomainException('signature_already_requested');
        }
        return ['id' => (int)$row['id']];
    }

    /**
     * Keeps the number that LibreSign gave to the request, once.
     *
     * @return array{id:int}
     */
    public function finish(int $spaceId, int $id, int $requestId): array {
        $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        if ($requestId < 1) {
            throw new DomainException('invalid_signature_request');
        }
        $q = $this->db->getQueryBuilder();
        $q->update('lfk_signatures')->set('request_id', $q->createNamedParameter($requestId, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('created_by', $q->createNamedParameter($this->access->uid())))
            ->andWhere($q->expr()->isNull('request_id'));
        if ($q->executeStatement() !== 1) {
            throw new DomainException('signature_not_found');
        }
        return ['id' => $id];
    }

    /**
     * Forgets the request here, by whoever made it or a manager. Nothing changes in LibreSign.
     *
     * @return array{id:int}
     */
    public function forget(int $spaceId, int $id): array {
        $role = $this->access->requireFinancialCapability($spaceId, 'evidence.link');
        $q = $this->db->getQueryBuilder();
        $q->delete('lfk_signatures')->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if (!in_array($role, ['owner', 'manager'], true)) {
            $q->andWhere($q->expr()->eq('created_by', $q->createNamedParameter($this->access->uid())));
        }
        if ($q->executeStatement() !== 1) {
            throw new DomainException('signature_not_found');
        }
        return ['id' => $id];
    }

    protected function available(): bool {
        return $this->apps->isEnabledForUser('libresign');
    }
}
