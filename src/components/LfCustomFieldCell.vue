<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
// One custom field value in a list cell.
import { t } from '@nextcloud/l10n'
import LfContactName from './LfContactName.vue'
import { fieldText } from '../customFields.js'
import { formatLedgerDate } from '../date.js'
defineProps({
  field: { type: Object, required: true },
  value: { type: [String, Number, Boolean], default: null },
})
const text = (field, value) => fieldText(field, value, { yes: t('librefinance', 'Yes'), no: t('librefinance', 'No'),
  formatDate: formatLedgerDate })
</script>
<template>
  <LfContactName v-if="field.type === 'contact' && Number(value)" :id="value" />
  <span v-else>{{ text(field, value) || '—' }}</span>
</template>
