<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\App\IAppManager;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Deck cards linked to a record. Only their numbers are here: the browser reads and creates
 * the cards through the REST API of Deck as the person, so Deck decides who sees which card.
 */
class CardService {
    public function __construct(private RecordService $records, private AccessService $access, private BusinessClock $clock,
        private IDBConnection $db, private IAppManager $apps) {}

    /** @return array{available:bool,url:string,cards:list<array{id:int,boardId:int,stackId:int,cardId:int,removable:bool}>} */
    public function list(int $spaceId, string $record): array {
        $url = $this->records->read($spaceId, $record)['url'];
        $manager = $this->isManager($spaceId);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfk_cards')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('record', $q->createNamedParameter($record)))->orderBy('id', 'ASC');
        return ['available' => $this->apps->isEnabledForUser('deck'), 'url' => $url,
            'cards' => array_map(fn(array $row): array => ['id' => (int)$row['id'], 'boardId' => (int)$row['board_id'],
                'stackId' => (int)$row['stack_id'], 'cardId' => (int)$row['card_id'],
                'removable' => $manager || $row['created_by'] === $this->access->uid()], $q->executeQuery()->fetchAllAssociative())];
    }

    /**
     * Linking the same card again changes nothing.
     *
     * @return array{available:bool,url:string,cards:list<array{id:int,boardId:int,stackId:int,cardId:int,removable:bool}>}
     */
    public function link(int $spaceId, string $record, int $boardId, int $stackId, int $cardId): array {
        $this->records->read($spaceId, $record);
        if (min($boardId, $stackId, $cardId) < 1) {
            throw new DomainException('invalid_card');
        }
        $q = $this->db->getQueryBuilder();
        try {
            $q->insert('lfk_cards')->values(['space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'record' => $q->createNamedParameter($record), 'board_id' => $q->createNamedParameter($boardId, IQueryBuilder::PARAM_INT),
                'stack_id' => $q->createNamedParameter($stackId, IQueryBuilder::PARAM_INT),
                'card_id' => $q->createNamedParameter($cardId, IQueryBuilder::PARAM_INT),
                'created_by' => $q->createNamedParameter($this->access->uid()),
                'created_at' => $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT)])->executeStatement();
        } catch (DbException $e) {
            if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
        }
        return $this->list($spaceId, $record);
    }

    /**
     * Forgets the link, by whoever made it or a manager. The card stays in Deck.
     *
     * @return array{available:bool,url:string,cards:list<array{id:int,boardId:int,stackId:int,cardId:int,removable:bool}>}
     */
    public function unlink(int $spaceId, string $record, int $id): array {
        $this->records->read($spaceId, $record);
        $q = $this->db->getQueryBuilder();
        $q->delete('lfk_cards')->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('record', $q->createNamedParameter($record)));
        if (!$this->isManager($spaceId)) {
            $q->andWhere($q->expr()->eq('created_by', $q->createNamedParameter($this->access->uid())));
        }
        if ($q->executeStatement() !== 1) {
            throw new DomainException('record_not_found');
        }
        return $this->list($spaceId, $record);
    }

    private function isManager(int $spaceId): bool {
        return in_array($this->access->requireFinancialCapability($spaceId, 'workspace.read'), ['owner', 'manager'], true);
    }
}
