<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { financeError } from '../services/api.js'
import { appearance } from '../appearance.js'

// The person's own theme for these screens only. The Nextcloud theme does not change.
const w = inject('lfWorkspace')
const busy = ref(false)
const problem = ref('')
const options = [
  { value: 'nextcloud', label: t('librefinance', 'Same as Nextcloud') },
  { value: 'light', label: t('librefinance', 'Light') },
  { value: 'dark', label: t('librefinance', 'Dark') },
]

async function choose(theme) {
  if (busy.value || theme === appearance.theme) return
  busy.value = true
  problem.value = ''
  try {
    const saved = await w.call('PUT', '/api/appearance', { theme })
    appearance.theme = saved.theme
    appearance.enforced = saved.enforced
  } catch (error) {
    problem.value = financeError(error)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="lf-section" data-testid="appearance" aria-labelledby="lf-appearance-heading">
    <h3 id="lf-appearance-heading">{{ t('librefinance', 'Theme') }}</h3>
    <p class="lf-muted">{{ t('librefinance', 'Only for you and only in LibreFinance. High contrast and reduced motion chosen in Nextcloud or in your system are always kept.') }}</p>
    <NcNoteCard v-if="problem" type="error">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="appearance.enforced" type="info">{{ t('librefinance', 'The administrator chose one theme for everyone, so this choice has no effect now.') }}</NcNoteCard>
    <div role="radiogroup" aria-labelledby="lf-appearance-heading" class="lf-appearance-options">
      <NcCheckboxRadioSwitch v-for="option in options" :key="option.value" type="radio" name="lf-theme"
        :value="option.value" :model-value="appearance.theme" :disabled="appearance.enforced"
        @update:model-value="choose">{{ option.label }}</NcCheckboxRadioSwitch>
    </div>
    <p><a class="lf-appearance-link" :href="generateUrl('/settings/user/theming')">{{ t('librefinance', 'Nextcloud appearance and accessibility settings') }}</a></p>
  </section>
</template>

<style scoped>
.lf-appearance-options { display: flex; flex-wrap: wrap; gap: 0 calc(4 * var(--default-grid-baseline)); }
.lf-appearance-link { text-decoration: underline; }
</style>
