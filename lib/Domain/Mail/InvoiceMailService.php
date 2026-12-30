<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Mail;

use DomainException;
use OCA\LibreFinance\Domain\Documents\DocumentSettingsService;
use OCA\LibreFinance\Domain\Documents\DocumentText;
use OCA\LibreFinance\Domain\Documents\InvoicePdfService;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\CurrencyMetadata;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * E-mail of an issued sales invoice, and its reminders. Every message first takes a unique row in lfi_mails, then the
 * invoice is read again, and only then is the message handed over: two runs, a repeated click or a crash never send
 * the same message twice. A row left as "sending" means nobody knows; it is shown so and never sent again by itself.
 */
class InvoiceMailService {
    private const MODULE = 'librefinance_invoicing';
    private const OPEN = ['issued', 'partially_paid'];
    public const HOLDS = ['paused', 'disputed'];
    /** Reminders of one workspace per run; the next hour goes on. */
    private const BATCH = 100;
    private const LIMIT_WINDOW = 7 * 86400;
    /** Messages a person may send to one customer in a day. */
    private const MANUAL_LIMIT = 20;
    /** Reminders go out during the day of the workspace. */
    private const HOURS = [8, 20];

    public function __construct(
        private FinanceApi $finance,
        private AccessService $access,
        private InvoiceService $invoices,
        private InvoicePdfService $pdfs,
        private DocumentSettingsService $documents,
        private MailSettingsService $settings,
        private CustomerMailer $mailer,
        private WriteService $writer,
        private BusinessClock $clock,
        private IDBConnection $db,
        private IUserManager $users,
        private IUserSession $session,
        private LoggerInterface $logger,
    ) {}

