<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { onMounted, ref } from 'vue'
import axios from '@nextcloud/axios'
import { getCanonicalLocale, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { PROJECT_LINKS } from '../about.js'
import { backupKindLabel, backupStateLabel, backupStateType } from './backupStatus.js'

const status = ref(null)
const busy = ref(false)
const problem = ref('')
const url = path => generateUrl('/apps/librefinance/api/backup-status' + path)
const when = seconds => new Date(seconds * 1000).toLocaleString(getCanonicalLocale(), { dateStyle: 'medium', timeStyle: 'short' })

async function run(request) {
  busy.value = true
  problem.value = ''
  try {
    status.value = (await request()).data
  } catch {
    problem.value = t('librefinance', 'Could not load the backup reports.')
  } finally {
    busy.value = false
  }
}
const setServices = visible => run(() => axios.put(url('/paid-services'), { visible }))
onMounted(() => run(() => axios.get(url(''))))
</script>

<template>
  <div class="lf-admin-card" data-testid="backup-status" :aria-busy="busy">
    <h3>{{ t('librefinance', 'Backups') }}</h3>
    <p>{{ t('librefinance', 'LibreFinance does not make or check backups. It shows only what your backup tool reported.') }}</p>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <template v-if="status">
      <NcNoteCard v-for="entry in status.kinds" :key="entry.kind" :type="backupStateType(entry.state)"
        :heading="backupKindLabel(entry.kind)" :data-state="entry.state">
        {{ backupStateLabel(entry) }}
        <template v-if="entry.at">
          <br>{{ t('librefinance', '{date}, by {tool}', { date: when(entry.at), tool: entry.tool }, { escape: false, sanitize: false }) }}
        </template>
        <template v-if="entry.lastSuccessAt && entry.lastSuccessAt !== entry.at">
          <br>{{ t('librefinance', 'Last successful report: {date}', { date: when(entry.lastSuccessAt) }, { escape: false, sanitize: false }) }}
        </template>
      </NcNoteCard>
      <p>
        <a :href="PROJECT_LINKS.backup" target="_blank" rel="noreferrer noopener">{{ t('librefinance', 'Backup and restore guide') }}</a>
        <template v-if="status.paidServices"> · <a :href="PROJECT_LINKS.professional" target="_blank"
          rel="noreferrer noopener">{{ t('librefinance', 'Professional help with backups (paid)') }}</a></template>
      </p>
      <p class="lf-admin-hint">{{ t('librefinance', 'A backup does not replace the records and documents that the law requires you to keep.') }}</p>
      <NcCheckboxRadioSwitch type="switch" :model-value="status.paidServices" :disabled="busy" @update:model-value="setServices">
        {{ t('librefinance', 'Show links to paid services here and on the help page') }}
      </NcCheckboxRadioSwitch>
    </template>
  </div>
</template>
