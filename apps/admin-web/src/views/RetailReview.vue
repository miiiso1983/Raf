<script setup lang="ts">
import { StatePanel, formatDateTime, get, localized, post, useAction, useI18n, useResource } from '@rafgo/web-core'

interface QueueItem { id: string; retail_code: string; name: Record<string, string>; store_type: string; source: string; location: { lat: number; lng: number }; created_at: string; possible_duplicates: { id: string; retail_code: string }[] }
interface Claim { id: string; retail_code: string; location_name: Record<string, string>; organization_name: Record<string, string>; evidence_note: string; created_at: string }

const { t, locale } = useI18n()
const queue = useResource(() => get<{ data: QueueItem[] }>('/admin/retail/queue'))
const claims = useResource(() => get<{ data: Claim[] }>('/admin/retail/claims'))
const action = useAction()

async function decide(item: QueueItem, decision: 'verified' | 'rejected') {
  const reason = decision === 'rejected' ? window.prompt(t('common.reason')) : null
  if (decision === 'rejected' && !reason) return
  if (await action.run(() => post(`/admin/retail/locations/${item.id}/decision`, { decision, reason }))) queue.reload()
}
async function merge(item: QueueItem, survivor: { id: string; retail_code: string }) {
  const reason = window.prompt(t('retail.merge_reason'))
  if (!reason) return
  if (await action.run(() => post('/admin/retail/merge', { survivor_id: survivor.id, merged_id: item.id, reason }))) queue.reload()
}
async function decideClaim(c: Claim, decision: 'approved' | 'rejected') {
  if (await action.run(() => post(`/admin/retail/claims/${c.id}/decision`, { decision }))) claims.reload()
}
const mapLink = (l: { lat: number; lng: number }) => `https://www.google.com/maps?q=${l.lat},${l.lng}`
</script>

<template>
  <h1>{{ t('retail.queue') }}</h1>
  <p v-if="action.error.value" class="rg-banner rg-banner-danger" role="alert">{{ action.error.value.message }}</p>
  <StatePanel :loading="queue.loading.value" :error="queue.error.value" :empty="!queue.data.value?.data.length" @retry="queue.reload">
    <table class="rg-table">
      <thead><tr><th>RafGo ID</th><th>{{ t('common.name') }}</th><th>{{ t('retail.source') }}</th><th>{{ t('retail.possible_duplicates') }}</th><th>{{ t('common.actions') }}</th></tr></thead>
      <tbody>
        <tr v-for="r in queue.data.value?.data" :key="r.id">
          <td data-label="RafGo ID" dir="ltr" class="rg-num"><a :href="mapLink(r.location)" target="_blank" rel="noopener">{{ r.retail_code }}</a></td>
          <td :data-label="t('common.name')">{{ localized(r.name, locale) }}<div class="rg-muted">{{ formatDateTime(r.created_at, locale) }}</div></td>
          <td :data-label="t('retail.source')">{{ r.source }}</td>
          <td :data-label="t('retail.possible_duplicates')">
            <button v-for="d in r.possible_duplicates" :key="d.id" class="rg-btn rg-btn-secondary" :disabled="action.busy.value" @click="merge(r, d)">{{ t('retail.merge_into', { code: d.retail_code }) }}</button>
            <span v-if="!r.possible_duplicates.length">—</span>
          </td>
          <td :data-label="t('common.actions')" class="rg-row">
            <button class="rg-btn rg-btn-primary" :disabled="action.busy.value" @click="decide(r, 'verified')">{{ t('retail.verify') }}</button>
            <button class="rg-btn rg-btn-secondary" :disabled="action.busy.value" @click="decide(r, 'rejected')">{{ t('retail.reject') }}</button>
          </td>
        </tr>
      </tbody>
    </table>
  </StatePanel>

  <h2 style="margin-block-start: var(--rg-space-8)">{{ t('retail.claims') }}</h2>
  <StatePanel :loading="claims.loading.value" :error="claims.error.value" :empty="!claims.data.value?.data.length" @retry="claims.reload">
    <ul class="rg-list">
      <li v-for="c in claims.data.value?.data" :key="c.id" class="rg-list-item">
        <div>
          <strong>{{ localized(c.organization_name, locale) }}</strong> → {{ localized(c.location_name, locale) }} <span class="rg-num rg-muted" dir="ltr">{{ c.retail_code }}</span>
          <p class="rg-muted">{{ t('retail.evidence') }}: {{ c.evidence_note }}</p>
        </div>
        <div class="rg-row">
          <button class="rg-btn rg-btn-primary" :disabled="action.busy.value" @click="decideClaim(c, 'approved')">{{ t('retail.approve') }}</button>
          <button class="rg-btn rg-btn-secondary" :disabled="action.busy.value" @click="decideClaim(c, 'rejected')">{{ t('retail.reject') }}</button>
        </div>
      </li>
    </ul>
  </StatePanel>
</template>
