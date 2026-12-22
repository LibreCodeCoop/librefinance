<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Contact name preceded by its image: logo or photo, photo of its Nextcloud account, or initials.
import { computed, inject, watch } from 'vue'
import LfRecordLogo from './LfRecordLogo.vue'

const props = defineProps({
  id: { type: [Number, String], default: 0 },
  // Name the caller already has; without it, the contact's current name is shown.
  name: { type: String, default: '' },
})
const { contacts, contactNextAfterId, otherContacts, otherContactsRound, loadOtherContacts } = inject('lfWorkspace')
const byId = record => Number(record.id) === Number(props.id)
const contact = computed(() => contacts.value.find(byId) ?? otherContacts?.value.find(byId))
// The contact may be beyond the page of contacts loaded with the workspace.
watch(() => Number(props.id) > 0 && !contact.value && contactNextAfterId?.value
  && otherContactsRound.value + ':' + contactNextAfterId.value,
  missing => { if (missing) loadOtherContacts?.() }, { immediate: true })
const label = computed(() => props.name || contact.value?.name || (Number(props.id) ? '#' + props.id : '—'))
</script>
<template>
  <span class="lf-contact-name">
    <LfRecordLogo v-if="Number(id)" kind="contacts" :record="contact ?? { name: label }" :size="24" />
    <span>{{ label }}</span>
  </span>
</template>
<style scoped>
.lf-contact-name { display: inline-flex; align-items: center; gap: 6px; }
</style>
