<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Quotes;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Service\ModuleService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use OCP\Share\IManager;

/**
 * Quotes: a proposal that never touches the ledger, a balance or the stock.
 *
 * Totals come from the invoice calculator. Sending freezes a version; a correction makes a new one and closes the links of
 * the old one. A customer answers through a private link, or a user records the answer. An accepted quote becomes one draft
 * invoice, which a person still reviews and issues. Every change is a compare-and-swap on lfi_quotes.revision.
 */
final class QuoteService {
    private const MODULE = 'librefinance_invoicing';
    private const PAGE = 50;
    private const MAX_LINKS = 50;

    public function __construct(
        private FinanceApi $finance,
        private AccessService $access,
        private ModuleService $modules,
        private InvoiceService $invoices,
        private IDBConnection $db,
        private WriteService $writer,
        private BusinessClock $clock,
        private ISecureRandom $random,
        private IManager $shares,
        private IUserManager $users,
    ) {}

    /** Newest first. $filter: open, expiring (sent, valid for at most 7 more days), template, all or one state. @return array<string,mixed> */
    public function list(int $spaceId, string $filter = 'all', int $beforeId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $today = $this->clock->today($spaceId);
        $q = $this->select('lfi_quotes', $spaceId, 'q', ['q.*']);
        $q->selectAlias('c.name', 'contact_name')
            ->leftJoin('q', 'lf_contacts', 'c', $q->expr()->andX($q->expr()->eq('c.id', 'q.contact_id'), $q->expr()->eq('c.space_id', 'q.space_id')))
            ->andWhere($q->expr()->eq('q.is_template', $q->createNamedParameter($filter === 'template', IQueryBuilder::PARAM_BOOL)))
            ->orderBy('q.id', 'DESC')->setMaxResults(self::PAGE + 1);
        if ($beforeId > 0) {
            $q->andWhere($q->expr()->lt('q.id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
        }
        $valid = static fn(string $comparison, string $date) => $q->expr()->$comparison('q.valid_until', $q->createNamedParameter($date));
        $status = match ($filter) {
            'all', 'template' => null,
            'open' => ['draft', 'sent'],
            'expiring', 'expired' => ['sent'],
            'draft', 'sent', 'accepted', 'declined', 'cancelled' => [$filter],
            default => throw new DomainException('invalid_status'),
        };
        if ($status !== null) {
            $q->andWhere($q->expr()->in('q.status', $q->createNamedParameter($status, IQueryBuilder::PARAM_STR_ARRAY)));
        }
        if ($filter === 'expired') {
            $q->andWhere($valid('lt', $today));
        } elseif (in_array($filter, ['open', 'expiring', 'sent'], true)) {
            $q->andWhere($q->expr()->orX($q->expr()->eq('q.status', $q->createNamedParameter('draft')), $valid('gte', $today)));
        }
        if ($filter === 'expiring') {
            $q->andWhere($valid('lte', (new \DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d')));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE;
        $rows = array_map(fn(array $r): array => self::head($r, $today), $this->withoutRemovedInvoices($spaceId, array_slice($rows, 0, self::PAGE)));
        return ['quotes' => $rows, 'nextBeforeId' => $more ? $rows[self::PAGE - 1]['id'] : null];
    }

    /** One quote with its current version, or an older one. @return array<string,mixed> */
    public function show(int $spaceId, int $quoteId, ?int $version = null): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $quote = $this->quote($spaceId, $quoteId);
        $versions = $this->versions($spaceId, $quoteId);
        $answers = array_column($this->rows('lfi_quote_answers', $spaceId, $quoteId), null, 'version');
        $shown = $versions[$version ?? (int)$quote['version']] ?? throw new DomainException('quote_not_found');
        return self::head($quote, $this->clock->today($spaceId)) + self::content($shown) + [
            'shownVersion' => (int)$shown['version'],
            'versions' => array_values(array_map(static function (array $v) use ($answers): array {
                $answer = $answers[$v['version']] ?? null;
                return ['version' => (int)$v['version'], 'validUntil' => (string)$v['valid_until'], 'sentAt' => $v['sent_at'] === null ? null : (int)$v['sent_at'],
                    'sentBy' => $v['sent_by'], 'answer' => $answer === null ? null : ['answer' => (string)$answer['answer'], 'origin' => (string)$answer['origin'],
                        'actorUid' => $answer['actor_uid'], 'person' => $answer['person'], 'note' => $answer['note'], 'answeredAt' => (int)$answer['answered_at']]];
            }, $versions)),
            'links' => array_map(static fn(array $l): array => ['id' => (int)$l['id'], 'version' => (int)$l['version'], 'expiresOn' => (string)$l['expires_on'],
                'revokedAt' => $l['revoked_at'] === null ? null : (int)$l['revoked_at'], 'createdBy' => (string)$l['created_by'],
                'createdAt' => (int)$l['created_at']], $this->rows('lfi_quote_links', $spaceId, $quoteId)),
        ];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function create(int $spaceId, array $input, string $number = '', bool $template = false): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $values = $this->prepare($spaceId, $input, $template);
        $number = strtoupper(trim($number));
        $chosen = $number !== '';
        if ($chosen && preg_match('~^[A-Z0-9_./: -]{2,80}$~D', $number) !== 1) {
            throw new DomainException('invalid_quote_number');
        }
        // Without a number the next free one is taken; a person who takes it first makes this one try again.
        for ($attempt = 0; $attempt < 20; $attempt++) {
            try {
                $id = $this->write(function () use ($spaceId, $values, $number, $chosen, $template, $attempt): int {
                    $this->writer->insert('lfi_quotes', ['space_id' => $spaceId, 'is_template' => $template,
                        'number' => $chosen ? $number : $this->nextNumber($spaceId, $template, $attempt), 'status' => 'draft', 'version' => 1, 'revision' => 1,
                        'created_by' => $this->access->uid(), 'created_at' => $this->clock->timestamp()] + $values['head']);
                    $id = (int)$this->db->lastInsertId('*PREFIX*lfi_quotes');
                    $this->insertVersion($spaceId, $id, 1, $values);
                    $this->audit($spaceId, 'quote.created', $id);
                    return $id;
                }, 'quote_number_conflict');
                return $this->show($spaceId, $id);
            } catch (DomainException $e) {
                if ($chosen || $e->getMessage() !== 'quote_number_conflict') {
                    throw $e;
                }
            }
        }
        throw new DomainException('quote_number_conflict');
    }

    /** Change a draft version. @param array<string,mixed> $input @return array<string,mixed> */
    public function update(int $spaceId, int $quoteId, int $expectedRevision, array $input): array {
        $quote = $this->begin($spaceId, $quoteId, 'edit', $expectedRevision);
        $values = $this->prepare($spaceId, $input, (bool)$quote['is_template']);
        $this->write(function () use ($spaceId, $quoteId, $expectedRevision, $quote, $values): void {
            $this->move($spaceId, $quoteId, $expectedRevision, 'draft', $values['head']);
            $q = $this->db->getQueryBuilder();
            $q->update('lfi_quote_versions');
            foreach ($values['version'] as $name => $value) {
                $q->set($name, $q->createNamedParameter($value));
            }
            $q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('quote_id', $q->createNamedParameter($quoteId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('version', $q->createNamedParameter((int)$quote['version'], IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNull('sent_at'));
            if ($q->executeStatement() !== 1) {
                throw new DomainException('quote_concurrent_change');
            }
            $this->audit($spaceId, 'quote.updated', $quoteId);
        });
        return $this->show($spaceId, $quoteId);
    }

    /** A new draft with the content of any quote or template. @return array<string,mixed> */
    public function duplicate(int $spaceId, int $quoteId, bool $template = false): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $source = $this->show($spaceId, $quoteId);
        $today = $this->clock->today($spaceId);
        $days = max(0, (int)(new \DateTimeImmutable($source['issueOn']))->diff(new \DateTimeImmutable($source['validUntil']))->format('%r%a'));
        return $this->create($spaceId, ['issueOn' => $today, 'validUntil' => (new \DateTimeImmutable($today))->modify('+' . $days . ' days')->format('Y-m-d')]
            + array_intersect_key($source, array_flip(['contactId', 'country', 'region', 'terms', 'lines'])), '', $template);
    }

    /** Freeze the draft version. It records that the quote left; it sends nothing by itself. @return array<string,mixed> */
    public function send(int $spaceId, int $quoteId, int $expectedRevision): array {
        $quote = $this->begin($spaceId, $quoteId, 'send', $expectedRevision);
        if ((bool)$quote['is_template']) {
            throw new DomainException('quote_is_template');
        }
        if ((string)$quote['valid_until'] < $this->clock->today($spaceId)) {
            throw new DomainException('quote_expired');
        }
        // The totals the customer sees are the ones the rules give now.
        $content = $this->show($spaceId, $quoteId);
        $values = $this->prepare($spaceId, array_intersect_key($content, array_flip(['contactId', 'issueOn', 'validUntil', 'country', 'region', 'terms', 'lines'])), false);
        if ($values['head']['total_minor'] !== $content['totalMinor']) {
            throw new DomainException('quote_total_changed');
        }
        // The customer keeps reading the names it was sent with, whatever is renamed later.
        $version = json_decode((string)$this->versions($spaceId, $quoteId)[(int)$quote['version']]['content'], true, 32, JSON_THROW_ON_ERROR);
        $version['parties'] = ['issuer' => $this->name('lf_spaces', $spaceId, $spaceId), 'customer' => $this->name('lf_contacts', $spaceId, (int)$quote['contact_id'])];
        $frozen = json_encode($version, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->write(function () use ($spaceId, $quoteId, $expectedRevision, $quote, $frozen): void {
            $this->move($spaceId, $quoteId, $expectedRevision, 'draft', ['status' => 'sent']);
            $this->writer->update('lfi_quote_versions', ['content' => $frozen, 'sent_at' => $this->clock->timestamp(), 'sent_by' => $this->access->uid()],
                ['space_id' => $spaceId, 'quote_id' => $quoteId, 'version' => (int)$quote['version']]);
            $this->audit($spaceId, 'quote.sent', $quoteId);
        });
        return $this->show($spaceId, $quoteId);
    }

    /** Start the next version from the last one; the links of every earlier version stop working. @return array<string,mixed> */
    public function revise(int $spaceId, int $quoteId, int $expectedRevision): array {
        $quote = $this->begin($spaceId, $quoteId, 'revise', $expectedRevision);
        $last = $this->versions($spaceId, $quoteId)[(int)$quote['version']];
        $this->write(function () use ($spaceId, $quoteId, $expectedRevision, $quote, $last): void {
            $this->move($spaceId, $quoteId, $expectedRevision, (string)$quote['status'], ['status' => 'draft', 'version' => (int)$quote['version'] + 1]);
            $this->insertVersion($spaceId, $quoteId, (int)$quote['version'] + 1, ['version' => ['issue_on' => (string)$last['issue_on'],
                'valid_until' => (string)$last['valid_until'], 'content' => (string)$last['content']]]);
            $this->closeLinks($spaceId, $quoteId);
            $this->audit($spaceId, 'quote.revised', $quoteId);
        });
        return $this->show($spaceId, $quoteId);
    }

    /** @return array<string,mixed> */
    public function cancel(int $spaceId, int $quoteId, int $expectedRevision): array {
        $quote = $this->begin($spaceId, $quoteId, 'cancel', $expectedRevision);
        if ((int)$quote['invoice_id'] > 0 || (int)$quote['order_id'] > 0) {
            throw new DomainException('quote_converted');
        }
        $this->write(function () use ($spaceId, $quoteId, $expectedRevision, $quote): void {
            $this->move($spaceId, $quoteId, $expectedRevision, (string)$quote['status'], ['status' => 'cancelled']);
            $this->closeLinks($spaceId, $quoteId);
            $this->audit($spaceId, 'quote.cancelled', $quoteId);
        });
        return $this->show($spaceId, $quoteId);
    }

    /** Record an answer the customer gave outside the link. @return array<string,mixed> */
    public function answer(int $spaceId, int $quoteId, int $expectedRevision, string $answer, ?string $person, ?string $note): array {
        $quote = $this->begin($spaceId, $quoteId, 'answer', $expectedRevision);
        $this->record($spaceId, $quote, $expectedRevision, $answer, $person, $note, ['origin' => 'user', 'actor_uid' => $this->access->uid(), 'link_id' => null]);
        return $this->show($spaceId, $quoteId);
    }

    /** A private link to the sent version. The address is shown once; only its hash is kept. @return array{id:int,token:string,expiresOn:string} */
    public function link(int $spaceId, int $quoteId, ?string $expiresOn): array {
        $quote = $this->begin($spaceId, $quoteId, 'link');
        // The same rules that later stop the link, plus what the instance says about this user.
        if (!$this->access->allowsUnattended($spaceId) || $this->shares->sharingDisabledForUser($this->access->uid())
            || !$this->linksAllowed($this->access->uid())) {
            throw new DomainException('quote_links_disabled');
        }
        $expires = min((string)$quote['valid_until'], $expiresOn === null ? '9999-12-31' : QuoteRules::date($expiresOn));
        if ($this->shares->shareApiLinkDefaultExpireDateEnforced()) {
            $expires = min($expires, (new \DateTimeImmutable($this->clock->today($spaceId)))
                ->modify('+' . max(0, $this->shares->shareApiLinkDefaultExpireDays()) . ' days')->format('Y-m-d'));
        }
        if ($expires < $this->clock->today($spaceId)) {
            throw new DomainException('quote_link_expired');
        }
        if (count($this->rows('lfi_quote_links', $spaceId, $quoteId)) >= self::MAX_LINKS) {
            throw new DomainException('quote_link_limit');
        }
        $token = $this->random->generate(48, ISecureRandom::CHAR_ALPHANUMERIC);
        $this->writer->insert('lfi_quote_links', ['space_id' => $spaceId, 'quote_id' => $quoteId, 'version' => (int)$quote['version'],
            'token_hash' => hash('sha256', $token), 'expires_on' => $expires, 'created_by' => $this->access->uid(), 'created_at' => $this->clock->timestamp()]);
        $id = (int)$this->db->lastInsertId('*PREFIX*lfi_quote_links');
        $this->audit($spaceId, 'quote.link_created', $quoteId);
        return ['id' => $id, 'token' => $token, 'expiresOn' => $expires];
    }

    /** @return array<string,mixed> */
    public function revokeLink(int $spaceId, int $quoteId, int $linkId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $this->write(function () use ($spaceId, $quoteId, $linkId): void {
            // The lock an answer takes too: after this returns, no answer through the link can still arrive.
            $this->quote($spaceId, $quoteId, true);
            $known = array_column($this->rows('lfi_quote_links', $spaceId, $quoteId), null, 'id');
            if (!isset($known[$linkId])) {
                throw new DomainException('quote_link_not_found');
            }
            if ($known[$linkId]['revoked_at'] === null) {
                $this->closeLinks($spaceId, $quoteId, $linkId);
                $this->audit($spaceId, 'quote.link_revoked', $quoteId);
            }
        });
        return $this->show($spaceId, $quoteId);
    }

    /**
     * Turn an accepted quote into one draft invoice. Asking again returns the same invoice, unless that draft was removed.
     *
     * @return array{invoiceId:int,created:bool,totalMinor:int,quoteTotalMinor:int}
     */
    public function convert(int $spaceId, int $quoteId, string $number, string $issueOn, string $dueOn): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        return $this->write(function () use ($spaceId, $quoteId, $number, $issueOn, $dueOn): array {
            $quote = $this->quote($spaceId, $quoteId, true);
            if ((int)$quote['invoice_id'] > 0) {
                $total = (int)$this->invoices->show($spaceId, (int)$quote['invoice_id'])['invoice']['total_minor'];
                return ['invoiceId' => (int)$quote['invoice_id'], 'created' => false, 'totalMinor' => $total, 'quoteTotalMinor' => (int)$quote['total_minor']];
            }
            if ((int)$quote['order_id'] > 0) {
                throw new DomainException('quote_converted');
            }
            QuoteRules::assertAllowed('convert', QuoteRules::state((string)$quote['status'], (string)$quote['valid_until'], $this->clock->today($spaceId)));
            $content = self::content($this->versions($spaceId, $quoteId)[(int)$quote['version']]);
            $invoice = $this->invoices->create($spaceId, $number, 'invoice', (int)$quote['contact_id'], $issueOn, $dueOn, $content['lines'],
                $content['country'], $content['region']);
            // The swap decides between two people: the loser rolls back its invoice.
            $this->move($spaceId, $quoteId, (int)$quote['revision'], 'accepted', ['invoice_id' => (int)$invoice['id']]);
            $this->audit($spaceId, 'quote.converted', $quoteId);
            return ['invoiceId' => (int)$invoice['id'], 'created' => true, 'totalMinor' => (int)$invoice['totalMinor'], 'quoteTotalMinor' => (int)$quote['total_minor']];
        });
    }

    /** Give an accepted quote to the order made from it, inside the transaction of the caller, which has checked access. */
    public function claimForOrder(int $spaceId, int $quoteId, int $expectedRevision, int $orderId): void {
        $quote = $this->quote($spaceId, $quoteId);
        if ((int)$quote['invoice_id'] > 0 || (int)$quote['order_id'] > 0) {
            throw new DomainException('quote_converted');
        }
        $this->move($spaceId, $quoteId, $expectedRevision, 'accepted', ['order_id' => $orderId]);
        $this->audit($spaceId, 'quote.ordered', $quoteId);
    }

    /**
     * What the holder of a private link sees: this version of this quote and nothing else. Null for a link that is unknown,
     * revoked, expired or closed, without saying which.
     *
     * @return ?array<string,mixed>
     */
    public function publicView(string $token): ?array {
        $found = $this->byToken($token);
        if ($found === null) {
            return null;
        }
        [$link, $quote, $answer] = $found;
        $version = $this->versions((int)$link['space_id'], (int)$quote['id'])[(int)$link['version']];
        $content = self::content($version);
        $parties = json_decode((string)$version['content'], true, 32, JSON_THROW_ON_ERROR)['parties'];
        return ['issuer' => (string)$parties['issuer'], 'number' => (string)$quote['number'], 'version' => (int)$link['version'],
            'contactName' => (string)$parties['customer'], 'currency' => (string)$quote['currency'],
            'precision' => CurrencyMetadata::precision((string)$quote['currency']), 'issueOn' => $content['issueOn'], 'validUntil' => $content['validUntil'],
            'terms' => $content['terms'], 'details' => $content['details'], 'subtotalMinor' => $content['subtotalMinor'], 'taxMinor' => $content['taxMinor'],
            'withheldMinor' => $content['withheldMinor'], 'totalMinor' => $content['totalMinor'],
            'answer' => $answer === null ? null : ['answer' => (string)$answer['answer'], 'answeredAt' => (int)$answer['answered_at']]];
    }

    /** @return bool false for a link that no longer accepts answers */
    public function publicAnswer(string $token, string $answer, ?string $person, ?string $note): bool {
        $found = $this->byToken($token);
        if ($found === null || $found[2] !== null) {
            return false;
        }
        if (QuoteRules::text($person, 160) === null) {
            throw new DomainException('quote_person_required');
        }
        [$link, $quote] = $found;
        $this->record((int)$link['space_id'], $quote, (int)$quote['revision'], $answer, $person, $note,
            ['origin' => 'link', 'actor_uid' => null, 'link_id' => (int)$link['id']]);
        return true;
    }

    /** @return ?array{array<string,mixed>,array<string,mixed>,?array<string,mixed>} link, quote, answer */
    private function byToken(string $token): ?array {
        if (preg_match('/^[A-Za-z0-9]{48}$/D', $token) !== 1) {
            return null;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfi_quote_links')->where($q->expr()->eq('token_hash', $q->createNamedParameter(hash('sha256', $token))));
        $link = $q->executeQuery()->fetchAssociative();
        if ($link === false || $link['revoked_at'] !== null) {
            return null;
        }
        $spaceId = (int)$link['space_id'];
        $q = $this->db->getQueryBuilder();
        $q->select('archived')->from('lf_spaces')->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $space = $q->executeQuery()->fetchAssociative();
        if ($space === false || (bool)$space['archived'] || !$this->modules->isEnabledInSpace($spaceId, self::MODULE)
            || !$this->access->allowsUnattended($spaceId) || !$this->linksAllowed(null) || (string)$link['expires_on'] < $this->clock->today($spaceId)) {
            return null;
        }
        $quote = $this->quote($spaceId, (int)$link['quote_id']);
        if ((int)$quote['version'] !== (int)$link['version'] || !in_array($quote['status'], ['sent', 'accepted', 'declined'], true)) {
            return null;
        }
        $answers = array_column($this->rows('lfi_quote_answers', $spaceId, (int)$quote['id']), null, 'version');
        return [$link, $quote, $answers[$link['version']] ?? null];
    }

    /** @param array<string,mixed> $quote @param array<string,scalar|null> $origin */
    private function record(int $spaceId, array $quote, int $expectedRevision, string $answer, ?string $person, ?string $note, array $origin): void {
        if (!in_array($answer, ['accepted', 'declined'], true)) {
            throw new DomainException('invalid_quote_answer');
        }
        $person = QuoteRules::text($person, 160);
        $note = QuoteRules::text($note, 500, true);
        $this->write(function () use ($spaceId, $quote, $expectedRevision, $answer, $person, $note, $origin): void {
            $this->move($spaceId, (int)$quote['id'], $expectedRevision, 'sent', ['status' => $answer]);
            // The quote is locked from here on. A link revoked since it was read does not answer.
            if ($origin['link_id'] !== null && array_column($this->rows('lfi_quote_links', $spaceId, (int)$quote['id']), 'revoked_at', 'id')[$origin['link_id']] !== null) {
                throw new DomainException('quote_concurrent_change');
            }
            $this->writer->insert('lfi_quote_answers', ['space_id' => $spaceId, 'quote_id' => (int)$quote['id'], 'version' => (int)$quote['version'],
                'answer' => $answer, 'person' => $person, 'note' => $note, 'answered_at' => $this->clock->timestamp()] + $origin);
            $this->audit($spaceId, 'quote.' . $answer, (int)$quote['id'], $origin['actor_uid'] ?? 'quote-link');
        });
    }

    /** The rules of the instance for public links. A quote link has no password, so it is not available where links must have one. */
    private function linksAllowed(?string $uid): bool {
        $user = $uid === null ? null : $this->users->get($uid);
        return $this->shares->shareApiEnabled() && $this->shares->shareApiAllowLinks($user) && !$this->shares->shareApiLinkEnforcePassword(false);
    }

    private function name(string $table, int $spaceId, int $id): string {
        $q = $this->db->getQueryBuilder();
        $q->select('name')->from($table)->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        if ($table !== 'lf_spaces') {
            $q->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        }
        return (string)$q->executeQuery()->fetchOne();
    }

    /** Access first, then the revision the user saw, so the checks and the later swap speak of the same row. @return array<string,mixed> */
    private function begin(int $spaceId, int $quoteId, string $action, ?int $expectedRevision = null): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $quote = $this->quote($spaceId, $quoteId);
        QuoteRules::assertAllowed($action, QuoteRules::state((string)$quote['status'], (string)$quote['valid_until'], $this->clock->today($spaceId)));
        if ($expectedRevision !== null && $expectedRevision !== (int)$quote['revision']) {
            throw new DomainException('quote_concurrent_change');
        }
        return $quote;
    }

    /** @param array<string,scalar|null> $values */
    private function move(int $spaceId, int $quoteId, int $revision, string $status, array $values): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_quotes')->set('revision', $q->createNamedParameter($revision + 1, IQueryBuilder::PARAM_INT));
        foreach ($values as $name => $value) {
            $q->set($name, $q->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL
                : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)));
        }
        $q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($quoteId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status', $q->createNamedParameter($status)))
            ->andWhere($q->expr()->eq('revision', $q->createNamedParameter($revision, IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() !== 1) {
            throw new DomainException('quote_concurrent_change');
        }
    }

    /**
     * Validate what a person wrote and calculate it by the rules of an invoice draft.
     *
     * @param array<string,mixed> $input
     * @return array{head:array<string,scalar|null>,version:array<string,string>}
     */
    private function prepare(int $spaceId, array $input, bool $template): array {
        $contactId = $input['contactId'] ?? null;
        $region = $input['region'] ?? null;
        $terms = $input['terms'] ?? null;
        if (($contactId !== null && !is_int($contactId)) || !is_string($input['issueOn'] ?? null) || !is_string($input['validUntil'] ?? null)
            || !is_string($input['country'] ?? null) || ($region !== null && !is_string($region)) || ($terms !== null && !is_string($terms))
            || !is_array($input['lines'] ?? null)) {
            throw new DomainException('invalid_quote');
        }
        $issueOn = QuoteRules::date($input['issueOn']);
        $validUntil = QuoteRules::date($input['validUntil']);
        if ($validUntil < $issueOn) {
            throw new DomainException('invalid_quote_validity');
        }
        if ($contactId !== null) {
            $this->finance->requireActiveContact($spaceId, self::MODULE, $contactId, 'invoice');
        } elseif (!$template) {
            throw new DomainException('contact_required');
        }
        $lines = QuoteRules::lines($input['lines']);
        $country = strtoupper(trim($input['country']));
        $region = $region === null || trim($region) === '' ? null : strtoupper(trim($region));
        $result = $this->invoices->previewDocument($spaceId, $issueOn, $lines, $country, $region);
        $totals = $result['totals'];
        $content = ['country' => $country, 'region' => $region, 'terms' => QuoteRules::text($terms, 4000, true), 'lines' => $lines,
            'details' => array_map(static fn(array $d): array => ['description' => $d['description'], 'quantity' => $d['quantity'],
                'unitPriceMinor' => $d['unit_price_minor'], 'baseMinor' => $d['base_minor'], 'taxMinor' => $d['tax_minor'],
                'withheldMinor' => $d['withheld_minor'], 'totalMinor' => $d['total_minor']], $result['details']),
            'subtotalMinor' => $totals['baseMinor'], 'taxMinor' => $totals['taxMinor'], 'withheldMinor' => $totals['withheldMinor'], 'totalMinor' => $totals['totalMinor']];
        return ['head' => ['contact_id' => $contactId, 'valid_until' => $validUntil, 'currency' => $this->finance->currency($spaceId, self::MODULE),
            'total_minor' => $totals['totalMinor']],
            'version' => ['issue_on' => $issueOn, 'valid_until' => $validUntil, 'content' => json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]];
    }

    /** @param array{version:array<string,string>} $values */
    private function insertVersion(int $spaceId, int $quoteId, int $version, array $values): void {
        $this->writer->insert('lfi_quote_versions', ['space_id' => $spaceId, 'quote_id' => $quoteId, 'version' => $version,
            'created_by' => $this->access->uid(), 'created_at' => $this->clock->timestamp()] + $values['version']);
    }

    private function closeLinks(int $spaceId, int $quoteId, ?int $linkId = null): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_quote_links')->set('revoked_at', $q->createNamedParameter($this->clock->timestamp(), IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('quote_id', $q->createNamedParameter($quoteId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('revoked_at'));
        if ($linkId !== null) {
            $q->andWhere($q->expr()->eq('id', $q->createNamedParameter($linkId, IQueryBuilder::PARAM_INT)));
        }
        $q->executeStatement();
    }

    private function nextNumber(int $spaceId, bool $template, int $attempt): string {
        $q = $this->db->getQueryBuilder();
        $q->select($q->func()->count('*'))->from('lfi_quotes')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('is_template', $q->createNamedParameter($template, IQueryBuilder::PARAM_BOOL)));
        return ($template ? 'MOD-' : 'ORC-') . str_pad((string)((int)$q->executeQuery()->fetchOne() + 1 + $attempt), 4, '0', STR_PAD_LEFT);
    }

    /** The invoice of a quote counts only while it exists: a removed draft lets the quote be converted or cancelled again. @return array<string,mixed> */
    private function quote(int $spaceId, int $quoteId, bool $lock = false): array {
        $q = $this->select('lfi_quotes', $spaceId, 'q', ['q.*']);
        $q->andWhere($q->expr()->eq('q.id', $q->createNamedParameter($quoteId, IQueryBuilder::PARAM_INT)));
        if ($lock && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        $quote = $q->executeQuery()->fetchAssociative() ?: throw new DomainException('quote_not_found');
        return $this->withoutRemovedInvoices($spaceId, [$quote])[0];
    }

    /** @param list<array<string,mixed>> $quotes @return list<array<string,mixed>> */
    private function withoutRemovedInvoices(int $spaceId, array $quotes): array {
        $ids = array_values(array_filter(array_map('intval', array_column($quotes, 'invoice_id'))));
        if ($ids === []) {
            return $quotes;
        }
        $q = $this->select('lfi_invoices', $spaceId, 'i', ['i.id']);
        $q->andWhere($q->expr()->in('i.id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->eq('i.status', $q->createNamedParameter('removed')));
        $removed = array_map('intval', $q->executeQuery()->fetchFirstColumn());
        return array_map(static fn(array $quote): array => in_array((int)$quote['invoice_id'], $removed, true) ? ['invoice_id' => null] + $quote : $quote, $quotes);
    }

    /** @return array<int,array<string,mixed>> by version */
    private function versions(int $spaceId, int $quoteId): array {
        return array_column($this->rows('lfi_quote_versions', $spaceId, $quoteId), null, 'version');
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $table, int $spaceId, int $quoteId): array {
        $q = $this->select($table, $spaceId, 't', ['t.*']);
        $q->andWhere($q->expr()->eq('t.quote_id', $q->createNamedParameter($quoteId, IQueryBuilder::PARAM_INT)))->orderBy('t.id', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @param list<string> $columns */
    private function select(string $table, int $spaceId, string $alias, array $columns): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->select(...$columns)->from($table, $alias)
            ->where($q->expr()->eq($alias . '.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q;
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private static function head(array $r, string $today): array {
        $state = QuoteRules::state((string)$r['status'], (string)$r['valid_until'], $today);
        return ['id' => (int)$r['id'], 'number' => (string)$r['number'], 'isTemplate' => (bool)$r['is_template'],
            'contactId' => $r['contact_id'] === null ? null : (int)$r['contact_id'], 'contactName' => $r['contact_name'] ?? null, 'state' => $state,
            'actions' => (bool)$r['is_template'] ? ['edit', 'cancel'] : ((int)$r['invoice_id'] > 0 || (int)$r['order_id'] > 0 ? [] : QuoteRules::actions($state)),
            'version' => (int)$r['version'], 'revision' => (int)$r['revision'], 'validUntil' => (string)$r['valid_until'], 'currency' => (string)$r['currency'],
            'totalMinor' => (int)$r['total_minor'], 'invoiceId' => (int)$r['invoice_id'] > 0 ? (int)$r['invoice_id'] : null, 'orderId' => (int)$r['order_id'] > 0 ? (int)$r['order_id'] : null,
            'createdAt' => (int)$r['created_at']];
    }

    /** @param array<string,mixed> $version @return array<string,mixed> */
    private static function content(array $version): array {
        $content = json_decode((string)$version['content'], true, 32, JSON_THROW_ON_ERROR);
        unset($content['parties']);
        return ['issueOn' => (string)$version['issue_on'], 'validUntil' => (string)$version['valid_until']] + $content;
    }

    private function audit(int $spaceId, string $action, int $quoteId, ?string $actor = null): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $actor ?? $this->access->uid(), 'action' => $action,
            'entity' => 'quote', 'entity_id' => $quoteId, 'occurred_at' => $this->clock->timestamp()]);
    }

    private function write(callable $work, string $conflict = 'quote_concurrent_change'): mixed {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException($conflict, previous: $e);
            }
            throw $e;
        }
    }
}
