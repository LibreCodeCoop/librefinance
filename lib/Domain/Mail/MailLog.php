<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Mail;

use DomainException;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Rows of lfi_mails: the unique claim taken before a message leaves, and what became of it. Callers check access. */
final class MailLog {
    /** Messages a person may send to one contact in a day. */
    private const MANUAL_LIMIT = 20;
    private const MANUAL_KINDS = ['invoice', 'statement'];

    public function __construct(private IDBConnection $db, private WriteService $writer, private BusinessClock $clock) {}

    /** @return 'sent'|'failed'|'skipped' */
    public function finish(int $id, string $status, ?string $error): string {
        $this->writer->update('lfi_mails', ['status' => $status, 'error' => $error === null ? null : substr($error, 0, 64),
            'finished_at' => $this->clock->timestamp()], ['id' => $id]);
        return $status;
    }

    /** The row that makes a message unique, or null when somebody else has it. */
    public function claim(int $spaceId, int $contactId, ?int $invoiceId, string $kind, string $key, string $uid): ?int {
        if ($this->db->insertIgnoreConflict('lfi_mails', ['space_id' => $spaceId, 'contact_id' => $contactId, 'invoice_id' => $invoiceId,
            'kind' => $kind, 'send_key' => $key, 'status' => 'sending', 'actor_uid' => $uid, 'created_at' => $this->clock->timestamp()]) !== 1) {
            return null;
        }
        return (int)($this->byKey($spaceId, $key)['id'] ?? 0) ?: null;
    }

    /** @return ?array<string,mixed> */
    public function byKey(int $spaceId, string $key): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfi_mails')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('send_key', $q->createNamedParameter($key)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** Messages to a customer that went out or may have. @param list<string> $kinds */
    public function countSince(int $spaceId, int $contactId, array $kinds, int $seconds, int $except = 0): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->count('*'))->from('lfi_mails')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('kind', $q->createNamedParameter($kinds, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter(['sending', 'sent'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->gt('created_at', $q->createNamedParameter($this->clock->timestamp() - $seconds, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->neq('id', $q->createNamedParameter($except, IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    public static function row(array $row): array {
        return ['id' => (int)$row['id'], 'kind' => (string)$row['kind'], 'status' => (string)$row['status'], 'error' => $row['error'],
            'recipient' => $row['recipient'], 'language' => $row['language'], 'subject' => $row['subject'], 'body' => $row['body'],
            'attachment' => $row['attachment'], 'actorUid' => (string)$row['actor_uid'], 'createdAt' => (int)$row['created_at'],
            'finishedAt' => $row['finished_at'] === null ? null : (int)$row['finished_at']];
    }

    /** What is about to leave, kept before it does. @param array<string,mixed> $message */
    public function describe(int $id, string $to, array $message, ?string $attachment): void {
        $this->writer->update('lfi_mails', ['recipient' => $to, 'language' => $message['language'], 'subject' => $message['subject'],
            'body' => $message['body'], 'attachment' => $attachment], ['id' => $id]);
    }

    public function requireManualRoom(int $spaceId, int $contactId): void {
        if ($this->countSince($spaceId, $contactId, self::MANUAL_KINDS, 86400) >= self::MANUAL_LIMIT) {
            throw new DomainException('mail_limit');
        }
    }

    /** Newest first. @param 'invoice_id'|'contact_id' $column @return list<array<string,mixed>> */
    public function history(int $spaceId, string $column, int $value, ?string $kind = null): array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfi_mails')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq($column, $q->createNamedParameter($value, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')->setMaxResults(100);
        if ($kind !== null) {
            $q->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)));
        }
        return array_map(self::row(...), $q->executeQuery()->fetchAllAssociative());
    }
}
