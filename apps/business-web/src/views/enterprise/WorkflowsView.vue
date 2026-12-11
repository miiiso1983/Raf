<script setup lang="ts">
import { reactive, ref } from 'vue'
import { StatePanel, fieldError, formatIQD, get, localized, patch, post, useAction, useI18n, useResource } from '@rafgo/web-core'
import type { Workflow, WorkflowStep } from './types'

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const base = `/organizations/${props.org}/approval-workflows`
const list = useResource(() => get<{ data: Workflow[]; roles: { key: string; name: Record<string, string> }[] }>(base))
const branches = useResource(() => get<{ data: { id: string; name: Record<string, string> }[] }>(`/organizations/${props.org}/branches`))
const action = useAction()
const editing = ref<string | null>(null)
const blankStep = (): WorkflowStep => ({ mode: 'any', roles: ['operations_manager'], scope: 'organization', member_ids: [], min_amount_iqd: null, expiry_hours: 24, escalate_roles: [] })
const form = reactive({ name: '', is_enabled: true, priority: 100, min_amount_iqd: null as number | null, branch_ids: [] as string[], campaign_only: false, steps: [blankStep()] })
const open = ref(false)

function start(w?: Workflow) {
  editing.value = w?.id ?? null
  Object.assign(form, w
    ? { name: w.name, is_enabled: w.is_enabled, priority: w.priority, min_amount_iqd: w.conditions.min_amount_iqd, branch_ids: [...w.conditions.branch_ids], campaign_only: w.conditions.campaign_only, steps: w.steps.map((s) => ({ ...s })) }
    : { name: '', is_enabled: true, priority: 100, min_amount_iqd: null, branch_ids: [], campaign_only: false, steps: [blankStep()] })
  open.value = true
}
async function save() {
  const body = {
    name: form.name, is_enabled: form.is_enabled, priority: form.priority,
    conditions: { min_amount_iqd: form.min_amount_iqd || null, branch_ids: form.branch_ids, campaign_only: form.campaign_only },
    steps: form.steps.map((s) => ({ mode: s.mode, roles: s.roles, scope: s.scope, min_amount_iqd: s.min_amount_iqd || null, expiry_hours: s.expiry_hours, escalate_roles: s.escalate_roles })),
  }
  const r = await action.run(() => (editing.value ? patch(`${base}/${editing.value}`, body) : post(base, body)), t('common.saved'))
  if (r) {
    open.value = false
    list.reload()
  }
}
async function toggle(w: Workflow) {
  if (await action.run(() => patch(`${base}/${w.id}`, { is_enabled: !w.is_enabled }))) list.reload()
}
const roleName = (k: string) => {
  const r = list.data.value?.roles.find((x) => x.key === k)
  return r ? localized(r.name, locale.value) : k
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('apr.workflows') }}</h1>
    <button class="rg-btn rg-btn-primary" data-testid="new-workflow" @click="start()">{{ t('apr.new_workflow') }}</button>
  </div>
  <p class="rg-muted">{{ t('apr.workflows_hint') }}</p>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>

  <form v-if="open" class="rg-card rg-stack rg-section" @submit.prevent="save">
    <div class="rg-row">
      <div class="rg-field"><label for="wname">{{ t('apr.workflow_name') }}</label><input id="wname" v-model="form.name" class="rg-input" required maxlength="150" /><span class="rg-error">{{ fieldError(action.error.value, 'name') }}</span></div>
      <div class="rg-field"><label for="wmin">{{ t('apr.when_amount_from') }}</label><input id="wmin" v-model.number="form.min_amount_iqd" type="number" min="0" step="1" class="rg-input rg-num" /></div>
      <div class="rg-field"><label for="wprio">{{ t('apr.priority') }}</label><input id="wprio" v-model.number="form.priority" type="number" min="1" max="1000" class="rg-input rg-num" /></div>
    </div>
    <fieldset class="rg-checks">
      <legend>{{ t('apr.only_branches') }}</legend>
      <label v-for="b in branches.data.value?.data ?? []" :key="b.id"><input v-model="form.branch_ids" type="checkbox" :value="b.id" />{{ localized(b.name, locale) }}</label>
    </fieldset>
    <label><input v-model="form.campaign_only" type="checkbox" /> {{ t('apr.campaign_only') }}</label>
    <label><input v-model="form.is_enabled" type="checkbox" /> {{ t('apr.enabled') }}</label>

    <fieldset v-for="(s, i) in form.steps" :key="i" class="rg-card">
      <legend>{{ t('apr.step_n', { n: i + 1 }) }}</legend>
      <div class="rg-row">
        <div class="rg-field"><label :for="`smode${i}`">{{ t('apr.mode') }}</label><select :id="`smode${i}`" v-model="s.mode" class="rg-select"><option value="any">{{ t('apr.mode.any') }}</option><option value="all">{{ t('apr.mode.all') }}</option></select></div>
        <div class="rg-field"><label :for="`sscope${i}`">{{ t('apr.scope') }}</label><select :id="`sscope${i}`" v-model="s.scope" class="rg-select"><option value="organization">{{ t('apr.scope.organization') }}</option><option value="branch">{{ t('apr.scope.branch') }}</option></select></div>
        <div class="rg-field"><label :for="`smin${i}`">{{ t('apr.step_from_amount') }}</label><input :id="`smin${i}`" v-model.number="s.min_amount_iqd" type="number" min="0" step="1" class="rg-input rg-num" /></div>
        <div class="rg-field"><label :for="`sexp${i}`">{{ t('apr.expiry_hours') }}</label><input :id="`sexp${i}`" v-model.number="s.expiry_hours" type="number" min="1" max="720" class="rg-input rg-num" /></div>
      </div>
      <div class="rg-checks"><span>{{ t('apr.approver_roles') }}</span>
        <label v-for="r in list.data.value?.roles ?? []" :key="r.key"><input v-model="s.roles" type="checkbox" :value="r.key" />{{ localized(r.name, locale) }}</label>
      </div>
      <div class="rg-checks"><span>{{ t('apr.escalate_to') }}</span>
        <label v-for="r in (list.data.value?.roles ?? []).slice(0, 3)" :key="r.key"><input v-model="s.escalate_roles" type="checkbox" :value="r.key" />{{ localized(r.name, locale) }}</label>
      </div>
      <button v-if="form.steps.length > 1" type="button" class="rg-btn rg-btn-secondary" @click="form.steps.splice(i, 1)">{{ t('apr.remove_step') }}</button>
    </fieldset>
    <div class="rg-row">
      <button type="button" class="rg-btn rg-btn-secondary" :disabled="form.steps.length >= 10" @click="form.steps.push(blankStep())">{{ t('apr.add_step') }}</button>
      <button class="rg-btn rg-btn-primary" type="submit" :disabled="action.busy.value" data-testid="save-workflow">{{ t('common.save') }}</button>
      <button class="rg-btn rg-btn-secondary" type="button" @click="open = false">{{ t('common.cancel') }}</button>
    </div>
  </form>

  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" :empty-text="t('apr.no_workflows')" @retry="list.reload">
    <div class="rg-stack">
      <article v-for="w in list.data.value?.data" :key="w.id" class="rg-card">
        <div class="rg-toolbar">
          <h2>{{ w.name }} <span :class="['rg-chip', w.is_enabled ? 'rg-chip-success' : 'rg-chip-info']">{{ t(w.is_enabled ? 'apr.enabled' : 'apr.disabled') }}</span></h2>
          <div class="rg-row">
            <button class="rg-btn rg-btn-secondary" @click="toggle(w)">{{ t(w.is_enabled ? 'apr.disable' : 'apr.enable') }}</button>
            <button class="rg-btn rg-btn-secondary" @click="start(w)">{{ t('common.edit') }}</button>
          </div>
        </div>
        <p class="rg-muted">
          <template v-if="w.conditions.min_amount_iqd">{{ t('apr.from_amount', { amount: formatIQD(w.conditions.min_amount_iqd, locale) }) }} · </template>
          <template v-if="w.conditions.campaign_only">{{ t('apr.campaign_only') }} · </template>
          {{ t('apr.pending_count', { n: w.pending }) }}
        </p>
        <ol>
          <li v-for="s in w.steps" :key="s.sequence">{{ t(`apr.mode.${s.mode}`) }}: {{ s.roles.map(roleName).join('، ') }}<template v-if="s.min_amount_iqd"> · {{ t('apr.from_amount', { amount: formatIQD(s.min_amount_iqd, locale) }) }}</template> · {{ t('apr.hours', { n: s.expiry_hours }) }}</li>
        </ol>
      </article>
    </div>
  </StatePanel>
</template>
