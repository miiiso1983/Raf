<script setup lang="ts">
import { computed, reactive } from 'vue'
import { DisputeStatus, DisputeTimeline, StatePanel, formatDateTime, formatIQD, get, post, useAction, useI18n, useResource, useSession, type DisputeEvent } from '@rafgo/web-core'

interface D {
  id: string; type: string; status: string; outcome: string | null; opened_by_side: string; reason: string; claim_amount_iqd: number | null; organization: string | null; worker: string | null
  task: { title: string } | null; assigned_to: string | null; appeal_of: string | null; appeal_until: string | null; enforced: boolean; created_at: string; decided_at: string | null
  events: DisputeEvent[]; officers: { id: string; name: string }[]; appeal_original_decider: string | null
}
const props = defineProps<{ id: string }>()
const { t, locale } = useI18n()
const { state } = useSession()
const base = computed(() => `/admin/disputes/${props.id}`)
const res = useResource(() => get<D>(base.value))
const d = computed(() => res.data.value)
const action = useAction()
const f = reactive({ assignee: '', to: 'both', question: '', note: '', internal: true, outcome: 'upheld', decision: '', adjustment: null as number | null, enforce: '' })
const open = computed(() => d.value && ['open', 'awaiting_parties', 'under_review'].includes(d.value.status))
const blocked = computed(() => !!d.value?.appeal_original_decider && d.value.appeal_original_decider === state.me?.id)
async function act(path: string, body: Record<string, unknown>, ok?: string) {
  const r = await action.run(() => post<D>(`${base.value}/${path}`, body), ok ?? t('adm.saved'))
  if (r) res.reload()
}
</script>

<template>
  <StatePanel :loading="res.loading.value && !d" :error="res.error.value" :empty="false" @retry="res.reload">
    <template v-if="d">
      <p><RouterLink :to="{ name: 'disputes' }">← {{ t('nav.dispute_center') }}</RouterLink></p>
      <div class="rg-toolbar"><h1>{{ t(`dispute.type.${d.type}`) }}</h1><DisputeStatus :status="d.status" :outcome="d.outcome" /></div>
      <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <p v-if="d.appeal_of" class="rg-banner rg-banner-warning">{{ t('adm.appeal_other_officer') }}</p>
      <div class="rg-grid">
        <section class="rg-card">
          <dl class="rg-dl">
            <dt>{{ t('dispute.company') }}</dt><dd>{{ d.organization ?? '—' }}</dd>
            <dt>{{ t('dispute.worker') }}</dt><dd>{{ d.worker ?? '—' }}</dd>
            <dt>{{ t('nav.disputes') }}</dt><dd>{{ d.task?.title ?? '—' }}</dd>
            <dt>{{ t('dispute.title') }}</dt><dd>{{ t(`dispute.opened_by.${d.opened_by_side}`) }} · {{ formatDateTime(d.created_at, locale) }}</dd>
            <template v-if="d.claim_amount_iqd"><dt>{{ t('dispute.claim') }}</dt><dd class="rg-num">{{ formatIQD(d.claim_amount_iqd, locale) }}</dd></template>
            <dt>{{ t('dispute.assigned_to') }}</dt><dd>{{ d.assigned_to ?? '—' }}</dd>
          </dl>
          <p class="rg-timeline-body">{{ d.reason }}</p>
        </section>
        <section v-if="open" class="rg-card">
          <form @submit.prevent="act('assign', { assignee: f.assignee })">
            <div class="rg-field"><label for="as">{{ t('adm.assign_to') }}</label>
              <select id="as" v-model="f.assignee" class="rg-select" required><option v-for="o in d.officers" :key="o.id" :value="o.id">{{ o.name }}</option></select></div>
            <button class="rg-btn rg-btn-secondary" :disabled="!f.assignee || action.busy.value">{{ t('adm.assign') }}</button>
          </form>
          <hr />
          <form @submit.prevent="act('clarification', { to: f.to, question: f.question }); f.question = ''">
            <div class="rg-field"><label for="ct">{{ t('adm.clarify_to') }}</label>
              <select id="ct" v-model="f.to" class="rg-select"><option v-for="k in ['worker', 'requester', 'both']" :key="k" :value="k">{{ t(`adm.clarify_to.${k}`) }}</option></select></div>
            <div class="rg-field"><label for="cq">{{ t('adm.question') }}</label><textarea id="cq" v-model="f.question" class="rg-textarea" required /></div>
            <button class="rg-btn rg-btn-secondary" :disabled="!f.question || action.busy.value">{{ t('adm.clarify') }}</button>
          </form>
        </section>
        <section v-if="open" class="rg-card" data-testid="decide-form">
          <h2>{{ t('adm.decide') }}</h2>
          <form @submit.prevent="act('decision', { outcome: f.outcome, note: f.decision, adjustment_iqd: f.adjustment || null }, t('adm.decided'))">
            <div class="rg-field"><label for="oc">{{ t('adm.outcome') }}</label>
              <select id="oc" v-model="f.outcome" class="rg-select"><option v-for="k in ['upheld', 'partially_upheld', 'rejected']" :key="k" :value="k">{{ t(`dispute.outcome.${k}`) }}</option></select></div>
            <div class="rg-field"><label for="dn">{{ t('adm.decision_note') }}</label><textarea id="dn" v-model="f.decision" class="rg-textarea" required minlength="5" /></div>
            <div v-if="d.type === 'payment'" class="rg-field"><label for="adj">{{ t('adm.adjustment') }}</label><input id="adj" v-model.number="f.adjustment" type="number" class="rg-input rg-num" dir="ltr" /></div>
            <button class="rg-btn rg-btn-primary" :disabled="blocked || f.decision.length < 5 || action.busy.value">{{ t('adm.decide') }}</button>
          </form>
        </section>
        <section v-if="d.status === 'resolved'" class="rg-card">
          <form v-if="!d.enforced" @submit.prevent="act('enforcement', { note: f.enforce })">
            <div class="rg-field"><label for="en">{{ t('adm.enforce_note') }}</label><textarea id="en" v-model="f.enforce" class="rg-textarea" required /></div>
            <button class="rg-btn rg-btn-primary" :disabled="!f.enforce || action.busy.value">{{ t('adm.enforce') }}</button>
          </form>
          <button class="rg-btn rg-btn-secondary" style="margin-block-start: 12px" :disabled="action.busy.value" @click="act('close', {})">{{ t('adm.close') }}</button>
        </section>
      </div>
      <section class="rg-section">
        <h2>{{ t('dispute.timeline') }}</h2>
        <DisputeTimeline :events="d.events" />
        <form v-if="d.status !== 'closed'" class="rg-card" style="margin-block-start: 12px" @submit.prevent="act('notes', { body: f.note, internal: f.internal }); f.note = ''">
          <div class="rg-field"><label for="nb">{{ t('adm.note') }}</label><textarea id="nb" v-model="f.note" class="rg-textarea" required /></div>
          <label class="rg-row" style="gap: 6px; margin-block-end: 12px"><input v-model="f.internal" type="checkbox" />{{ t('adm.internal') }}</label>
          <button class="rg-btn rg-btn-secondary" :disabled="!f.note || action.busy.value">{{ t('adm.add_note') }}</button>
        </form>
      </section>
    </template>
  </StatePanel>
</template>
