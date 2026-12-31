<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Mail;

use DomainException;
use OCA\LibreFinance\Domain\Documents\DocumentText;
use OCP\Mail\Headers\AutoSubmitted;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/** One message to one customer, through the e-mail server the administrator configured in Nextcloud. */
final class CustomerMailer {
    public function __construct(private IMailer $mailer, private LoggerInterface $logger) {}

    /** The registered address, or a DomainException that says what is wrong with it. */
    public function address(?string $email): string {
        $email = trim((string)$email);
        if ($email === '') {
            throw new DomainException('mail_no_address');
        }
        if (preg_match('/[\s,;<>]/', $email) === 1 || !$this->mailer->validateMailAddress($email)) {
            throw new DomainException('mail_invalid_address');
        }
        return $email;
    }

    /**
     * Returns when the server accepted the message. That is not proof that it was delivered or read.
     *
     * @param array{subject:string,body:string,footer:string} $text plain text of ours and of users; escaped here
     * @param ?array{content:string,name:string,type:string} $attachment
     */
    public function send(string $to, array $text, ?string $replyTo, ?array $attachment, bool $automatic): void {
        $template = $this->mailer->createEMailTemplate('librefinance.customer');
        $template->setSubject($text['subject']);
        $template->addHeader();
        $template->addHeading(DocumentText::html($text['subject']), $text['subject']);
        foreach (preg_split('/\n{2,}/', trim($text['body'])) ?: [] as $paragraph) {
            $template->addBodyText(DocumentText::html($paragraph), $paragraph);
        }
        $template->addFooter(DocumentText::html($text['footer']));
        try {
            $message = $this->mailer->createMessage();
            $message->setTo([$to]);
            $message->useTemplate($template);
            if ($replyTo !== null && $this->mailer->validateMailAddress($replyTo)) {
                $message->setReplyTo([$replyTo]);
            }
            if ($automatic) {
                $message->setAutoSubmitted(AutoSubmitted::VALUE_AUTO_GENERATED);
            }
            if ($attachment !== null) {
                $message->attach($this->mailer->createAttachment($attachment['content'], $attachment['name'], $attachment['type']));
            }
            $refused = $this->mailer->send($message);
        } catch (\Throwable $e) {
            // The message may hold the address and the text: only the kind of failure is logged.
            $this->logger->warning('LibreFinance could not send a message to a customer', ['app' => 'librefinance', 'failure' => $e::class]);
            throw new DomainException('mail_not_accepted', previous: $e);
        }
        if ($refused !== []) {
            throw new DomainException('mail_not_accepted');
        }
    }
}
