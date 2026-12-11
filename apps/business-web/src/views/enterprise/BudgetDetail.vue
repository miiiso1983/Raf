<script setup lang="ts">
import { reactive, ref } from 'vue'
import { StatePanel, StatusChip, formatDateTime, formatIQD, get, patch, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import type { Budget } from './types'

const props = defineProps<{ org: string; budget: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const base = `/organizations/${props.org}/budgets/${props.budget}`
const b = useResource(() => get<Budget>(base))
const action = useAction()
const edit = ref(false)
const form = reactive({ allocated_iqd: 0, period_end: '', enforcement: 'block' })
function startEdit() {
  const d = b.data.value!
  Object.assign(form, { allocated_iqd: d.allocated_iqd, period_end: d.period_end, enforcement: d.enforcement })
  edit.value = true
}
async function save(extra: Record<string, unknown> = {}) {
  const r = await action.run(() => patch<Budget>(base, { ...(Object.keys(extra).length ? {} : form), ...extra, lock_version: b.data.value!.lock_version }), t('common.saved'))
  if (r) {
    edit.value = false
    b.reload()
  }
}
</script>

<template>
  <StatePanel :loading="b.loading.value" :error="b.error.value" @retry="b.reload">
    <template v-if="b.data.value">
      <div class="rg-toolbar">
        <h1>{{ b.data.value.name }} <StatusChip :status="b.data.value.status" /></h1>
        <div v-if="can('budgets.manage')" class="rg-row">
          <button class="rg-btn rg-btn-secondary" @click="startEdit">{{ t('common.edit') }}</button>
          <button v-if="b.data.value.status === 'active'" class="rg-btn rg-btn-secondary" @click="save({ status: 'closed' })">{{ t('bud.close') }}</button>
        </div>
      </div>
      <p class="rg-muted">{{ t(`bud.scope.${b.data.value.scope_type}`) }}<template v-if="b.data.value.scope">: {{ b.data.value.scope }}</template> · {{ b.data.value.period_start }} → {{ b.data.value.period_end }}</p>
      <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <div class="rg-grid rg-section">
        <div v-for="k in ['allocated_iqd', 'reserved_iqd', 'approved_iqd', 'paid_iqd', 'available_iqd']" :key="k" class="rg-card">
          <div class="rg-muted">{{ t(`bud.${k}`) }}</div><div class="rg-kpi rg-num" :data-testid="`fig-${k}`">{{ formatIQD((b.data.value as any)[k], locale) }}</div>
        </div>
      </div>
      <form v-if="edit" class="rg-card rg-row rg-section" @submit.prevent="save()">
        <div class="rg-field"><label for="ealloc">{{ t('bud.allocated_iqd') }}</label><input id="ealloc" v-model.number="form.allocated_iqd" type="number" min="0" step="1" class="rg-input rg-num" required /></div>
        <div class="rg-field"><label for="eend">{{ t('bud.period_end') }}</label><input id="eend" v-model="form.period_end" type="date" class="rg-input" required /></div>
        <div class="rg-field"><label for="eenf">{{ t('bud.enforcement') }}</label><select id="eenf" v-model="form.enforcement" class="rg-select"><option value="block">{{ t('bud.enforcement.block') }}</option><option value="warn">{{ t('bud.enforcement.warn') }}</option></select></div>
        <button class="rg-btn rg-btn-primary" type="submit" :disabled="action.busy.value">{{ t('common.save') }}</button>
      </form>
      <section class="rg-card rg-section">
        <h2>{{ t('bud.ledger') }}</h2>
        <p class="rg-muted">{{ t('bud.ledger_hint') }}</p>
        <table v-if="b.data.value.entries?.length" class="rg-table">
          <thead><tr><th>{{ t('bud.when') }}</th><th>{{ t('task.title') }}</th><th>{{ t('bud.move') }}</th><th>{{ t('fin.amount') }}</th></tr></thead>
          <tbody>
            <tr v-for="(e, i) in b.data.value.entries" :key="i">
              <td :data-label="t('bud.when')">{{ formatDateTime(e.at, locale) }}</td>
              <td :data-label="t('task.title')"><RouterLink v-if="e.task_id" :to="{ name: 'task', params: { org, task: e.task_id } }">{{ e.task_title }}</RouterLink></td>
              <td :data-label="t('bud.move')">{{ e.from ? t(`bud.bucket.${e.from}`) : t('bud.bucket.new') }} → {{ t(`bud.bucket.${e.to}`) }}</td>
              <td :data-label="t('fin.amount')" class="rg-num">{{ formatIQD(e.amount_iqd, locale) }}</td>
            </tr>
          </tbody>
        </table>
        <p v-else class="rg-muted">{{ t('bud.no_entries') }}</p>
      </section>
    </template>
  </StatePanel>
</template>
