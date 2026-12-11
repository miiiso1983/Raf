<script setup lang="ts">
import { ref, watch } from 'vue'
import { StatePanel, StatusChip, formatDateTime, get, localized, useI18n, useResource } from '@rafgo/web-core'

interface Gov { code: string; name: Record<string, string> }
interface Company {
  id: string; type: string; legal_name: string; trade_name: Record<string, string>; governorate: Gov | null
  verification_status: string; members_count: number; branches_count: number; tasks_count: number
  owner: { name: string | null; phone: string } | null; created_at: string
}
interface Page<T> { data: T[]; meta: { total: number; page: number; last_page: number } }

const { t, locale } = useI18n()
const q = ref('')
const status = ref('')
const type = ref('')
const page = ref(1)
const list = useResource(() => get<Page<Company>>(`/admin/organizations?${new URLSearchParams({ q: q.value, status: status.value, type: type.value, page: String(page.value) })}`))
let timer: ReturnType<typeof setTimeout> | undefined
watch(q, () => { clearTimeout(timer); timer = setTimeout(() => { page.value = 1; list.reload() }, 300) })
function refilter() { page.value = 1; list.reload() }
function go(p: number) { page.value = p; list.reload() }
</script>

<template>
  <div class="rg-toolbar">
    <div>
      <h1>{{ t('dir.companies') }}</h1>
      <p v-if="list.data.value" class="rg-muted">{{ t('dir.total', { n: list.data.value.meta.total }) }}</p>
    </div>
    <div class="rg-row">
      <input v-model="q" class="rg-input" type="search" :placeholder="t('dir.search_company')" :aria-label="t('dir.search_company')" />
      <select v-model="type" class="rg-select" :aria-label="t('dir.type')" @change="refilter">
        <option value="">{{ t('dir.all_types') }}</option>
        <option v-for="ty in ['fmcg_company', 'retailer', 'retail_chain']" :key="ty" :value="ty">{{ t(`org.type.${ty}`) }}</option>
      </select>
      <select v-model="status" class="rg-select" :aria-label="t('dir.status')" @change="refilter">
        <option value="">{{ t('dir.all_statuses') }}</option>
        <option v-for="s in ['unverified', 'under_review', 'verified', 'rejected', 'suspended']" :key="s" :value="s">{{ t(`status.${s}`) }}</option>
      </select>
    </div>
  </div>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table" data-testid="companies-table">
      <thead>
        <tr>
          <th>{{ t('dir.company') }}</th><th>{{ t('dir.type') }}</th><th>{{ t('dir.governorate') }}</th><th>{{ t('dir.status') }}</th>
          <th>{{ t('dir.owner') }}</th><th>{{ t('dir.members') }}</th><th>{{ t('dir.branches') }}</th><th>{{ t('dir.tasks') }}</th><th>{{ t('dir.registered') }}</th><th></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="c in list.data.value?.data" :key="c.id">
          <td :data-label="t('dir.company')"><strong>{{ localized(c.trade_name, locale) }}</strong><div class="rg-muted">{{ c.legal_name }}</div></td>
          <td :data-label="t('dir.type')">{{ t(`org.type.${c.type}`) }}</td>
          <td :data-label="t('dir.governorate')">{{ c.governorate ? localized(c.governorate.name, locale) : '—' }}</td>
          <td :data-label="t('dir.status')"><StatusChip :status="c.verification_status" /></td>
          <td :data-label="t('dir.owner')">
            <template v-if="c.owner">{{ c.owner.name ?? '—' }}<div class="rg-muted rg-num" dir="ltr">{{ c.owner.phone }}</div></template>
            <template v-else>—</template>
          </td>
          <td :data-label="t('dir.members')" class="rg-num">{{ c.members_count }}</td>
          <td :data-label="t('dir.branches')" class="rg-num">{{ c.branches_count }}</td>
          <td :data-label="t('dir.tasks')" class="rg-num">{{ c.tasks_count }}</td>
          <td :data-label="t('dir.registered')">{{ formatDateTime(c.created_at, locale) }}</td>
          <td><RouterLink :to="{ name: 'company', params: { id: c.id } }">{{ t('dir.details') }} ←</RouterLink></td>
        </tr>
      </tbody>
    </table>
    <div v-if="list.data.value && list.data.value.meta.last_page > 1" class="rg-row rg-pager">
      <button class="rg-btn rg-btn-secondary" :disabled="page <= 1" @click="go(page - 1)">{{ t('dir.prev') }}</button>
      <span class="rg-muted">{{ t('dir.page', { p: page, n: list.data.value.meta.last_page }) }}</span>
      <button class="rg-btn rg-btn-secondary" :disabled="page >= list.data.value.meta.last_page" @click="go(page + 1)">{{ t('dir.next') }}</button>
    </div>
  </StatePanel>
</template>

<style scoped>
.rg-pager { justify-content: center; margin-block-start: 1rem; }
:deep(.rg-chip) { white-space: nowrap; }
</style>
