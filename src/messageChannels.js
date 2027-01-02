/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

export const CHANNELS = ['signal', 'telegram', 'sms', 'xmpp', 'whatsappbusiness', 'gowhatsapp']
const NAMES = { signal: 'Signal', telegram: 'Telegram', sms: 'SMS', xmpp: 'XMPP', whatsappbusiness: 'WhatsApp Business', gowhatsapp: 'WhatsApp Web' }

/** @param admin The administrator needs to tell the two WhatsApp ways apart; the person does not. */
export const channelName = (channel, admin = false) => admin ? NAMES[channel] || channel
  : NAMES[channel]?.replace(/^WhatsApp .*/, 'WhatsApp') || channel

export function addressLabel(channel) {
  if (channel === 'telegram') return t('librefinance', 'Telegram user name or number')
  if (channel === 'xmpp') return t('librefinance', 'XMPP address, such as name@example.org')
  return t('librefinance', 'Phone number with country code, such as +55 11 90000-0000')
}

/** What is known about the last message. "Sent" is never "delivered". */
export function lastMessage(last, now = Date.now() / 1000) {
  if (!last) return ''
  if (last.status === 'sent') return t('librefinance', 'The last message was handed to the messaging service. Delivery is not confirmed.')
  if (last.status === 'failed') return t('librefinance', 'The last message could not be sent. The reminder is in your Nextcloud notifications.')
  return now - last.at < 600 ? '' : t('librefinance', 'It is not known whether the last message was sent.')
}

/** Text of the fixed error codes of the server, or an empty string. */
export function messageFailure(code) {
  if (code === 'invalid_message_contact') return t('librefinance', 'Type a valid address of one person. Phone numbers need the country code.')
  if (code === 'invalid_message_code') return t('librefinance', 'The code is wrong or has expired. After 5 tries, ask for another code.')
  if (code === 'message_not_sent') return t('librefinance', 'The messaging service did not accept the message. Check the address or try again later.')
  if (code === 'invalid_message_channel' || code === 'message_channel_unavailable') return t('librefinance', 'This channel is not available.')
  if (code === 'invalid_message_template') return t('librefinance', 'WhatsApp Business needs the name and the language of an approved template.')
  return ''
}
