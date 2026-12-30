<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import LfPageHeader from '../components/LfPageHeader.vue'
import { financeError } from '../services/api.js'
import { PROJECT_LINKS, helpPaths, technicalDetails } from '../about.js'

// Nothing here is loaded from outside this server; the links open only when followed.
const w = inject('lfWorkspace')
const about = ref(null)
const problem = ref('')
const notice = ref('')
const details = computed(() => about.value ? technicalDetails(about.value, navigator.userAgent) : '')
const paths = computed(() => helpPaths(about.value ?? {}))

async function load() {
  problem.value = ''
  try {
    about.value = await w.call('GET', '/api/about')
  } catch (error) {
    problem.value = financeError(error)
  }
}

async function copy() {
  notice.value = ''
  problem.value = ''
  try {
    await navigator.clipboard.writeText(details.value)
    notice.value = t('librefinance', 'Technical details copied.')
  } catch {
    problem.value = t('librefinance', 'Could not copy. Select the text and copy it.')
  }
}

onMounted(load)
</script>

<template>
  <div class="lf-view" :class="{ 'lf-about-alone': !w.space.value }" data-testid="about">
    <LfPageHeader :title="t('librefinance', 'About and help')"
      :description="t('librefinance', 'Who develops LibreFinance, which version is running and where to get help.')" />
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcLoadingIcon v-if="!about && !problem" :size="32" />
    <NcButton v-if="!about && problem" @click="load">{{ t('librefinance', 'Try again') }}</NcButton>
    <template v-if="about">
      <section v-if="about.support" class="lf-surface" data-testid="own-support">
        <h2>{{ t('librefinance', 'Support in your organization') }}</h2>
        <p><strong>{{ about.support.name }}</strong></p>
        <p v-if="about.support.notes" class="lf-about-notes">{{ about.support.notes }}</p>
        <ul class="lf-about-list">
          <li v-if="about.support.url"><a :href="about.support.url" target="_blank" rel="noreferrer noopener">{{ about.support.url }}</a></li>
          <li v-if="about.support.email"><a :href="'mailto:' + about.support.email">{{ about.support.email }}</a></li>
          <li v-if="about.support.phone"><a :href="'tel:' + about.support.phone.replace(/[^0-9+]/g, '')">{{ about.support.phone }}</a></li>
        </ul>
      </section>
      <section class="lf-surface">
        <h2>{{ t('librefinance', 'Get help') }}</h2>
        <NcNoteCard type="warning">
          {{ t('librefinance', 'Issues are public. Never post amounts, names, documents, bank details, credentials or screenshots with financial data.') }}
        </NcNoteCard>
        <div class="lf-about-paths">
          <article v-for="path in paths" :key="path.key" :data-help="path.key">
            <h3>{{ path.title }}</h3>
            <p>{{ path.text }}</p>
            <NcButton :href="path.href" target="_blank" rel="noreferrer noopener">{{ path.action }}</NcButton>
          </article>
        </div>
      </section>
      <section class="lf-surface">
        <h2>{{ t('librefinance', 'Technical details') }}</h2>
        <p>{{ t('librefinance', 'This is exactly what is copied: versions and your browser, without financial data, names or addresses.') }}</p>
        <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
        <NcTextArea :model-value="details" :label="t('librefinance', 'Details for a problem report')" readonly
          resize="vertical" :rows="6" data-testid="technical-details" />
        <NcButton variant="primary" @click="copy">{{ t('librefinance', 'Copy technical details') }}</NcButton>
      </section>
      <section class="lf-surface">
        <h2>{{ t('librefinance', 'About LibreFinance') }}</h2>
        <dl class="lf-about-facts">
          <dt>{{ t('librefinance', 'Version') }}</dt><dd>{{ about.version }}</dd>
          <dt>{{ t('librefinance', 'Developer') }}</dt>
          <dd><a :href="PROJECT_LINKS.developer" target="_blank" rel="noreferrer noopener">LibreCode</a></dd>
          <dt>{{ t('librefinance', 'License') }}</dt>
          <dd><a :href="PROJECT_LINKS.license" target="_blank" rel="noreferrer noopener">AGPL-3.0-or-later</a></dd>
          <dt>{{ t('librefinance', 'Source code') }}</dt>
          <dd><a :href="PROJECT_LINKS.source" target="_blank" rel="noreferrer noopener">github.com/LibreCodeCoop/librefinance</a></dd>
          <dt>{{ t('librefinance', 'Installed extensions') }}</dt>
          <dd>
            <ul v-if="about.extensions.length" class="lf-about-list">
              <li v-for="extension in about.extensions" :key="extension.id">{{ extension.name }} {{ extension.version }}</li>
            </ul>
            <template v-else>{{ t('librefinance', 'None') }}</template>
          </dd>
        </dl>
      </section>
    </template>
  </div>
</template>

<style scoped>
/* Without a workspace there is no bar on top: leave room for the navigation toggle. */
.lf-about-alone { padding-block-start: var(--default-clickable-area); }
.lf-about-notes { white-space: pre-line; }
.lf-about-list { list-style: none; margin: 0; padding: 0; }
.lf-about-list a, .lf-about-facts a { text-decoration: underline; overflow-wrap: anywhere; }
.lf-about-paths { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 260px), 1fr));
  gap: calc(4 * var(--default-grid-baseline)); }
.lf-about-paths article { display: flex; flex-direction: column; align-items: flex-start; gap: var(--default-grid-baseline); }
.lf-about-paths p { flex: 1; }
.lf-about-facts { display: grid; grid-template-columns: max-content 1fr; gap: var(--default-grid-baseline) calc(4 * var(--default-grid-baseline)); }
.lf-about-facts dt { width: auto; padding: 0; text-align: start; color: var(--color-text-maxcontrast); }
.lf-about-facts dd { width: auto; margin: 0; padding: 0; }
</style>
