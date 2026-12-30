<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace LibreFinance\Tests\Integration;

use OCP\Mail\IAttachment;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Server;

/** Takes the place of the mailer in this process: messages are built for real and kept, never sent. */
final class RecordingMailer implements IMailer {
    /** @var list<\OC\Mail\Message> */
    public array $sent = [];
    public bool $refuse = false;
    public function __construct(private IMailer $real) {}
    public function createMessage(): IMessage { return $this->real->createMessage(); }
    public function createAttachment($data = null, $filename = null, $contentType = null): IAttachment {
        return $this->real->createAttachment($data, $filename, $contentType);
    }
    public function createAttachmentFromPath(string $path, $contentType = null): IAttachment { return $this->real->createAttachmentFromPath($path, $contentType); }
    public function createEMailTemplate(string $emailId, array $data = []): IEMailTemplate { return $this->real->createEMailTemplate($emailId, $data); }
    public function send(IMessage $message): array {
        if ($this->refuse) {
            return array_values($message->getTo());
        }
        // The real mailer completes the message like this just before it sends.
        if ($message->getFrom() === []) {
            $message->setFrom([\OCP\Util::getDefaultEmailAddress('no-reply') => 'Nextcloud']);
        }
        $message->setRecipients();
        $this->sent[] = $message;
        return [];
    }
    public function validateMailAddress(string $email): bool { return $this->real->validateMailAddress($email); }

    public static function install(): self {
        $mailer = new self(Server::get(IMailer::class));
        \OC::$server->registerService(IMailer::class, static fn(): IMailer => $mailer);
        return $mailer;
    }
}
