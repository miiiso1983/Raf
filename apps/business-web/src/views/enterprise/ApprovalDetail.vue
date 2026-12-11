<script setup lang="ts">
import { ref } from 'vue'
import { StatePanel, StatusChip, formatDateTime, formatIQD, get, post, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import type { ApprovalRow } from './types'

const props = defineProps<{ org: string; approval: string }>()
const { t, locale } = useI18n()
const { state } = useSession()
const base = `/organizations/${props.org}/approvals/${props.approval}`
const r = useResource(() => get<ApprovalRow>(base))
const action = useAction()
const reason = ref('')
async function decide(decision: 'approve' | 'reject' | 'return') {
  const res = await action.run(() => post<ApprovalRow & { task_status: string }>(`${base}/decision`, { decision, reason: reason.value || null }), (x) => t(`apr.done.${x.status === 'pending' ? 'next' : x.status}`))
  if (res) {
    reason.value = ''
    r.reload()
  }
}
async function cancelRequest() {
  if (await action.run(() => post(`${base}/cancel`, {}), t('apr.done.withdrawn'))) r.reload()
}
const mine = () => r.data.value?.requested_by.name && state.me && r.data.value.status === 'pending' && !r.data.value.can_decide
</script>

<template>
  <StatePanel :loading="r.loading.value" :error="r.error.value" @retry="r.reload">
    <template v-if="r.data.value">
      <div class="rg-toolbar">
        <h1>{{ t('apr.request') }}: {{ r.data.value.task?.title }}</h1>
        <StatusChip :status="r.data.value.status" />
      </div>
      <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status" data-testid="apr-notice">{{ action.notice.value }}</p>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <section class="rg-card">
        <dl class="rg-dl">
          <dt>{{ t('task.title') }}</dt><dd><RouterLink v-if="r.data.value.task" :to="{ name: 'task', params: { org, task: r.data.value.task.id } }">{{ r.data.value.task.title }}</RouterLink></dd>
          <dt>{{ t('task.when') }}</dt><dd>{{ formatDateTime(r.data.value.task?.starts_at, locale) }}</dd>
          <dt>{{ t('apr.amount') }}</dt><dd class="rg-num">{{ r.data.value.task?.required_workers }} × {{ formatIQD(r.data.value.task?.pay_per_worker_iqd ?? 0, locale) }} = <strong>{{ formatIQD(r.data.value.amount_iqd, locale) }}</strong></dd>
          <dt>{{ t('apr.workflow') }}</dt><dd>{{ r.data.value.workflow }}</dd>
          <dt>{{ t('apr.requested_by') }}</dt><dd>{{ r.data.value.requested_by.name }}</dd>
          <template v-if="r.data.value.status === 'pending'"><dt>{{ t('apr.step') }}</dt><dd>{{ t('apr.step_of', { n: r.data.value.current_step ?? 0, total: r.data.value.steps_total }) }} · {{ t('apr.due') }} {{ formatDateTime(r.data.value.step_due_at, locale) }}</dd>
            <dt>{{ t('apr.approvers') }}</dt><dd>{{ r.data.value.approvers?.map((a) => a.name).join('، ') }}</dd></template>
          <template v-if="r.data.value.reason"><dt>{{ t('apr.reason') }}</dt><dd>{{ r.data.value.reason }}</dd></template>
        </dl>
        <div v-if="r.data.value.can_decide" class="rg-stack rg-section">
          <div class="rg-field"><label for="areason">{{ t('apr.reason_hint') }}</label><textarea id="areason" v-model="reason" class="rg-input" rows="2" maxlength="500" /></div>
          <div class="rg-row">
            <button class="rg-btn rg-btn-primary" :disabled="action.busy.value" data-testid="approve" @click="decide('approve')">{{ t('apr.approve') }}</button>
            <button class="rg-btn rg-btn-secondary" :disabled="action.busy.value || !reason" @click="decide('return')">{{ t('apr.return') }}</button>
            <button class="rg-btn rg-btn-danger" :disabled="action.busy.value || !reason" @click="decide('reject')">{{ t('apr.reject') }}</button>
          </div>
        </div>
        <button v-else-if="mine()" class="rg-btn rg-btn-secondary rg-section" @click="cancelRequest">{{ t('apr.withdraw') }}</button>
      </section>
      <section class="rg-card rg-section">
        <h2>{{ t('apr.steps') }}</h2>
        <ol>
          <li v-for="s in r.data.value.steps" :key="s.sequence" :class="{ 'rg-muted': s.skipped }">
            {{ t(`apr.mode.${s.mode}`) }}<template v-if="s.min_amount_iqd"> · {{ t('apr.from_amount', { amount: formatIQD(s.min_amount_iqd, locale) }) }}</template><template v-if="s.skipped"> · {{ t('apr.skipped') }}</template>
          </li>
        </ol>
        <h2>{{ t('apr.history') }}</h2>
        <ul class="rg-list">
          <li v-for="(d, i) in r.data.value.decisions" :key="i" class="rg-list-item">
            <strong>{{ t(`apr.decision.${d.decision}`) }}</strong> · {{ d.by?.name ?? t('apr.system') }}<template v-if="d.on_behalf_of"> ({{ t('apr.on_behalf', { name: d.on_behalf_of.name ?? '' }) }})</template>
            · {{ formatDateTime(d.at, locale) }}<div v-if="d.reason" class="rg-muted">{{ d.reason }}</div>
          </li>
        </ul>
      </section>
    </template>
  </StatePanel>
</template>
