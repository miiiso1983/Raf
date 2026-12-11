<script setup lang="ts">
import { StatePanel, StatusChip, formatDateTime, get, localized, useI18n, useResource } from '@rafgo/web-core'

interface Gov { code: string; name: Record<string, string> }
interface CompanyDetail {
  id: string; type: string; legal_name: string; trade_name: Record<string, string>; registration_number: string | null; tax_id: string | null
  address: string | null; billing_email: string | null; billing_contact: string | null; governorate: Gov | null
  verification_status: string; verified_at: string | null; created_at: string
  members: { name: string | null; phone: string; email: string | null; title: string | null; status: string; joined_at: string | null; roles: string[] }[]
  branches: { id: string; name: Record<string, string>; governorate: Gov | null }[]
  tasks: { total: number; by_status: Record<string, number> }
}
const props = defineProps<{ id: string }>()
const { t, locale } = useI18n()
const res = useResource(() => get<CompanyDetail>(`/admin/organizations/${props.id}`))
</script>

<template>
  <RouterLink :to="{ name: 'companies' }" class="rg-muted">→ {{ t('dir.back') }}</RouterLink>
  <StatePanel :loading="res.loading.value" :error="res.error.value" @retry="res.reload">
    <template v-if="res.data.value">
      <div class="rg-toolbar">
        <h1>{{ localized(res.data.value.trade_name, locale) }}</h1>
        <StatusChip :status="res.data.value.verification_status" />
      </div>
      <section class="rg-card">
        <dl class="rg-dl">
          <dt>{{ t('dir.legal_name') }}</dt><dd>{{ res.data.value.legal_name }}</dd>
          <dt>{{ t('dir.type') }}</dt><dd>{{ t(`org.type.${res.data.value.type}`) }}</dd>
          <dt>{{ t('dir.governorate') }}</dt><dd>{{ res.data.value.governorate ? localized(res.data.value.governorate.name, locale) : '—' }}</dd>
          <dt>{{ t('dir.address') }}</dt><dd>{{ res.data.value.address ?? '—' }}</dd>
          <dt>{{ t('dir.reg_no') }}</dt><dd dir="ltr">{{ res.data.value.registration_number ?? '—' }}</dd>
          <dt>{{ t('dir.tax_id') }}</dt><dd dir="ltr">{{ res.data.value.tax_id ?? '—' }}</dd>
          <dt>{{ t('dir.billing_email') }}</dt><dd dir="ltr">{{ res.data.value.billing_email ?? '—' }}</dd>
          <dt>{{ t('dir.billing_contact') }}</dt><dd>{{ res.data.value.billing_contact ?? '—' }}</dd>
          <dt>{{ t('dir.registered') }}</dt><dd>{{ formatDateTime(res.data.value.created_at, locale) }}</dd>
          <dt>{{ t('dir.verified_at') }}</dt><dd>{{ res.data.value.verified_at ? formatDateTime(res.data.value.verified_at, locale) : '—' }}</dd>
        </dl>
      </section>
      <section class="rg-card">
        <h2>{{ t('dir.members') }} ({{ res.data.value.members.length }})</h2>
        <table class="rg-table">
          <thead><tr><th>{{ t('dir.name') }}</th><th>{{ t('dir.phone') }}</th><th>{{ t('dir.email') }}</th><th>{{ t('dir.title') }}</th><th>{{ t('dir.roles') }}</th><th>{{ t('dir.joined') }}</th></tr></thead>
          <tbody>
            <tr v-for="(m, i) in res.data.value.members" :key="i">
              <td :data-label="t('dir.name')">{{ m.name ?? '—' }} <StatusChip v-if="m.status !== 'active'" :status="m.status" /></td>
              <td :data-label="t('dir.phone')" class="rg-num" dir="ltr">{{ m.phone }}</td>
              <td :data-label="t('dir.email')" dir="ltr">{{ m.email ?? '—' }}</td>
              <td :data-label="t('dir.title')">{{ m.title ?? '—' }}</td>
              <td :data-label="t('dir.roles')" dir="ltr">{{ m.roles.join(', ') || '—' }}</td>
              <td :data-label="t('dir.joined')">{{ m.joined_at ? formatDateTime(m.joined_at, locale) : '—' }}</td>
            </tr>
          </tbody>
        </table>
      </section>
      <div class="rg-grid-2">
        <section class="rg-card">
          <h2>{{ t('dir.branches') }} ({{ res.data.value.branches.length }})</h2>
          <ul class="rg-list">
            <li v-for="b in res.data.value.branches" :key="b.id" class="rg-list-item">
              <span>{{ localized(b.name, locale) }}</span><span class="rg-muted">{{ b.governorate ? localized(b.governorate.name, locale) : '' }}</span>
            </li>
          </ul>
          <p v-if="!res.data.value.branches.length" class="rg-muted">—</p>
        </section>
        <section class="rg-card">
          <h2>{{ t('dir.tasks_by_status') }} ({{ res.data.value.tasks.total }})</h2>
          <ul class="rg-list">
            <li v-for="(n, s) in res.data.value.tasks.by_status" :key="s" class="rg-list-item"><StatusChip :status="String(s)" /><span class="rg-num">{{ n }}</span></li>
          </ul>
          <p v-if="!res.data.value.tasks.total" class="rg-muted">—</p>
        </section>
      </div>
    </template>
  </StatePanel>
</template>

<style scoped>
.rg-dl { display: grid; grid-template-columns: max-content 1fr; gap: .5rem 1.5rem; margin: 0; }
.rg-dl dt { color: var(--rg-text-muted, inherit); opacity: .75; }
.rg-dl dd { margin: 0; }
.rg-grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1rem; }
section { margin-block-end: 1rem; }
</style>
