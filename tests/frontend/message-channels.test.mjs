// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { CHANNELS, addressLabel, channelName, lastMessage, messageFailure } from '../../src/messageChannels.js'

test('the screen has the same channels as the server', () => {
  const php = readFileSync(new URL('../../lib/Domain/Messages/MessageContact.php', import.meta.url), 'utf8')
  assert.deepEqual(CHANNELS, [...php.match(/CHANNELS = \[(.*)\]/)[1].matchAll(/'(\w+)'/g)].map(match => match[1]))
  for (const channel of CHANNELS) assert.ok(addressLabel(channel))
})

test('only the administrator sees which WhatsApp it is', () => {
  assert.equal(channelName('gowhatsapp'), 'WhatsApp')
  assert.equal(channelName('gowhatsapp', true), 'WhatsApp Web')
  assert.equal(channelName('signal'), 'Signal')
})

test('sent is never shown as delivered', () => {
  assert.match(lastMessage({ status: 'sent', at: 1 }), /not confirmed/)
  assert.match(lastMessage({ status: 'failed', at: 1 }), /could not be sent/)
  assert.equal(lastMessage({ status: 'sending', at: 1000 }, 1100), '')
  assert.match(lastMessage({ status: 'sending', at: 1000 }, 9000), /not known/)
  assert.equal(lastMessage(null), '')
})

test('unknown error codes keep the general message', () => {
  assert.ok(messageFailure('invalid_message_code'))
  assert.equal(messageFailure('other'), '')
})
