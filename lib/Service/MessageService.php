<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\AppInfo\Application;
use OCA\LibreFinance\Domain\Messages\MessageContact;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Security\ICrypto;
use OCP\Security\IHasher;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * Due date reminders in the messaging app of the person. A message follows a reminder that
 * Nextcloud already notified, so the choices of the person about reminders apply here too.
 * It says only that something needs attention, with a link that checks access.
 */
class MessageService {
    private const CODE_SECONDS = 600;
    private const CODE_TRIES = 5;
    /** Messages per background run: login codes use the same gateway and must not wait for reminders. */
    public const BATCH = 20;
    private const MAX_SECONDS = 60;
    /** A reminder older than this is no longer sent. */
    private const FRESH_SECONDS = 86400;

    public function __construct(private MessageGateway $gateway, private DueReminderService $reminders,
        private AccessService $access, private BusinessClock $clock, private IDBConnection $db, private ICrypto $crypto,
        private IHasher $hasher, private ISecureRandom $random, private IUserManager $users, private IFactory $l10n,
        private IURLGenerator $urls, private LoggerInterface $logger) {}

    /** @return array{channels:list<string>,contact:?array{channel:string,address:string,confirmed:bool,working:bool},last:?array{status:string,at:int}} */
    public function mine(): array {
        $uid = $this->access->uid();
        $row = $this->contact($uid);
        $channels = $this->gateway->available();
        $q = $this->db->getQueryBuilder();
        $q->select('status', 'claimed_at')->from('lfn_log')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
            ->orderBy('id', 'DESC')->setMaxResults(1);
        $last = $q->executeQuery()->fetchAssociative();
        return ['channels' => $channels,
            'contact' => $row === null ? null : ['channel' => (string)$row['channel'],
                'address' => MessageContact::mask($this->crypto->decrypt((string)$row['address'])),
                'confirmed' => (int)$row['confirmed_at'] > 0, 'working' => in_array($row['channel'], $channels, true)],
            // "sending" after a while means that the process stopped: nobody knows whether it was sent.
            'last' => $last === false ? null : ['status' => (string)$last['status'], 'at' => (int)$last['claimed_at']]];
    }

    /** Sends a code to the address. Nothing else is sent to it before the person confirms the code. */
    public function choose(string $channel, string $address): void {
        $address = MessageContact::normalize($channel, $address);
        if (!in_array($channel, $this->gateway->available(), true)) {
            throw new DomainException('message_channel_unavailable');
        }
        $uid = $this->access->uid();
        $code = $this->random->generate(6, ISecureRandom::CHAR_DIGITS);
        $this->forgetContact($uid);
        $q = $this->db->getQueryBuilder();
        $q->insert('lfn_contacts')->values(['uid' => $q->createNamedParameter($uid), 'channel' => $q->createNamedParameter($channel),
            'address' => $q->createNamedParameter($this->crypto->encrypt($address)),
            'code_hash' => $q->createNamedParameter($this->hasher->hash($code)),
            'code_until' => $q->createNamedParameter($this->clock->timestamp() + self::CODE_SECONDS, IQueryBuilder::PARAM_INT)])->executeStatement();
        $l = $this->l10n->get(Application::APP_ID, $this->language($uid));
        try {
            $this->gateway->sendCode($channel, $address,
                $l->t('%s is your code to receive LibreFinance reminders here. If you did not ask for it, ignore this message.', [$code]), $code);
        } catch (DomainException $e) {
            $this->forgetContact($uid);
            throw $e;
        }
    }

