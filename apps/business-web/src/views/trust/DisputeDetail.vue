<script setup lang="ts">
import { computed, ref } from 'vue'
import { DisputeStatus, DisputeTimeline, StatePanel, api, formatDateTime, formatIQD, get, post, useAction, useI18n, useResource } from '@rafgo/web-core'
import type { Dispute } from './types'

const props = defineProps<{ org: string; dispute: string }>()
const { t, locale } = useI18n()
const base = computed(() => `/organizations/${props.org}/disputes/${props.dispute}`)
const res = useResource(() => get<Dispute>(base.value))
const d = computed(() => res.data.value)
const body = ref('')
const file = ref<File | null>(null)
const appealReason = ref('')
const action = useAction()
async function reply() {
  const fd = new FormData()
  if (body.value) fd.append('body', body.value)
  if (file.value) fd.append('file', file.value)
  const r = await action.run(() => api<Dispute>('POST', `${base.value}/messages`, fd))
  if (r) { res.data.value = r; body.value = ''; file.value = null }
}
async function appeal() {
  const r = await action.run(() => post<Dispute>(`${base.value}/appeal`, { reason: appealReason.value }))
  if (r) res.reload()
}
</script>

<template>
  <StatePanel :loading="res.loading.value && !d" :error="res.error.value" :empty="false" @retry="res.reload">
    <template v-if="d">
      <p><RouterLink :to="{ name: 'disputes', params: { org } }">← {{ t('nav.disputes') }}</RouterLink></p>
      <div class="rg-toolbar">
        <h1>{{ t(`dispute.type.${d.type}`) }}</h1>
        <DisputeStatus :status="d.status" :outcome="d.outcome" />
      </div>
      <div class="rg-grid">
        <section class="rg-card">
          <dl class="rg-dl">
            <dt>{{ t('task.title') }}</dt><dd>{{ d.task?.title ?? '—' }}</dd>
            <dt>{{ t('dispute.worker') }}</dt><dd>{{ d.worker ?? '—' }}</dd>
            <dt>{{ t('dispute.title') }}</dt><dd>{{ t(`dispute.opened_by.${d.opened_by_side}`) }} · {{ formatDateTime(d.created_at, locale) }}</dd>
            <template v-if="d.claim_amount_iqd"><dt>{{ t('dispute.claim') }}</dt><dd class="rg-num">{{ formatIQD(d.claim_amount_iqd, locale) }}</dd></template>
            <template v-if="d.assigned_to"><dt>{{ t('dispute.assigned_to') }}</dt><dd>{{ d.assigned_to }}</dd></template>
          </dl>
          <p class="rg-timeline-body">{{ d.reason }}</p>
        </section>
        <section v-if="d.can_appeal" class="rg-card">
          <h2>{{ t('dispute.appeal') }}</h2>
          <p class="rg-muted">{{ t('dispute.appeal_until', { d: formatDateTime(d.appeal_until!, locale) }) }}</p>
          <form @submit.prevent="appeal">
            <div class="rg-field"><label for="ar">{{ t('dispute.appeal_reason') }}</label><textarea id="ar" v-model="appealReason" class="rg-textarea" minlength="5" required /></div>
            <button class="rg-btn rg-btn-primary" :disabled="action.busy.value || appealReason.length < 5">{{ t('dispute.appeal') }}</button>
          </form>
        </section>
      </div>
      <section class="rg-section">
        <h2>{{ t('dispute.timeline') }}</h2>
        <DisputeTimeline :events="d.events ?? []" />
      </section>
      <form v-if="d.status !== 'closed'" class="rg-card" @submit.prevent="reply">
        <div class="rg-field"><label for="rb">{{ t('dispute.reply') }}</label><textarea id="rb" v-model="body" class="rg-textarea" maxlength="2000" /></div>
        <div class="rg-field"><label for="rf">{{ t('dispute.attach') }}</label><input id="rf" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" @change="file = ($event.target as HTMLInputElement).files?.[0] ?? null" /></div>
        <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
        <button class="rg-btn rg-btn-primary" :disabled="action.busy.value || (!body && !file)">{{ t('dispute.send') }}</button>
      </form>
    </template>
  </StatePanel>
</template>
