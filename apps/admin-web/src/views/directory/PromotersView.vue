<script setup lang="ts">
import { ref, watch } from 'vue'
import { StatePanel, StatusChip, formatDateTime, get, localized, useI18n, useResource } from '@rafgo/web-core'

interface Promoter {
  id: string; name: string | null; username: string | null; email: string | null; phone: string
  governorate: { code: string; name: Record<string, string> } | null; verification_status: string
  experience_years: number | null; rating_avg: number | null; rating_count: number; completed_slots: number
  registered_at: string; last_login_at: string | null
}
interface Page<T> { data: T[]; meta: { total: number; page: number; last_page: number } }

const { t, locale } = useI18n()
const q = ref('')
const status = ref('')
const page = ref(1)
const list = useResource(() => get<Page<Promoter>>(`/admin/promoters?${new URLSearchParams({ q: q.value, status: status.value, page: String(page.value) })}`))
let timer: ReturnType<typeof setTimeout> | undefined
watch(q, () => { clearTimeout(timer); timer = setTimeout(() => { page.value = 1; list.reload() }, 300) })
function refilter() { page.value = 1; list.reload() }
function go(p: number) { page.value = p; list.reload() }
</script>

<template>
  <div class="rg-toolbar">
    <div>
      <h1>{{ t('dir.promoters') }}</h1>
      <p v-if="list.data.value" class="rg-muted">{{ t('dir.total', { n: list.data.value.meta.total }) }}</p>
    </div>
    <div class="rg-row">
      <input v-model="q" class="rg-input" type="search" :placeholder="t('dir.search_promoter')" :aria-label="t('dir.search_promoter')" />
      <select v-model="status" class="rg-select" :aria-label="t('dir.status')" @change="refilter">
        <option value="">{{ t('dir.all_statuses') }}</option>
        <option v-for="s in ['no_profile', 'profile_incomplete', 'under_review', 'verified', 'rejected', 'suspended']" :key="s" :value="s">{{ t(`status.${s}`) }}</option>
      </select>
    </div>
  </div>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table" data-testid="promoters-table">
      <thead>
        <tr>
          <th>{{ t('dir.name') }}</th><th>{{ t('dir.phone') }}</th><th>{{ t('dir.email') }}</th><th>{{ t('dir.governorate') }}</th><th>{{ t('dir.status') }}</th>
          <th>{{ t('dir.experience') }}</th><th>{{ t('dir.rating') }}</th><th>{{ t('dir.completed') }}</th><th>{{ t('dir.registered') }}</th><th></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="p in list.data.value?.data" :key="p.id">
          <td :data-label="t('dir.name')"><strong>{{ p.name ?? '—' }}</strong><div v-if="p.username" class="rg-muted" dir="ltr">@{{ p.username }}</div></td>
          <td :data-label="t('dir.phone')" class="rg-num" dir="ltr">{{ p.phone }}</td>
          <td :data-label="t('dir.email')" dir="ltr">{{ p.email ?? '—' }}</td>
          <td :data-label="t('dir.governorate')">{{ p.governorate ? localized(p.governorate.name, locale) : '—' }}</td>
          <td :data-label="t('dir.status')"><StatusChip :status="p.verification_status" /></td>
          <td :data-label="t('dir.experience')" class="rg-num">{{ p.experience_years ?? '—' }}</td>
          <td :data-label="t('dir.rating')" class="rg-num">{{ p.rating_count ? `${p.rating_avg?.toFixed(1)} (${p.rating_count})` : '—' }}</td>
          <td :data-label="t('dir.completed')" class="rg-num">{{ p.completed_slots }}</td>
          <td :data-label="t('dir.registered')">{{ formatDateTime(p.registered_at, locale) }}</td>
          <td><RouterLink :to="{ name: 'promoter', params: { id: p.id } }">{{ t('dir.details') }} ←</RouterLink></td>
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
