<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// The sales and the rule behind a commission; the amounts add up to the total shown above them.
import { t } from '@nextcloud/l10n'
import { basisLabel, formatRate } from '../commissions.js'
import { formatLedgerDate } from '../date.js'

defineProps({
  person: { type: Object, required: true },
  money: { type: Function, required: true },
})
</script>

<template>
  <div class="lf-table-scroll"><table class="lf-data-table" data-testid="commission-lines">
    <thead><tr><th scope="col">{{ t('librefinance', 'Date') }}</th><th scope="col">{{ t('librefinance', 'Invoice') }}</th>
      <th scope="col">{{ t('librefinance', 'Item') }}</th><th scope="col">{{ t('librefinance', 'Rule') }}</th>
      <th scope="col" class="lf-numeric">{{ t('librefinance', 'Calculated on') }}</th>
      <th scope="col" class="lf-numeric">{{ t('librefinance', 'Commission') }}</th></tr></thead>
    <tbody>
      <tr v-if="person.carryInMinor">
        <td colspan="5">{{ t('librefinance', 'Balance of earlier months, still to be deducted') }}</td>
        <td class="lf-numeric">{{ money(person.carryInMinor) }}</td>
      </tr>
      <tr v-for="line in person.lines" :key="line.kind + line.source + line.lineNo">
        <td>{{ formatLedgerDate(line.sourceOn) }}</td>
        <td>{{ line.invoiceNumber }}</td>
        <td>{{ line.product }}<small v-if="line.kind === 'adjustment'" class="lf-muted"> · {{ line.basis === 'invoiced'
          ? t('librefinance', 'Adjustment: invoice cancelled') : t('librefinance', 'Adjustment: payment reversed') }}</small></td>
        <td>{{ formatRate(line.rateBps) }} {{ basisLabel(line.basis) }}</td>
        <td class="lf-numeric">{{ money(line.baseMinor) }}</td>
        <td class="lf-numeric">{{ money(line.commissionMinor) }}</td>
      </tr>
    </tbody>
  </table></div>
</template>
