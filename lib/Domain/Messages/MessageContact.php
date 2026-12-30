<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Messages;

use DomainException;

/** Where a person receives messages: a channel of Two-Factor Gateway and the address in it. */
final class MessageContact {
    /** The WhatsApp ways are separate because their cost and risk are not the same. */
    public const CHANNELS = ['signal', 'telegram', 'sms', 'xmpp', 'whatsappbusiness', 'gowhatsapp'];

    /**
     * Only one person: groups are refused. The gateway puts some addresses in a web address,
     * so nothing that could change it is accepted.
     */
    public static function normalize(string $channel, string $address): string {
        $address = trim($address);
        [$address, $valid] = match ($channel) {
            'telegram' => [ltrim($address, '@'), '/^(?:[1-9][0-9]{4,15}|[A-Za-z][A-Za-z0-9_]{4,31})$/D'],
            'xmpp' => [$address, '/^[A-Za-z0-9._+-]{1,64}@[A-Za-z0-9](?:[A-Za-z0-9.-]{0,180}[A-Za-z0-9])?$/D'],
            'signal', 'sms', 'whatsappbusiness', 'gowhatsapp' => [preg_replace('/[ ().-]/', '', $address), '/^\+[1-9][0-9]{7,14}$/D'],
            default => throw new DomainException('invalid_message_channel'),
        };
        if (preg_match($valid, (string)$address) !== 1) {
            throw new DomainException('invalid_message_contact');
        }
        return (string)$address;
    }

    /** Enough for the person to recognize it, and not to use it. */
    public static function mask(string $address): string {
        $keep = strlen($address) >= 8 ? 3 : 1;
        return str_repeat('*', max(4, strlen($address) - $keep)) . substr($address, -$keep);
    }
}
