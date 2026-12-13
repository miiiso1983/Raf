<script setup lang="ts">
import { computed, reactive, watch } from 'vue'
import { NavIcon, StatePanel, StatusChip, formatDateTime, formatIQD, get, patch, post, put, loadMe, fieldError, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import type { TaskCard } from './tasks/types'

interface Org { id: string; type: string; legal_name: string; trade_name: Record<string, string>; registration_number: string | null; address: string | null; billing_email: string | null; verification_status: string; show_in_worker_passport: boolean; rating: { average: number | null; count: number } }

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can, state } = useSession()
const res = useResource(() => get<Org>(`/organizations/${props.org}`))
const form = reactive({ legal_name: '', registration_number: '', address: '', billing_email: '' })
watch(res.data, (o) => o && Object.assign(form, { legal_name: o.legal_name, registration_number: o.registration_number ?? '', address: o.address ?? '', billing_email: o.billing_email ?? '' }))
const save = useAction()
const verify = useAction()

async function submitProfile() {
  const r = await save.run(() => patch<Org>(`/organizations/${props.org}`, { ...form, billing_email: form.billing_email || null }), t('org.saved'))
  if (r) res.data.value = r
}
const ratings = useResource(() => get<{ average: number | null; count: number; criteria: Record<string, number | null> }>(`/organizations/${props.org}/ratings/summary`))
const vis = useAction()
async function setVisibility(v: boolean) {
  if (await vis.run(() => put(`/organizations/${props.org}/passport-visibility`, { show_in_worker_passport: v }))) res.reload()
}
async function submitVerification() {
  const r = await verify.run(() => post(`/organizations/${props.org}/verification/submit`), t('org.verification_sent'))
  if (r) {
    await res.reload()
    await loadMe()
  }
}

// Soft Field dashboard (ADR-069): live numbers on top of the company profile. Each block shows only with its permission.
type Kpi = number | null | { unavailable: string }
const kpis = useResource(() => (can('reports.view') ? get<{ kpis: Record<string, Kpi> }>(`/organizations/${props.org}/reports/kpis`) : Promise.resolve({ kpis: {} as Record<string, Kpi> })))
const current = useResource(() => (can('tasks.view') ? get<{ data: TaskCard[] }>(`/organizations/${props.org}/tasks?status=published,filled,in_execution`) : Promise.resolve({ data: [] })))
const review = useResource(() => (can('work.review') ? get<{ data: unknown[] }>(`/organizations/${props.org}/work/review-queue`) : Promise.resolve({ data: [] })))
const num = (k: string) => { const v = kpis.data.value?.kpis?.[k]; return typeof v === 'number' ? v : null }
const firstName = computed(() => (state.me?.full_name_ar ?? state.me?.full_name_en ?? '').trim().split(' ')[0] ?? '')
const greeting = computed(() => (new Date().getHours() < 12 ? t('dash.morning') : t('dash.evening')))
const tasks = computed(() => (current.data.value?.data ?? []).slice(0, 6))
</script>