    public function confirm(string $code): void {
        $uid = $this->access->uid();
        // The try is counted before the comparison, so parallel requests cannot have more than the limit.
        $q = $this->db->getQueryBuilder();
        $counted = $q->update('lfn_contacts')->set('code_tries', $q->func()->add('code_tries', $q->expr()->literal(1, IQueryBuilder::PARAM_INT)))
            ->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('confirmed_at', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lt('code_tries', $q->createNamedParameter(self::CODE_TRIES, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('code_until', $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        $hash = (string)($this->contact($uid)['code_hash'] ?? '');
        if ($counted !== 1 || !$this->hasher->verify(trim($code), $hash)) {
            throw new DomainException('invalid_message_code');
        }
        $q = $this->db->getQueryBuilder();
        $q->update('lfn_contacts')->set('confirmed_at', $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT))
            ->set('code_hash', $q->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
            ->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('code_hash', $q->createNamedParameter($hash)))->executeStatement();
    }

    /** The person no longer wants messages. */
    public function remove(): void {
        $this->forgetContact($this->access->uid());
    }

    /** A re-created account with the same id must not inherit the contact. */
    public function forgetUser(string $uid): void {
        $this->forgetContact($uid);
        $q = $this->db->getQueryBuilder();
        $q->delete('lfn_log')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeStatement();
    }

    /** @return array{enabled:bool,channels:list<string>} */
    public function space(int $spaceId): array {
        $this->access->requireFinancialCapability($spaceId, 'modules.configure');
        return ['enabled' => $this->isEnabled($spaceId), 'channels' => $this->gateway->available()];
    }

    /** @return array{enabled:bool,channels:list<string>} */
    public function enable(int $spaceId, bool $enabled): array {
        $this->access->requireFinancialCapability($spaceId, 'modules.configure');
        $q = $this->db->getQueryBuilder();
        if (!$enabled) {
            $q->delete('lfn_spaces')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->executeStatement();
        } elseif (!$this->isEnabled($spaceId)) {
            try {
                $q->insert('lfn_spaces')->values(['space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                    'enabled_by' => $q->createNamedParameter($this->access->uid()),
                    'enabled_at' => $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT)])->executeStatement();
            } catch (DbException $e) {
                if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    throw $e;
                }
            }
        }
        return $this->space($spaceId);
    }

    /** Background entry point: at most one message per person, workspace and day. Returns how many were sent. */
    public function sendDue(): int {
        if ($this->gateway->available() === []) {
            return 0;
        }
        $sent = 0;
        $tried = 0;
        $started = hrtime(true);
        foreach ($this->waiting() as [$uid, $spaceId]) {
            if ($tried >= self::BATCH || (hrtime(true) - $started) / 1e9 > self::MAX_SECONDS) {
                break;
            }
            try {
                $result = $this->deliver($uid, $spaceId);
                $tried += $result === null ? 0 : 1;
                $sent += $result === true ? 1 : 0;
            } catch (\Throwable $e) {
                $this->logger->error('A LibreFinance message failed', ['app' => Application::APP_ID, 'error' => $e::class, 'workspace' => $spaceId]);
            }
        }
        return $sent;
    }

    /** Null when there was nothing to send, else whether the service accepted the message. */
    private function deliver(string $uid, int $spaceId): ?bool {
        // Read now, right before sending: the contact, the workspace, the access and what is still open.
        $contact = $this->contact($uid);
        if ($contact === null || (int)$contact['confirmed_at'] === 0 || !$this->isEnabled($spaceId)
            || !in_array($contact['channel'], $this->gateway->available(), true) || !$this->hasOpenReminder($uid, $spaceId)) {
            return null;
        }
        $id = $this->claim($uid, $spaceId, (string)$contact['channel']);
        if ($id === null) {
            return null;
        }
        $l = $this->l10n->get(Application::APP_ID, $this->language($uid));
        try {
            $this->gateway->sendNotice((string)$contact['channel'], $this->crypto->decrypt((string)$contact['address']),
                $l->t('LibreFinance: you have payables or receivables that need attention.'),
                $this->urls->linkToRouteAbsolute('librefinance.page.index', ['view' => 'finance', 'state' => 'planned', 'spaceId' => $spaceId]));
            $status = 'sent';
        } catch (\Throwable) {
            // Not tried again: the service may have sent it before the error. The notification of Nextcloud remains.
            $status = 'failed';
        }
        $q = $this->db->getQueryBuilder();
        $q->update('lfn_log')->set('status', $q->createNamedParameter($status))
            ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
        return $status === 'sent';
    }

    /** The row is written before the message, so a run that repeats or runs in parallel never sends it twice. */
    private function claim(string $uid, int $spaceId, string $channel): ?int {
        $q = $this->db->getQueryBuilder();
        try {
            $q->insert('lfn_log')->values(['uid' => $q->createNamedParameter($uid),
                'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'day' => $q->createNamedParameter($this->clock->today($spaceId)), 'channel' => $q->createNamedParameter($channel),
                'status' => $q->createNamedParameter('sending'),
                'claimed_at' => $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT)])->executeStatement();
            return $q->getLastInsertId();
        } catch (DbException $e) {
            if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return null;
            }
            throw $e;
        }
    }

    /** @return list<array{0:string,1:int}> People and workspaces with a reminder newer than their last message */
    private function waiting(): array {
        $q = $this->db->getQueryBuilder();
        $q->select('l.uid', 'l.space_id')->from('lf_due_reminder_log', 'l')
            ->innerJoin('l', 'lfn_contacts', 'c', $q->expr()->eq('c.uid', 'l.uid'))
            ->innerJoin('l', 'lfn_spaces', 's', $q->expr()->eq('s.space_id', 'l.space_id'))
            ->leftJoin('l', 'lfn_log', 'm', (string)$q->expr()->andX($q->expr()->eq('m.uid', 'l.uid'),
                $q->expr()->eq('m.space_id', 'l.space_id'), $q->expr()->gte('m.claimed_at', 'l.sent_at')))
            ->where($q->expr()->isNull('m.id'))
            ->andWhere($q->expr()->gt('c.confirmed_at', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('l.cleared', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('l.sent_at', $q->createNamedParameter($this->clock->timestamp() - self::FRESH_SECONDS, IQueryBuilder::PARAM_INT)))
            ->groupBy('l.uid', 'l.space_id')->orderBy($q->func()->min('l.sent_at'), 'ASC')->setMaxResults(10 * self::BATCH);
        return array_map(static fn(array $r): array => [(string)$r['uid'], (int)$r['space_id']], $q->executeQuery()->fetchAllAssociative());
    }

    private function hasOpenReminder(string $uid, int $spaceId): bool {
        $q = $this->db->getQueryBuilder();
        $q->selectDistinct('due_on')->from('lf_due_reminder_log')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('cleared', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('sent_at', $q->createNamedParameter($this->clock->timestamp() - self::FRESH_SECONDS, IQueryBuilder::PARAM_INT)));
        foreach ($q->executeQuery()->fetchFirstColumn() as $dueOn) {
            // Null when paid, when reminders are off, or when the person lost access.
            if ($this->reminders->summary($uid, $spaceId, (string)$dueOn) !== null) {
                return true;
            }
        }
        return false;
    }

    private function isEnabled(int $spaceId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('space_id')->from('lfn_spaces')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** @return ?array<string,mixed> */
    private function contact(string $uid): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfn_contacts')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    private function forgetContact(string $uid): void {
        $q = $this->db->getQueryBuilder();
        $q->delete('lfn_contacts')->where($q->expr()->eq('uid', $q->createNamedParameter($uid)))->executeStatement();
    }

    private function language(string $uid): string {
        return $this->l10n->getUserLanguage($this->users->get($uid));
    }
}
