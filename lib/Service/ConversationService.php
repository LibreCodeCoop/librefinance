<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\AppInfo\Application;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Talk\IBroker;

/** Talk conversations about one record, through the public Talk interface of Nextcloud. */
class ConversationService {
    private const MAX_PEOPLE = 50;

    public function __construct(private RecordService $records, private AccessService $access, private BusinessClock $clock,
        private IDBConnection $db, private IBroker $talk, private IUserManager $users, private IFactory $l10n) {}

    /**
     * Conversations of the record that the person was chosen for.
     *
     * @return array{canStart:bool,url:string,conversations:list<array{id:int,url:string,createdBy:string,createdAt:int,people:int,mine:bool}>}
     */
    public function list(int $spaceId, string $record): array {
        $url = $this->records->read($spaceId, $record)['url'];
        $uid = $this->access->uid();
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfk_conversations')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('record', $q->createNamedParameter($record)))->orderBy('id', 'DESC');
        $conversations = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $people = json_decode((string)$row['people'], true);
            if (in_array($uid, $people, true)) {
                $conversations[] = ['id' => (int)$row['id'], 'url' => (string)$row['url'], 'createdBy' => (string)$row['created_by'],
                    'createdAt' => (int)$row['created_at'], 'people' => count($people), 'mine' => $row['created_by'] === $uid];
            }
        }
        return ['canStart' => $this->talk->isAllowedToCreateConversations(), 'url' => $url, 'conversations' => $conversations];
    }

    /**
     * @param array<mixed> $people Other people, each with access to the record
     * @return array{canStart:bool,url:string,conversations:list<array{id:int,url:string,createdBy:string,createdAt:int,people:int,mine:bool}>}
     */
    public function start(int $spaceId, string $record, array $people): array {
        $data = $this->records->read($spaceId, $record);
        if (!$this->talk->isAllowedToCreateConversations()) {
            throw new DomainException('talk_unavailable');
        }
        $uid = $this->access->uid();
        $people = array_values(array_unique([$uid, ...array_map(static fn(mixed $p): string => is_string($p) ? $p : '', $people)]));
        if (count($people) < 2 || count($people) > self::MAX_PEOPLE) {
            throw new DomainException('invalid_conversation_people');
        }
        $accounts = [];
        foreach ($people as $person) {
            $account = $this->users->get($person);
            // The same answer for an unknown account and for one without access.
            if ($account === null || !$this->records->canRead($person, $spaceId, $record)) {
                throw new DomainException('invalid_conversation_people');
            }
            $accounts[] = $account;
        }
        // Everybody chosen can read the record, but its name in Talk still has only the number of the document.
        $conversation = $this->talk->createConversation(mb_substr($this->title($data), 0, 200), $accounts);
        $q = $this->db->getQueryBuilder();
        try {
            $q->insert('lfk_conversations')->values(['space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'record' => $q->createNamedParameter($record), 'token' => $q->createNamedParameter($conversation->getId()),
                'url' => $q->createNamedParameter($conversation->getAbsoluteUrl()),
                'people' => $q->createNamedParameter(json_encode($people, JSON_THROW_ON_ERROR)),
                'created_by' => $q->createNamedParameter($uid),
                'created_at' => $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT)])->executeStatement();
        } catch (\Throwable $e) {
            // A conversation that nobody finds again from the record is worse than none.
            $this->talk->deleteConversation($conversation->getId());
            throw $e;
        }
        return $this->list($spaceId, $record);
    }

    /**
     * Forgets the link. The conversation stays in Talk.
     *
     * @return array{canStart:bool,url:string,conversations:list<array{id:int,url:string,createdBy:string,createdAt:int,people:int,mine:bool}>}
     */
    public function unlink(int $spaceId, string $record, int $id): array {
        $this->records->read($spaceId, $record);
        $q = $this->db->getQueryBuilder();
        $deleted = $q->delete('lfk_conversations')
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('record', $q->createNamedParameter($record)))
            ->andWhere($q->expr()->eq('created_by', $q->createNamedParameter($this->access->uid())))->executeStatement();
        if ($deleted !== 1) {
            throw new DomainException('record_not_found');
        }
        return $this->list($spaceId, $record);
    }

    /** @param array{kind:string,number:string} $data */
    private function title(array $data): string {
        $l = $this->l10n->get(Application::APP_ID);
        return match ($data['kind']) {
            'invoice' => $l->t('Invoice %s', [$data['number']]),
            'bill' => $l->t('Bill %s', [$data['number']]),
            'payable' => $l->t('Payable %s', [$data['number']]),
            default => $l->t('Receivable %s', [$data['number']]),
        };
    }
}
