<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { StatePanel, StatusChip, del, formatDateTime, formatIQD, get, post, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import type { ApprovalRow } from './types'

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
type Box = 'inbox' | 'mine' | 'all'
const box = ref<Box>('inbox')
const boxes = computed<Box[]>(() => (can('approvals.configure') ? ['inbox', 'mine', 'all'] : ['inbox', 'mine']))
const list = useResource(() => get<{ data: ApprovalRow[]; counts: { inbox: number } }>(`/organizations/${props.org}/approvals?box=${box.value}`))
const selected = ref<string[]>([])
const decidable = computed(() => (list.data.value?.data ?? []).filter((r) => r.can_decide))
const action = useAction()
const bulk = reactive({ decision: 'approve' as 'approve' | 'reject' | 'return', reason: '' })
const results = ref<{ id: string; ok: boolean; message?: string }[]>([])

function show(b: typeof box.value) {
  box.value = b
  selected.value = []
  results.value = []
  list.reload()
}
function toggleAll(e: Event) {
  selected.value = (e.target as HTMLInputElement).checked ? decidable.value.map((r) => r.id) : []
}
async function runBulk() {
  const r = await action.run(
    () => post<{ results: { id: string; ok: boolean; message?: string }[]; succeeded: number; failed: number }>(`/organizations/${props.org}/approvals/bulk`, { ids: selected.value, decision: bulk.decision, reason: bulk.reason || null }),
    (x) => t('apr.bulk_done', { ok: x.succeeded, failed: x.failed }),
  )
  if (r) {
    results.value = r.results.filter((x) => !x.ok)
    selected.value = []
    bulk.reason = ''
    list.reload()
  }
}

// Delegation of my approvals while I am away (REQ-APR-001).
const members = useResource(() => (can('members.view') ? get<{ data: { id: string; name: string | null }[] }>(`/organizations/${props.org}/members`) : Promise.resolve({ data: [] })))
const delegations = useResource(() => get<{ data: { id: string; from: { name: string | null }; to: { name: string | null }; starts_at: string; ends_at: string }[] }>(`/organizations/${props.org}/delegations`))
// datetime-local wants the browser's local wall-clock time, not UTC.
const localInput = (ms: number) => new Date(ms - new Date().getTimezoneOffset() * 60_000).toISOString().slice(0, 16)
const del_form = reactive({ to: '', starts: localInput(Date.now()), ends: localInput(Date.now() + 7 * 86_400_000) })
const delAction = useAction()
async function delegate() {
  if (await delAction.run(() => post(`/organizations/${props.org}/delegations`, { to_member_id: del_form.to, starts_at: new Date(del_form.starts).toISOString(), ends_at: new Date(del_form.ends).toISOString() }), t('apr.delegated'))) delegations.reload()
}
async function revoke(id: string) {
  if (await delAction.run(() => del(`/organizations/${props.org}/delegations/${id}`))) delegations.reload()
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.approvals') }}</h1>
    <RouterLink v-if="can('approvals.configure')" class="rg-btn rg-btn-secondary" :to="{ name: 'workflows', params: { org } }">{{ t('apr.workflows') }}</RouterLink>
  </div>
  <div class="rg-row" role="tablist">
    <button v-for="b in boxes" :key="b" role="tab" :aria-selected="box === b" :class="['rg-btn', box === b ? 'rg-btn-primary' : 'rg-btn-secondary']" :data-testid="`box-${b}`" @click="show(b)">
      {{ t(`apr.box.${b}`) }}<template v-if="b === 'inbox' && list.data.value"> ({{ list.data.value.counts.inbox }})</template>
    </button>
  </div>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status" data-testid="apr-notice">{{ action.notice.value }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  <ul v-if="results.length" class="rg-list"><li v-for="r in results" :key="r.id" class="rg-error">{{ r.message }}</li></ul>

  <form v-if="box === 'inbox' && decidable.length" class="rg-card rg-row rg-section" @submit.prevent="runBulk">
    <label><input type="checkbox" :checked="selected.length === decidable.length" data-testid="select-all" @change="toggleAll" /> {{ t('apr.select_all') }}</label>
    <select v-model="bulk.decision" class="rg-select" :aria-label="t('apr.decision')">
      <option value="approve">{{ t('apr.approve') }}</option><option value="return">{{ t('apr.return') }}</option><option value="reject">{{ t('apr.reject') }}</option>
    </select>
    <input v-if="bulk.decision !== 'approve'" v-model="bulk.reason" class="rg-input" :placeholder="t('apr.reason')" required maxlength="500" />
    <button class="rg-btn rg-btn-primary" type="submit" :disabled="!selected.length || action.busy.value" data-testid="bulk-submit">{{ t('apr.apply_to', { n: selected.length }) }}</button>
  </form>

  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" :empty-text="t(`apr.none.${box}`)" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th v-if="box === 'inbox'"></th><th>{{ t('task.title') }}</th><th>{{ t('apr.requested_by') }}</th><th>{{ t('apr.amount') }}</th><th>{{ t('apr.step') }}</th><th>{{ t('apr.due') }}</th><th>{{ t('common.status') }}</th><th></th></tr></thead>
      <tbody>
        <tr v-for="r in list.data.value?.data" :key="r.id">
          <td v-if="box === 'inbox'"><input v-if="r.can_decide" v-model="selected" type="checkbox" :value="r.id" :aria-label="r.task?.title" /></td>
          <td :data-label="t('task.title')">{{ r.task?.title }}<div v-if="r.task?.campaign" class="rg-muted">{{ r.task.campaign }}</div></td>
          <td :data-label="t('apr.requested_by')">{{ r.requested_by.name }}</td>
          <td :data-label="t('apr.amount')" class="rg-num">{{ formatIQD(r.amount_iqd, locale) }}</td>
          <td :data-label="t('apr.step')">{{ r.current_step ? t('apr.step_of', { n: r.current_step, total: r.steps_total }) : '—' }}</td>
          <td :data-label="t('apr.due')">{{ formatDateTime(r.step_due_at, locale) }} <span v-if="r.escalated" class="rg-chip rg-chip-danger">{{ t('apr.escalated') }}</span></td>
          <td :data-label="t('common.status')"><StatusChip :status="r.status" /></td>
          <td><RouterLink class="rg-btn rg-btn-secondary" :to="{ name: 'approval', params: { org, approval: r.id } }">{{ t('fin.view') }}</RouterLink></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>

  <section class="rg-card rg-section">
    <h2>{{ t('apr.delegation') }}</h2>
    <p class="rg-muted">{{ t('apr.delegation_hint') }}</p>
    <ul class="rg-list">
      <li v-for="d in delegations.data.value?.data ?? []" :key="d.id" class="rg-list-item rg-row">
        <span>{{ d.from.name }} → {{ d.to.name }} · {{ formatDateTime(d.starts_at, locale) }} – {{ formatDateTime(d.ends_at, locale) }}</span>
        <button class="rg-btn rg-btn-secondary" @click="revoke(d.id)">{{ t('apr.revoke') }}</button>
      </li>
    </ul>
    <form v-if="members.data.value?.data.length" class="rg-row" @submit.prevent="delegate">
      <div class="rg-field"><label for="dto">{{ t('apr.delegate_to') }}</label><select id="dto" v-model="del_form.to" class="rg-select" required><option value="" disabled>—</option><option v-for="m in members.data.value?.data" :key="m.id" :value="m.id">{{ m.name }}</option></select></div>
      <div class="rg-field"><label for="dfrom">{{ t('apr.from') }}</label><input id="dfrom" v-model="del_form.starts" type="datetime-local" class="rg-input" required /></div>
      <div class="rg-field"><label for="dend">{{ t('apr.until') }}</label><input id="dend" v-model="del_form.ends" type="datetime-local" class="rg-input" required /></div>
      <button class="rg-btn rg-btn-secondary" type="submit" :disabled="delAction.busy.value">{{ t('apr.delegate') }}</button>
    </form>
    <p v-if="delAction.notice.value" class="rg-banner rg-banner-success" role="status">{{ delAction.notice.value }}</p>
    <p v-if="delAction.error.value" class="rg-error" role="alert">{{ delAction.error.value.message }}</p>
  </section>
</template>