<template>
  <StatePanel :loading="res.loading.value && !res.data.value" :error="res.error.value" @retry="res.reload">
    <template v-if="res.data.value">
      <div class="rg-toolbar">
        <div>
          <h1>{{ firstName ? t('dash.hello', { g: greeting, name: firstName }) : greeting }}</h1>
          <p class="rg-muted" style="margin: 4px 0 0">{{ t('dash.subtitle', { org: res.data.value.trade_name?.[locale] ?? res.data.value.legal_name }) }}</p>
        </div>
        <div class="rg-row">
          <StatusChip :status="res.data.value.verification_status" />
          <RouterLink v-if="can('tasks.create_draft')" class="rg-btn rg-btn-primary" :to="{ name: 'task-new', params: { org } }">{{ t('task.new') }}</RouterLink>
        </div>
      </div>

      <div class="rg-dash-kpis">
        <div v-if="can('tasks.view')" class="rg-card rg-dash-kpi">
          <span class="rg-dash-ico"><NavIcon name="tasks" /></span>
          <div class="rg-kpi rg-num" data-testid="dash-active">{{ current.data.value?.data.length ?? '—' }}</div>
          <div class="rg-muted">{{ t('dash.active_tasks') }}</div>
        </div>
        <div v-if="can('work.review')" class="rg-card rg-dash-kpi">
          <span class="rg-dash-ico warn"><NavIcon name="image" /></span>
          <div class="rg-kpi rg-num" data-testid="dash-review">{{ review.data.value?.data.length ?? '—' }}</div>
          <div class="rg-muted">{{ t('dash.to_review') }}</div>
        </div>
        <div v-if="can('reports.view')" class="rg-card rg-dash-kpi">
          <span class="rg-dash-ico"><NavIcon name="users" /></span>
          <div class="rg-kpi rg-num">{{ num('active_workers') ?? '—' }}</div>
          <div class="rg-muted">{{ t('rpt.kpi.active_workers') }} · {{ t('dash.last_30') }}</div>
        </div>
        <div v-if="can('reports.view')" class="rg-card rg-dash-kpi">
          <span class="rg-dash-ico ok"><NavIcon name="wallet" /></span>
          <div class="rg-kpi rg-num">{{ num('gross_merchandise_value_iqd') === null ? '—' : formatIQD(num('gross_merchandise_value_iqd')!, locale) }}</div>
          <div class="rg-muted">{{ t('rpt.kpi.gross_merchandise_value_iqd') }} · {{ t('dash.last_30') }}</div>
        </div>
      </div>

      <section v-if="can('tasks.view')" class="rg-card rg-section" style="margin-block-start: var(--rg-space-5)">
        <div class="rg-toolbar" style="margin-block-end: var(--rg-space-3)">
          <h2 style="margin: 0">{{ t('dash.current_tasks') }}</h2>
          <RouterLink :to="{ name: 'tasks', params: { org } }">{{ t('dash.see_all') }}</RouterLink>
        </div>
        <p v-if="!tasks.length" class="rg-muted">{{ t('dash.no_tasks') }}</p>
        <table v-else class="rg-table">
          <thead><tr><th>{{ t('task.title') }}</th><th>{{ t('task.when') }}</th><th>{{ t('task.workers') }}</th><th>{{ t('task.pay') }}</th><th>{{ t('common.status') }}</th></tr></thead>
          <tbody>
            <tr v-for="x in tasks" :key="x.id">
              <td :data-label="t('task.title')"><RouterLink :to="{ name: 'task', params: { org, task: x.id } }">{{ x.title }}</RouterLink></td>
              <td :data-label="t('task.when')">{{ formatDateTime(x.starts_at, locale) }}</td>
              <td :data-label="t('task.workers')" class="rg-num">{{ x.booked_count }} / {{ x.required_workers }}</td>
              <td :data-label="t('task.pay')" class="rg-num">{{ formatIQD(x.pay_per_worker_iqd, locale) }}</td>
              <td :data-label="t('common.status')"><StatusChip :status="x.posting_status" /></td>
            </tr>
          </tbody>
        </table>
      </section>

      <h2 class="rg-section" style="margin-block-end: var(--rg-space-3)">{{ t('org.profile') }}</h2>
      <div class="rg-grid">
        <form class="rg-card" @submit.prevent="submitProfile">
          <fieldset :disabled="!can('org.profile.update')" style="border: 0; padding: 0; margin: 0">
            <div class="rg-field"><label for="ln">{{ t('org.legal_name') }}</label><input id="ln" v-model="form.legal_name" class="rg-input" required /></div>
            <div class="rg-field">
              <label for="rn">{{ t('org.registration_number') }}</label><input id="rn" v-model="form.registration_number" class="rg-input" dir="ltr" />
              <span class="rg-error">{{ fieldError(save.error.value, 'registration_number') }}</span>
            </div>
            <div class="rg-field"><label for="ad">{{ t('org.address') }}</label><textarea id="ad" v-model="form.address" class="rg-textarea" /></div>
            <div class="rg-field">
              <label for="be">{{ t('org.billing_email') }}</label><input id="be" v-model="form.billing_email" class="rg-input" type="email" dir="ltr" />
              <span class="rg-error">{{ fieldError(save.error.value, 'billing_email') }}</span>
            </div>
            <p v-if="save.notice.value" class="rg-banner rg-banner-success" role="status">{{ save.notice.value }}</p>
            <button class="rg-btn rg-btn-primary" :disabled="save.busy.value">{{ t('common.save') }}</button>
          </fieldset>
        </form>
        <section class="rg-card">
          <h2>{{ t('org.verification') }}</h2>
          <p class="rg-muted">{{ t('org.verification_hint') }}</p>
          <p v-if="verify.error.value" class="rg-error" role="alert">{{ verify.error.value.message }}</p>
          <p v-if="verify.notice.value" class="rg-banner rg-banner-success" role="status">{{ verify.notice.value }}</p>
          <button
            v-if="can('org.verification.submit') && !['verification_pending', 'under_review', 'verified', 'suspended'].includes(res.data.value.verification_status)"
            class="rg-btn rg-btn-primary" :disabled="verify.busy.value" @click="submitVerification"
          >{{ t('org.submit_verification') }}</button>
        </section>
        <section class="rg-card">
          <h2>{{ t('rating.summary') }}</h2>
          <template v-if="ratings.data.value">
            <p class="rg-kpi rg-num">{{ ratings.data.value.average ?? '—' }} <span class="rg-muted" style="font-size: 14px; font-weight: 400">/ 5 · {{ t('rating.count', { n: ratings.data.value.count }) }}</span></p>
            <dl class="rg-dl"><template v-for="(v, k) in ratings.data.value.criteria" :key="k"><dt>{{ t(`rating.c.${k}`) }}</dt><dd class="rg-num">{{ v ?? '—' }}</dd></template></dl>
          </template>
          <hr />
          <label class="rg-row" style="flex-wrap: nowrap; align-items: flex-start">
            <input type="checkbox" :checked="res.data.value.show_in_worker_passport" :disabled="!can('org.profile.update') || vis.busy.value" data-testid="passport-visibility" @change="setVisibility(($event.target as HTMLInputElement).checked)" />
            <span><strong>{{ t('passport.visibility') }}</strong><br /><span class="rg-muted">{{ t('passport.visibility_hint') }}</span></span>
          </label>
        </section>
      </div>
    </template>
  </StatePanel>
</template>
