/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { documentCounterparts } from '../categories.js'
import { latestRequest } from '../latestRequest.js'
import { financeError, financeRead } from '../services/api.js'
import { MAX_GROUP, groupBillChoices, groupCounterpart } from '../statementRecord.js'

const MAX_PAGES = 5

/** Open bills of one direction to tick, each with an amount and the account it is classified in. */
export function useOpenBills(w, incoming) {
  const spaceId = computed(() => Number(w.activeId.value))
  const direction = computed(() => incoming.value ? 'income' : 'expense')
  let alive = true
  const request = latestRequest()
  onBeforeUnmount(() => { alive = false; request.stop() })

  const bills = ref([])
  const loading = ref(false)
  const loadError = ref('')
  const search = ref('')
  const more = ref(false)
  let generation = 0
  async function load() {
    const token = ++generation
    const signal = request.start()
    const query = new URLSearchParams({ state: 'planned', direction: incoming.value ? 'in' : 'out' })
    if (search.value.trim()) query.set('search', search.value.trim())
    loading.value = true
    loadError.value = ''
    try {
      const items = []
      let cursor = null
      for (let page = 0; page < MAX_PAGES; page++) {
        const result = await financeRead('librefinance', spaceId.value, '/activity?' + query.toString(), signal)
        if (!alive || token !== generation) return
        items.push(...result.items)
        cursor = result.nextCursor
        if (!cursor) break
        query.set('cursor', cursor)
      }
      bills.value = groupBillChoices(items, incoming.value ? 1 : -1)
      more.value = Boolean(cursor)
    } catch (cause) {
      if (!alive || token !== generation) return
      bills.value = []
      loadError.value = financeError(cause)
    } finally {
      if (alive && token === generation) loading.value = false
    }
  }
  load()
  function interruptSearch() {
    if (!loading.value) return
    generation++
    request.stop()
  }
  function applySearch(value) {
    if (value === search.value && !loading.value) return
    search.value = value
    load()
  }

  // Ticked bills stay while another search is shown: { bill, text }.
  const chosen = ref([])
  const entryOf = bill => chosen.value.find(entry => entry.bill.obligationId === bill.obligationId)
  const shown = computed(() => [...chosen.value.map(entry => entry.bill),
    ...bills.value.filter(bill => !entryOf(bill))])
  function toggle(bill, on) {
    if (!on) chosen.value = chosen.value.filter(entry => entry.bill.obligationId !== bill.obligationId)
    else if (!entryOf(bill) && chosen.value.length < MAX_GROUP) {
      chosen.value = [...chosen.value, { bill, text: w.amountInput(Math.abs(Number(bill.amountMinor))) }]
    }
  }
  function minorOf(entry) {
    try { return w.parseMoney(entry.text) } catch { return 0 }
  }
  const amountValid = entry => minorOf(entry) > 0 && minorOf(entry) <= Math.abs(Number(entry.bill.amountMinor))
  const sum = computed(() => chosen.value.reduce((value, entry) => value + minorOf(entry), 0))

  const counterId = ref(0)
  const counterChoices = computed(() => documentCounterparts(w.accounts.value, w.categoryRecords.value, direction.value, null)
    .map(account => ({ value: Number(account.id), label: account.name })))
  watch(counterChoices, options => {
    if (!options.some(option => option.value === Number(counterId.value))) {
      counterId.value = options.length === 1 ? options[0].value : 0
    }
  }, { immediate: true })
  const ownCounter = bill => groupCounterpart(bill, w.accounts.value, w.categoryRecords.value, direction.value)
  // Asked once, for the bills whose category does not tell the account.
  const asksCounter = computed(() => counterChoices.value.length > 1 && chosen.value.some(entry => !ownCounter(entry.bill)))
  const counterOf = bill => ownCounter(bill) || Number(counterId.value)

  return { loading, loadError, search, more, load, interruptSearch, applySearch, chosen, entryOf, shown, toggle,
    minorOf, amountValid, sum, counterId, counterChoices, asksCounter, counterOf }
}
