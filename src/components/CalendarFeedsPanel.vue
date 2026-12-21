<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfSelect from './LfSelect.vue'
import { financeError } from '../services/api.js'
import { calendarErrorLabel, calendarTarget } from '../calendarFeeds.js'

// Financial dates (due dates of titles, drafts and approved recurrences) in the
// person's own calendars, through CalDAV: no calendar app is required.
const w = inject('lfWorkspace')
const feeds = ref([])
const calendars = ref([])
const copyAvailable = ref(false)
const loading = ref(false)
const busy = ref(0)
const problem = ref('')
const notice = ref('')
const choice = ref({})

const targetOptions = computed(() => [
  { value: 'off', label: t('librefinance', 'Not shown in calendars') },
  { value: 'calendar', label: t('librefinance', 'Separate read-only calendar') },
  ...(copyAvailable.value ? [
    { value: 'copy:0', label: t('librefinance', 'Copy into a new calendar for this workspace') },
    ...calendars.value.map(c => ({ value: 'copy:' + c.id,
      label: t('librefinance', 'Copy into my calendar "{name}"', { name: c.name }, { escape: false, sanitize: false }) })),
  ] : []),
])

async function load() {
  loading.value = true
  problem.value = ''
  try {
    const data = await w.call('GET', '/api/calendar-feeds')
    feeds.value = data.feeds
    calendars.value = data.calendars
    copyAvailable.value = data.copyAvailable
    choice.value = Object.fromEntries(data.feeds.map(f => [f.spaceId, calendarTarget(f)]))
  } catch (error) {
    problem.value = financeError(error)
  } finally {
    loading.value = false
  }
}

async function save(feed, value) {
  if (busy.value) return
  const [mode, id] = String(value).split(':')
  busy.value = feed.spaceId
  problem.value = ''
  notice.value = ''
  try {
    const saved = await w.call('PUT', '/api/spaces/' + Number(feed.spaceId) + '/calendar-feed',
      { mode, calendarId: Number(id || 0) })
    if (saved.lastError) {
      problem.value = calendarErrorLabel(saved.lastError)
    } else {
      notice.value = mode === 'off'
        ? t('librefinance', 'Financial dates of {name} were removed from your calendars.', { name: feed.name }, { escape: false, sanitize: false })
        : t('librefinance', 'Financial dates of {name} now appear in your calendars.', { name: feed.name }, { escape: false, sanitize: false })
    }
    await load()
  } catch (error) {
    problem.value = financeError(error)
    choice.value = { ...choice.value, [feed.spaceId]: calendarTarget(feed) }
  } finally {
    busy.value = 0
  }
}

async function copyAddress(feed) {
  try {
    await navigator.clipboard.writeText(feed.davUrl)
    notice.value = t('librefinance', 'CalDAV address copied.')
  } catch {
    problem.value = t('librefinance', 'Could not copy. Address: {url}', { url: feed.davUrl }, { escape: false, sanitize: false })
  }
}

onMounted(load)
</script>

<template>
  <section class="lf-surface" :aria-busy="loading">
    <div class="lf-section-heading">
      <div>
        <h2>{{ t('librefinance', 'Financial dates in my calendars') }}</h2>
        <p>{{ t('librefinance', 'Show due dates of open titles, drafts and approved recurrences in the Nextcloud calendar, on the phone or in any CalDAV client. Only you see your choice. Events follow the books: change the entry in LibreFinance, not in the calendar.') }}</p>
      </div>
    </div>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <ul class="lf-calendar-feeds">
      <li v-for="feed in feeds" :key="feed.spaceId" class="lf-calendar-feed">
        <LfSelect :id="'lf-calendar-feed-' + feed.spaceId" :model-value="choice[feed.spaceId]"
          :label="feed.name" :options="targetOptions" :disabled="busy !== 0"
          @update:model-value="value => { choice = { ...choice, [feed.spaceId]: value }; save(feed, value) }" />
        <p v-if="feed.mode === 'copy' && feed.lastError" class="lf-muted" role="status">
          {{ calendarErrorLabel(feed.lastError) }}
        </p>
        <NcButton v-if="feed.mode === 'calendar'" variant="tertiary" @click="copyAddress(feed)">
          {{ t('librefinance', 'Copy CalDAV address') }}
        </NcButton>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.lf-calendar-feeds { list-style: none; margin: 0; padding: 0; display: grid; gap: calc(2 * var(--default-grid-baseline)); }
.lf-calendar-feed { display: flex; flex-wrap: wrap; align-items: end; gap: var(--default-grid-baseline); }
</style>
