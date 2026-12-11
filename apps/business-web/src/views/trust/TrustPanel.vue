<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { StarInput, formatDateTime, get, post, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import type { Dispute, RatingStatus } from './types'

/** Rating (double-blind), dispute and message actions for one approved or finished booking (REQ-RAT-001, REQ-DSP-001, REQ-MSG-001). */
const props = defineProps<{ org: string; task: string; assignment: string; worker: string; approved: boolean }>()
const { t, locale } = useI18n()
const { can } = useSession()
const router = useRouter()
const base = computed(() => `/organizations/${props.org}/tasks/${props.task}/assignments/${props.assignment}/rating`)
const rating = useResource(() => (props.approved ? get<RatingStatus>(base.value) : Promise.resolve(null)))
const scores = reactive<Record<string, number | null>>({})
const comment = ref('')
const action = useAction()
const ready = computed(() => !!rating.data.value && rating.data.value.criteria.every((c) => scores[c]))

async function rate() {
  const r = await action.run(() => post<RatingStatus>(base.value, { scores, comment: comment.value || null }), t('rating.sent'))
  if (r) rating.data.value = r
}

const dlg = ref<HTMLDialogElement>()
const form = reactive({ type: 'quality', reason: '', claim: null as number | null })
const TYPES = ['attendance', 'quality', 'cancellation', 'overtime', 'rating_appeal', 'safety']
async function openDispute() {
  const body: Record<string, unknown> = { type: form.type, assignment_id: props.assignment, reason: form.reason, claim_amount_iqd: form.claim || null }
  if (form.type === 'rating_appeal') body.rating_id = rating.data.value?.theirs?.id
  const d = await action.run(() => post<Dispute>(`/organizations/${props.org}/disputes`, body), t('dispute.opened_ok'))
  if (d) router.push({ name: 'dispute', params: { org: props.org, dispute: d.id } })
}
async function message() {
  const c = await action.run(() => post<{ id: string }>('/conversations', { type: 'task', task_id: props.task, worker_id: props.worker }))
  if (c) router.push({ name: 'messages', params: { org: props.org }, query: { c: c.id } })
}
</script>

<template>
  <section class="rg-card rg-section" data-testid="trust-panel">
    <div class="rg-toolbar">
      <h2>{{ t('rating.title') }}</h2>
      <div class="rg-row">
        <RouterLink class="rg-btn rg-btn-secondary" :to="{ name: 'passport', params: { org, worker } }">{{ t('passport.title') }}</RouterLink>
        <button v-if="can('messages.task')" class="rg-btn rg-btn-secondary" type="button" data-testid="message-worker" @click="message">{{ t('msg.message_worker') }}</button>
        <button v-if="can('disputes.manage')" class="rg-btn rg-btn-secondary" type="button" data-testid="open-dispute" @click="dlg?.showModal()">{{ t('dispute.open') }}</button>
      </div>
    </div>
    <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
    <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
    <p v-if="!approved" class="rg-muted">{{ t('rating.not_ready') }}</p>
    <template v-else-if="rating.data.value">
      <form v-if="rating.data.value.can_rate && can('ratings.submit')" data-testid="rating-form" @submit.prevent="rate">
        <p class="rg-muted">{{ t('rating.window', { d: formatDateTime(rating.data.value.window_ends_at, locale) }) }}</p>
        <div class="rg-grid">
          <StarInput v-for="c in rating.data.value.criteria" :key="c" v-model="scores[c]" :name="`s-${c}`" :label="t(`rating.c.${c}`)" />
        </div>
        <div class="rg-field"><label for="rc">{{ t('rating.comment') }}</label><textarea id="rc" v-model="comment" class="rg-textarea" maxlength="1000" /></div>
        <button class="rg-btn rg-btn-primary" :disabled="!ready || action.busy.value">{{ t('rating.submit') }}</button>
      </form>
      <div class="rg-grid">
        <div v-if="rating.data.value.mine" class="rg-stack">
          <strong>{{ t('rating.mine') }} · <span class="rg-score rg-num">{{ rating.data.value.mine.overall }}</span> / 5</strong>
          <span v-for="(v, k) in rating.data.value.mine.scores" :key="k" class="rg-muted">{{ t(`rating.c.${k}`) }}: {{ '★'.repeat(v) }}</span>
        </div>
        <div v-if="rating.data.value.theirs || rating.data.value.mine" class="rg-stack">
          <strong>{{ t('rating.theirs') }}</strong>
          <template v-if="rating.data.value.theirs?.scores">
            <span class="rg-score rg-num">{{ rating.data.value.theirs.overall }} / 5</span>
            <span v-for="(v, k) in rating.data.value.theirs.scores" :key="k" class="rg-muted">{{ t(`rating.c.${k}`) }}: {{ '★'.repeat(v) }}</span>
            <p v-if="rating.data.value.theirs.comment">“{{ rating.data.value.theirs.comment }}”</p>
          </template>
          <span v-else class="rg-muted">{{ t('rating.hidden_until') }}</span>
        </div>
      </div>
    </template>

    <dialog ref="dlg" class="rg-dialog" aria-labelledby="dsp-title">
      <form @submit.prevent="openDispute">
        <h2 id="dsp-title">{{ t('dispute.open') }}</h2>
        <div class="rg-field">
          <label for="dt">{{ t('dispute.type') }}</label>
          <select id="dt" v-model="form.type" class="rg-select">
            <option v-for="k in TYPES" :key="k" :value="k" :disabled="k === 'rating_appeal' && !rating.data.value?.theirs?.scores">{{ t(`dispute.type.${k}`) }}</option>
          </select>
        </div>
        <div class="rg-field"><label for="dr">{{ t('dispute.reason') }}</label><textarea id="dr" v-model="form.reason" class="rg-textarea" required minlength="5" maxlength="1000" /></div>
        <div class="rg-field"><label for="dc">{{ t('dispute.claim') }}</label><input id="dc" v-model.number="form.claim" type="number" min="1" class="rg-input rg-num" dir="ltr" /></div>
        <div class="rg-row">
          <button class="rg-btn rg-btn-primary" :disabled="action.busy.value || form.reason.length < 5">{{ t('common.confirm') }}</button>
          <button class="rg-btn rg-btn-secondary" type="button" @click="dlg?.close()">{{ t('common.cancel') }}</button>
        </div>
      </form>
    </dialog>
  </section>
</template>