    /** The message as it would be sent now; nothing is sent or stored. @return array<string,mixed> */
    public function preview(int $spaceId, int $invoiceId, string $kind, ?string $language): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $invoice = $this->sale($spaceId, $invoiceId);
        $contact = $this->contact($spaceId, (int)$invoice['contact_id']);
        $message = $this->compose($spaceId, $invoice, $contact, self::kind($kind), $language);
        $problem = $kind === 'invoice' ? self::invoiceProblem($invoice) : $this->reminderProblem($spaceId, $invoice, $contact);
        try {
            $this->mailer->address($contact['email']);
        } catch (DomainException $e) {
            $problem ??= $e->getMessage();
        }
        return ['kind' => $kind, 'recipient' => $contact['email'], 'language' => $message['language'], 'subject' => $message['subject'],
            'body' => $message['body'], 'problem' => $problem];
    }

    /**
     * Send the invoice with its PDF to the customer's registered address. The same request key never sends twice.
     *
     * @return array<string,mixed> the history entry
     */
    public function send(int $spaceId, int $invoiceId, ?string $language, string $requestKey): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        if (preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D', $requestKey) !== 1) {
            throw new DomainException('invalid_idempotency_key');
        }
        $invoice = $this->sale($spaceId, $invoiceId);
        $problem = self::invoiceProblem($invoice);
        if ($problem !== null) {
            throw new DomainException($problem);
        }
        $contactId = (int)$invoice['contact_id'];
        $this->mailer->address($this->contact($spaceId, $contactId)['email']);
        $key = 'invoice:' . $invoiceId . ':' . $requestKey;
        $stored = $this->byKey($spaceId, $key);
        if ($stored !== null) {
            return self::row($stored);
        }
        if ($this->countSince($spaceId, $contactId, ['invoice', 'statement'], 86400) >= self::MANUAL_LIMIT) {
            throw new DomainException('mail_limit');
        }
        // Made before the claim: a missing issuer is said now, not kept as a failed message.
        $this->pdfs->forSending($spaceId, $invoiceId, $language);
        $id = $this->claim($spaceId, $contactId, $invoiceId, 'invoice', $key, $this->access->uid());
        if ($id === null) {
            return self::row($this->byKey($spaceId, $key) ?? throw new DomainException('invoice_concurrent_change'));
        }
        $this->deliver($spaceId, $id, $invoiceId, 'invoice', $language, false);
        return self::row($this->byKey($spaceId, $key) ?? throw new DomainException('invoice_concurrent_change'));
    }

    /** What was sent about an invoice and whether its reminders are held. @return array<string,mixed> */
    public function history(int $spaceId, int $invoiceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $invoice = $this->sale($spaceId, $invoiceId);
        $contact = $this->contact($spaceId, (int)$invoice['contact_id']);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfi_mails')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')->setMaxResults(100);
        return ['mails' => array_map(self::row(...), $q->executeQuery()->fetchAllAssociative()), 'recipient' => $contact['email'],
            'hold' => $this->hold($spaceId, $invoiceId), 'contactPaused' => $contact['paused'],
            'remindersEnabled' => $this->settings->read($spaceId)['enabled']];
    }

    /** Hold the reminders of an invoice (paused or disputed), or release them. @return array{hold:?string} */
    public function setHold(int $spaceId, int $invoiceId, ?string $reason): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        if ($reason !== null && !in_array($reason, self::HOLDS, true)) {
            throw new DomainException('invalid_reminder_hold');
        }
        $this->sale($spaceId, $invoiceId);
        $where = ['space_id' => $spaceId, 'invoice_id' => $invoiceId];
        if ($reason === null) {
            $q = $this->db->getQueryBuilder();
            $q->delete('lfi_reminder_holds')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
            $q->executeStatement();
        } else {
            $values = ['reason' => $reason, 'created_by' => $this->access->uid(), 'created_at' => $this->clock->timestamp()];
            $this->db->insertIgnoreConflict('lfi_reminder_holds', $where + $values);
            $this->writer->update('lfi_reminder_holds', $values, $where);
        }
        $this->writer->insert('lfi_audit', $where + ['action' => $reason === null ? 'reminders.resumed' : 'reminders.' . $reason,
            'actor_uid' => $this->access->uid(), 'occurred_at' => $this->clock->timestamp()]);
        return ['hold' => $reason];
    }

    /** Hold or release every reminder to a customer. @return array{contactId:int,paused:bool} */
    public function pauseContact(int $spaceId, int $contactId, bool $paused): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $this->contact($spaceId, $contactId);
        $this->writer->update('lf_contacts', ['reminders_paused_at' => $paused ? $this->clock->timestamp() : null],
            ['id' => $contactId, 'space_id' => $spaceId]);
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(),
            'action' => $paused ? 'reminders.contact_paused' : 'reminders.contact_resumed', 'entity' => 'contact', 'entity_id' => $contactId,
            'occurred_at' => $this->clock->timestamp()]);
        return ['contactId' => $contactId, 'paused' => $paused];
    }

    /**
     * Automatic reminders of every approved workspace, as the manager who approved them: without that person's
     * access nothing is sent. An explicit day (tests) applies to all and ignores the hours.
     *
     * @return array{sent:int,failed:int,skipped:int}
     */
    public function sendDue(string $day = ''): array {
        $summary = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        foreach ($this->settings->enabledSpaces() as $spaceId) {
            $hour = (int)$this->clock->now()->setTimezone($this->clock->timeZone($spaceId))->format('G');
            if ($day === '' && ($hour < self::HOURS[0] || $hour >= self::HOURS[1])) {
                continue;
            }
            $rules = $this->settings->read($spaceId);
            $actor = $rules['enabled'] ? $this->users->get((string)$rules['approvedBy']) : null;
            if ($actor === null || !$actor->isEnabled()) {
                continue;
            }
            $previous = $this->session->getUser();
            try {
                $this->session->setUser($actor);
                $this->access->requireFinancialCapability($spaceId, 'workspace.configure');
                $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
                foreach ($this->remind($spaceId, $day !== '' ? $day : $this->clock->today($spaceId), $rules) as $key => $value) {
                    $summary[$key] += $value;
                }
            } catch (DomainException $e) {
                $this->logger->info('LibreFinance reminders of a workspace did not run', ['app' => 'librefinance', 'spaceId' => $spaceId, 'reason' => $e->getMessage()]);
            } finally {
                $this->session->setUser($previous);
            }
        }
        return $summary;
    }

    /** @param array<string,mixed> $rules @return array{sent:int,failed:int,skipped:int} */
    private function remind(int $spaceId, string $today, array $rules): array {
        $summary = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        [$from, $through] = ReminderRules::dueRange($today, $rules['before'], $rules['after']);
        $approvedOn = $this->clock->dateOf((int)$rules['approvedAt'], $spaceId);
        $after = 0;
        do {
            $rows = $this->candidates($spaceId, $from, $through, $after);
            foreach ($rows as $row) {
                $after = (int)$row['id'];
                $reminder = ReminderRules::due((string)$row['due_on'], $today, $approvedOn, $rules['before'], $rules['after']);
                if ($reminder === null) {
                    continue;
                }
                $key = ReminderRules::key($after, $reminder['kind'], $reminder['days'], (string)$row['due_on']);
                if ($this->byKey($spaceId, $key) !== null) {
                    continue;
                }
                $id = $this->claim($spaceId, (int)$row['contact_id'], $after, $reminder['kind'], $key, $this->access->uid());
                if ($id === null) {
                    continue;
                }
                $status = $this->countSince($spaceId, (int)$row['contact_id'], ['before', 'after'], self::LIMIT_WINDOW, $id) >= $rules['limitPerContact']
                    ? $this->finish($id, 'skipped', 'contact_limit')
                    : $this->deliver($spaceId, $id, $after, $reminder['kind'], null, true);
                $summary[$status]++;
                if (array_sum($summary) >= self::BATCH) {
                    return $summary;
                }
            }
        } while ($rows !== []);
        return $summary;
    }

    /** Open sales of one page, without the held ones. @return list<array<string,mixed>> */
    private function candidates(int $spaceId, string $from, string $through, int $afterId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('i.id', 'i.contact_id', 'i.due_on')->from('lfi_invoices', 'i')
            ->innerJoin('i', 'lf_contacts', 'c', $q->expr()->andX($q->expr()->eq('c.id', 'i.contact_id'), $q->expr()->eq('c.space_id', 'i.space_id')))
            ->leftJoin('i', 'lfi_reminder_holds', 'h', $q->expr()->andX($q->expr()->eq('h.invoice_id', 'i.id'), $q->expr()->eq('h.space_id', 'i.space_id')))
            ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('i.kind', $q->createNamedParameter('invoice')))
            ->andWhere($q->expr()->in('i.status', $q->createNamedParameter(self::OPEN, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->gte('i.due_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('i.due_on', $q->createNamedParameter($through)))
            ->andWhere($q->expr()->gt('i.id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('h.id'))->andWhere($q->expr()->isNull('c.reminders_paused_at'))
            ->orderBy('i.id', 'ASC')->setMaxResults(200);
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** Read everything again, then hand the message over. @return 'sent'|'failed'|'skipped' */
    private function deliver(int $spaceId, int $id, int $invoiceId, string $kind, ?string $language, bool $automatic): string {
        try {
            $attachment = $automatic ? $this->pdfs->latest($spaceId, $invoiceId) : $this->pdfs->forSending($spaceId, $invoiceId, $language);
            $invoice = $this->sale($spaceId, $invoiceId);
            $contact = $this->contact($spaceId, (int)$invoice['contact_id']);
            $problem = $automatic ? $this->reminderProblem($spaceId, $invoice, $contact) : self::invoiceProblem($invoice);
            if ($problem === null && $automatic && !$this->settings->read($spaceId)['enabled']) {
                $problem = 'reminders_stopped';
            }
            if ($problem !== null) {
                return $this->finish($id, 'skipped', $problem);
            }
            $to = $this->mailer->address($contact['email']);
            $message = $this->compose($spaceId, $invoice, $contact, $kind, $language);
            $this->writer->update('lfi_mails', ['recipient' => $to, 'language' => $message['language'], 'subject' => $message['subject'],
                'body' => $message['body'], 'attachment' => $attachment['name'] ?? null], ['id' => $id]);
            $this->mailer->send($to, $message, $message['replyTo'], $attachment === null ? null : $attachment + ['type' => 'application/pdf'], $automatic);
        } catch (DomainException $e) {
            return $this->finish($id, 'failed', $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('LibreFinance could not prepare a message', ['app' => 'librefinance', 'exception' => $e]);
            return $this->finish($id, 'failed', 'mail_failed');
        }
        return $this->finish($id, 'sent', null);
    }

    /** @return 'sent'|'failed'|'skipped' */
    private function finish(int $id, string $status, ?string $error): string {
        $this->writer->update('lfi_mails', ['status' => $status, 'error' => $error === null ? null : substr($error, 0, 64),
            'finished_at' => $this->clock->timestamp()], ['id' => $id]);
        return $status;
    }

    /** The row that makes a message unique, or null when somebody else has it. */
    private function claim(int $spaceId, int $contactId, ?int $invoiceId, string $kind, string $key, string $uid): ?int {
        if ($this->db->insertIgnoreConflict('lfi_mails', ['space_id' => $spaceId, 'contact_id' => $contactId, 'invoice_id' => $invoiceId,
            'kind' => $kind, 'send_key' => $key, 'status' => 'sending', 'actor_uid' => $uid, 'created_at' => $this->clock->timestamp()]) !== 1) {
            return null;
        }
        return (int)($this->byKey($spaceId, $key)['id'] ?? 0) ?: null;
    }

    /** @return ?array<string,mixed> */
    private function byKey(int $spaceId, string $key): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfi_mails')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('send_key', $q->createNamedParameter($key)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** Messages to a customer that went out or may have. @param list<string> $kinds */
    private function countSince(int $spaceId, int $contactId, array $kinds, int $seconds, int $except = 0): int {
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

    /**
     * @param array<string,mixed> $invoice
     * @param array{id:int,name:string,email:?string,paused:bool} $contact
     * @return array{language:string,subject:string,body:string,footer:string,replyTo:?string}
     */
    private function compose(int $spaceId, array $invoice, array $contact, string $kind, ?string $language): array {
        $language = DocumentText::requireLanguage($language ?? $this->documents->contactLanguage($spaceId, $contact['id'])
            ?? $this->documents->read($spaceId)['language']);
        $issuer = $this->pdfs->issuer($spaceId, (int)$invoice['id']);
        $precision = CurrencyMetadata::precision((string)$invoice['currency']);
        $money = static fn(int $minor): string => DocumentText::money($minor, (string)$invoice['currency'], $precision, $language);
        $values = ['customer' => $contact['name'], 'issuer' => $issuer['name'], 'number' => (string)$invoice['number'],
            'due_date' => DocumentText::date((string)$invoice['due_on'], $language), 'amount' => $money((int)$invoice['remaining_minor']),
            'total' => $money((int)$invoice['total_minor'])];
        $template = $this->settings->read($spaceId)['templates'][$language][$kind];
        $body = MailTemplates::fill($template['body'], $values);
        $payment = $this->pdfs->paymentText($spaceId, $invoice, $language);
        return ['language' => $language, 'subject' => MailTemplates::subject($template['subject'], $values),
            'body' => $payment === '' ? $body : $body . "\n\n" . $payment, 'footer' => $issuer['name'], 'replyTo' => $issuer['email']];
    }

    /** Why this invoice cannot be sent. @param array<string,mixed> $invoice */
    private static function invoiceProblem(array $invoice): ?string {
        return match ($invoice['status']) {
            'issued', 'partially_paid', 'paid' => null,
            'draft' => 'invoice_not_issued',
            default => 'invoice_cancelled',
        };
    }

    /** Why no reminder may go out now. @param array<string,mixed> $invoice @param array<string,mixed> $contact */
    private function reminderProblem(int $spaceId, array $invoice, array $contact): ?string {
        if (!in_array($invoice['status'], self::OPEN, true)) {
            return $invoice['status'] === 'paid' ? 'invoice_paid' : self::invoiceProblem($invoice);
        }
        if ((int)$invoice['remaining_minor'] <= 0) {
            return 'invoice_paid';
        }
        $hold = $this->hold($spaceId, (int)$invoice['id']);
        return $hold !== null ? 'invoice_' . $hold : ($contact['paused'] ? 'contact_paused' : null);
    }

    private function hold(int $spaceId, int $invoiceId): ?string {
        $q = $this->db->getQueryBuilder();
        $q->select('reason')->from('lfi_reminder_holds')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        $reason = $q->executeQuery()->fetchOne();
        return $reason === false ? null : (string)$reason;
    }

    /** @return array{id:int,name:string,email:?string,paused:bool} the customer as registered now */
    private function contact(int $spaceId, int $contactId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('name', 'email', 'reminders_paused_at')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('contact_not_found');
        }
        return ['id' => $contactId, 'name' => (string)$row['name'], 'email' => ((string)$row['email']) === '' ? null : (string)$row['email'],
            'paused' => $row['reminders_paused_at'] !== null];
    }

    /** Header of a sale as it is now. @return array<string,mixed> */
    private function sale(int $spaceId, int $invoiceId): array {
        $invoice = $this->invoices->show($spaceId, $invoiceId)['invoice'];
        if ($invoice['kind'] !== 'invoice') {
            throw new DomainException('invoice_pdf_sales_only');
        }
        return $invoice;
    }

    private static function kind(string $kind): string {
        if (!in_array($kind, MailTemplates::KINDS, true)) {
            throw new DomainException('invalid_mail_template');
        }
        return $kind;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function row(array $row): array {
        return ['id' => (int)$row['id'], 'kind' => (string)$row['kind'], 'status' => (string)$row['status'], 'error' => $row['error'],
            'recipient' => $row['recipient'], 'language' => $row['language'], 'subject' => $row['subject'], 'body' => $row['body'],
            'attachment' => $row['attachment'], 'actorUid' => (string)$row['actor_uid'], 'createdAt' => (int)$row['created_at'],
            'finishedAt' => $row['finished_at'] === null ? null : (int)$row['finished_at']];
    }
}
