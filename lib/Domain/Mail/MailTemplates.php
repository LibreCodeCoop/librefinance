<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Mail;

use DomainException;
use OCA\LibreFinance\Domain\Documents\DocumentText;

/** Text of the messages to customers: defaults in each language and the closed list of values a template may use. */
final class MailTemplates {
    /** invoice: the document itself; before and after: reminders relative to the due date. */
    public const KINDS = ['invoice', 'before', 'after'];
    public const FIELDS = ['customer', 'issuer', 'number', 'due_date', 'amount', 'total'];
    public const SUBJECT_LIMIT = 150;
    public const BODY_LIMIT = 4000;

    private const DEFAULTS = [
        'pt_BR' => [
            'invoice' => ['subject' => 'Fatura {number} de {issuer}',
                'body' => "Olá, {customer}.\n\nSegue a fatura {number}, no valor de {total}, com vencimento em {due_date}."],
            'before' => ['subject' => 'Lembrete: a fatura {number} vence em {due_date}',
                'body' => "Olá, {customer}.\n\nA fatura {number} vence em {due_date}. O valor em aberto é {amount}.\n\n"
                    . 'Se você já pagou, desconsidere esta mensagem.'],
            'after' => ['subject' => 'Fatura {number} em aberto',
                'body' => "Olá, {customer}.\n\nNão identificamos o pagamento da fatura {number}, que venceu em {due_date}. "
                    . "O valor em aberto é {amount}.\n\nSe você já pagou, desconsidere esta mensagem."],
        ],
        'en' => [
            'invoice' => ['subject' => 'Invoice {number} from {issuer}',
                'body' => "Hello, {customer}.\n\nHere is invoice {number} for {total}, due on {due_date}."],
            'before' => ['subject' => 'Reminder: invoice {number} is due on {due_date}',
                'body' => "Hello, {customer}.\n\nInvoice {number} is due on {due_date}. The open amount is {amount}.\n\n"
                    . 'If you have already paid, please ignore this message.'],
            'after' => ['subject' => 'Invoice {number} is still open',
                'body' => "Hello, {customer}.\n\nWe have not found the payment of invoice {number}, which was due on {due_date}. "
                    . "The open amount is {amount}.\n\nIf you have already paid, please ignore this message."],
        ],
    ];

    /** @return array<string,array<string,array{subject:string,body:string}>> */
    public static function defaults(): array {
        return self::DEFAULTS;
    }

    /**
     * Complete set from user input. An empty text takes the default back.
     *
     * @return array<string,array<string,array{subject:string,body:string}>>
     */
    public static function normalize(mixed $input): array {
        if (!is_array($input) || array_diff(array_keys($input), DocumentText::LANGUAGES) !== []) {
            throw new DomainException('invalid_mail_template');
        }
        $out = [];
        foreach (self::DEFAULTS as $language => $kinds) {
            $given = $input[$language] ?? [];
            if (!is_array($given) || array_diff(array_keys($given), self::KINDS) !== []) {
                throw new DomainException('invalid_mail_template');
            }
            foreach ($kinds as $kind => $default) {
                $out[$language][$kind] = ['subject' => self::text($given[$kind]['subject'] ?? null, self::SUBJECT_LIMIT, false) ?? $default['subject'],
                    'body' => self::text($given[$kind]['body'] ?? null, self::BODY_LIMIT, true) ?? $default['body']];
            }
        }
        return $out;
    }

    /** One pass over the template: a value that looks like a field is never replaced again. @param array<string,string> $values */
    public static function fill(string $template, array $values): string {
        return (string)preg_replace_callback('/\{([a-z_]+)\}/', static fn(array $m): string => $values[$m[1]] ?? $m[0], $template);
    }

    /** Header text on one line, whatever the values bring. @param array<string,string> $values */
    public static function subject(string $template, array $values): string {
        return mb_substr(trim((string)preg_replace('/[\p{Cc}\s]+/u', ' ', self::fill($template, $values))), 0, 250);
    }

    private static function text(mixed $value, int $limit, bool $lines): ?string {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new DomainException('invalid_mail_template');
        }
        $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
        preg_match_all('/\{([^{}]*)\}/', $value, $fields);
        if (mb_strlen($value) > $limit || preg_match('/\p{Cc}/u', $lines ? str_replace("\n", '', $value) : $value) === 1
            || array_diff($fields[1], self::FIELDS) !== []) {
            throw new DomainException('invalid_mail_template');
        }
        return $value === '' ? null : $value;
    }
}
