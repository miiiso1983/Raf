<script setup lang="ts">
import { reactive, ref } from 'vue'
import { StatePanel, StatusChip, formatDateTime, formatIQD, get, localized, patch, post, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import BulkDrafts from './BulkDrafts.vue'
import type { Campaign } from './types'

const props = defineProps<{ org: string; campaign: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const base = `/organizations/${props.org}/campaigns/${props.campaign}`
const c = useResource(() => get<Campaign>(base))
const brands = useResource(() => get<{ data: { id: string; name: string }[] }>(`/organizations/${props.org}/brands`))
const action = useAction()
const edit = ref(false)
const form = reactive({ description: '', brand_id: '', fill_rate: null as number | null, completion_rate: null as number | null })
function startEdit() {
  const d = c.data.value!
  Object.assign(form, { description: d.description ?? '', brand_id: d.brand?.id ?? '', fill_rate: d.kpi_targets?.fill_rate ?? null, completion_rate: d.kpi_targets?.completion_rate ?? null })
  edit.value = true
}
async function save() {
  if (await action.run(() => patch(base, { description: form.description || null, brand_id: form.brand_id || null, kpi_targets: { fill_rate: form.fill_rate, completion_rate: form.completion_rate } }), t('common.saved'))) {
    edit.value = false
    c.reload()
  }
}
const bulk = ref(false)
const added = ref('')
function bulkDone(r: { created: number; skipped: number }) {
  bulk.value = false
  added.value = t('bulk.done', { n: r.created }) + (r.skipped ? ` ${t('bulk.skipped', { n: r.skipped })}` : '')
  c.reload()
}
async function publishAll() {
  added.value = ''
  const r = await action.run(() => post<{ published: number; pending_approval: number }>(`${base}/publish`), (x) => t('cmp.published', { n: x.published, p: x.pending_approval }))
  if (r) c.reload()
}
</script>

<template>
  <StatePanel :loading="c.loading.value" :error="c.error.value" @retry="c.reload">
    <template v-if="c.data.value">
      <div class="rg-toolbar">
        <h1>{{ c.data.value.name }} <StatusChip :status="c.data.value.status" /></h1>
        <div class="rg-row">
          <button v-if="c.data.value.progress.drafts && can('tasks.publish')" class="rg-btn rg-btn-primary" :disabled="action.busy.value" data-testid="publish-campaign" @click="publishAll">{{ t('cmp.publish_drafts', { n: c.data.value.progress.drafts }) }}</button>
          <button v-if="c.data.value.status === 'active' && can('campaigns.manage') && can('tasks.create_draft')" class="rg-btn rg-btn-secondary" :aria-expanded="bulk" data-testid="bulk-open" @click="bulk = !bulk">{{ t('bulk.title') }}</button>
          <button v-if="can('campaigns.manage')" class="rg-btn rg-btn-secondary" @click="startEdit">{{ t('common.edit') }}</button>
        </div>
      </div>
      <p class="rg-muted">{{ c.data.value.start_date }} → {{ c.data.value.end_date }}<template v-if="c.data.value.brand"> · {{ c.data.value.brand.name }}</template></p>
      <p v-if="c.data.value.description">{{ c.data.value.description }}</p>
      <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status" data-testid="cmp-notice">{{ action.notice.value }}</p>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <p v-if="added" class="rg-banner rg-banner-success" role="status" data-testid="bulk-notice">{{ added }}</p>
      <BulkDrafts v-if="bulk" :org="org" :campaign="campaign" :brand="c.data.value.brand?.id ?? null" @created="bulkDone" />
      <form v-if="edit" class="rg-card rg-stack rg-section" @submit.prevent="save">
        <div class="rg-field"><label for="cdesc">{{ t('cmp.description') }}</label><textarea id="cdesc" v-model="form.description" class="rg-input" rows="2" /></div>
        <div class="rg-row">
          <div class="rg-field"><label for="cbrand">{{ t('cat.brand') }}</label><select id="cbrand" v-model="form.brand_id" class="rg-select"><option value="">—</option><option v-for="b in brands.data.value?.data ?? []" :key="b.id" :value="b.id">{{ b.name }}</option></select></div>
          <div class="rg-field"><label for="cfill">{{ t('cmp.target_fill') }}</label><input id="cfill" v-model.number="form.fill_rate" type="number" min="0" max="100" class="rg-input rg-num" /></div>
          <div class="rg-field"><label for="ccomp">{{ t('cmp.target_completion') }}</label><input id="ccomp" v-model.number="form.completion_rate" type="number" min="0" max="100" class="rg-input rg-num" /></div>
        </div>
        <button class="rg-btn rg-btn-primary" type="submit" :disabled="action.busy.value">{{ t('common.save') }}</button>
      </form>
      <div class="rg-grid rg-section">
        <div class="rg-card"><div class="rg-muted">{{ t('cmp.tasks') }}</div><div class="rg-kpi rg-num">{{ c.data.value.progress.tasks }}</div><div class="rg-muted">{{ t('cmp.drafts_pending', { d: c.data.value.progress.drafts, p: c.data.value.progress.pending_approval }) }}</div></div>
        <div class="rg-card"><div class="rg-muted">{{ t('cmp.fill') }}</div><div class="rg-kpi rg-num" data-testid="cmp-fill">{{ c.data.value.progress.fill_rate ?? '—' }}%</div><div v-if="c.data.value.kpi_targets?.fill_rate" class="rg-muted">{{ t('cmp.target', { n: c.data.value.kpi_targets.fill_rate }) }}</div></div>
        <div class="rg-card"><div class="rg-muted">{{ t('cmp.completion') }}</div><div class="rg-kpi rg-num">{{ c.data.value.progress.completion_rate ?? '—' }}%</div><div v-if="c.data.value.kpi_targets?.completion_rate" class="rg-muted">{{ t('cmp.target', { n: c.data.value.kpi_targets.completion_rate }) }}</div></div>
        <div class="rg-card"><div class="rg-muted">{{ t('cmp.planned_cost') }}</div><div class="rg-kpi rg-num">{{ formatIQD(c.data.value.progress.planned_cost_iqd, locale) }}</div></div>
      </div>
      <section v-if="c.data.value.budgets?.length" class="rg-card rg-section">
        <h2>{{ t('nav.budgets') }}</h2>
        <ul class="rg-list"><li v-for="b in c.data.value.budgets" :key="b.id" class="rg-list-item"><RouterLink :to="{ name: 'budget', params: { org, budget: b.id } }">{{ b.name }}</RouterLink> · {{ t('bud.available_iqd') }} {{ formatIQD(b.available_iqd, locale) }} / {{ formatIQD(b.allocated_iqd, locale) }}</li></ul>
      </section>
      <section class="rg-card rg-section">
        <h2>{{ t('cmp.tasks') }}</h2>
        <table class="rg-table">
          <thead><tr><th>{{ t('cmp.store') }}</th><th>{{ t('task.when') }}</th><th>{{ t('cmp.fill') }}</th><th>{{ t('common.status') }}</th></tr></thead>
          <tbody>
            <tr v-for="tk in c.data.value.tasks" :key="tk.id">
              <td :data-label="t('cmp.store')"><RouterLink :to="{ name: 'task', params: { org, task: tk.id } }">{{ tk.retail_location || tk.branch ? localized((tk.retail_location ?? tk.branch)!.name, locale) : tk.title }}</RouterLink></td>
              <td :data-label="t('task.when')">{{ formatDateTime(tk.starts_at, locale) }}</td>
              <td :data-label="t('cmp.fill')" class="rg-num">{{ tk.booked_count }}/{{ tk.required_workers }}</td>
              <td :data-label="t('common.status')"><StatusChip :status="tk.posting_status" /></td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>
  </StatePanel>
</template>
