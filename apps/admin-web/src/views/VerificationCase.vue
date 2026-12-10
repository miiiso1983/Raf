<script setup lang="ts">
import { onBeforeUnmount, reactive, ref } from 'vue'
import { StatePanel, StatusChip, apiBlobUrl, formatDateTime, get, localized, post, useAction, useI18n, useResource } from '@rafgo/web-core'

interface Doc { id: string; doc_type: string; mime: string; viewable: boolean; uploaded_at: string }
interface CaseDetail {
  id: string; subject_type: string; status: string; submitted_at: string; sla_due_at: string; overdue: boolean
  subject: Record<string, unknown> & { trade_name?: Record<string, string> }
  documents: Doc[]
  history: { from_status: string | null; to_status: string; reason_code: string | null; note: string | null; created_at: string }[]
}

const props = defineProps<{ id: string }>()
const { t, locale } = useI18n()
const res = useResource(() => get<CaseDetail>(`/admin/verification/cases/${props.id}`))
const form = reactive({ decision: 'verified', reason_code: '', note: '' })
const action = useAction()
const docUrl = ref<string | null>(null)
const docMime = ref('')
const docError = ref('')

async function viewDoc(d: Doc) {
  docError.value = ''
  if (docUrl.value) URL.revokeObjectURL(docUrl.value)
  try {
    docUrl.value = await apiBlobUrl(`/admin/verification/cases/${props.id}/documents/${d.id}`)
    docMime.value = d.mime
  } catch (e) {
    docError.value = (e as Error).message
  }
}
onBeforeUnmount(() => docUrl.value && URL.revokeObjectURL(docUrl.value))

async function decide() {
  const r = await action.run(() => post(`/admin/verification/cases/${props.id}/decision`, {
    decision: form.decision, reason_code: form.reason_code || null, note: form.note || null,
  }), t('ver.decided'))
  if (r) res.reload()
}
const SUBJECT_LABELS: Record<string, string> = { full_name: 'common.name', age: 'ver.age', experience_years: 'ver.experience', phone: 'auth.phone', governorate_code: 'org.governorate' }
</script>

<template>
  <RouterLink :to="{ name: 'verification' }">→ {{ t('ver.queue') }}</RouterLink>
  <StatePanel :loading="res.loading.value && !res.data.value" :error="res.error.value" @retry="res.reload">
    <template v-if="res.data.value">
      <div class="rg-toolbar">
        <h1>{{ t('ver.case') }}: {{ t(`ver.subject.${res.data.value.subject_type}`) }}</h1>
        <StatusChip :status="res.data.value.status" />
      </div>
      <div class="rg-grid">
        <section class="rg-card">
          <dl>
            <template v-for="(v, k) in res.data.value.subject" :key="k">
              <template v-if="k !== 'id'">
                <dt class="rg-muted">{{ SUBJECT_LABELS[k] ? t(SUBJECT_LABELS[k]) : k }}</dt>
                <dd>{{ k === 'trade_name' ? localized(v as Record<string, string>, locale) : (v ?? '—') }}</dd>
              </template>
            </template>
          </dl>
        </section>
        <section class="rg-card">
          <h2>{{ t('ver.documents') }}</h2>
          <ul class="rg-list">
            <li v-for="d in res.data.value.documents" :key="d.id" class="rg-list-item">
              <span>{{ d.doc_type }} <span class="rg-muted">{{ formatDateTime(d.uploaded_at, locale) }}</span></span>
              <button v-if="d.viewable" class="rg-btn rg-btn-secondary" @click="viewDoc(d)">{{ t('ver.view_doc') }}</button>
            </li>
          </ul>
          <p v-if="docError" class="rg-error" role="alert">{{ docError }}</p>
          <img v-if="docUrl && docMime.startsWith('image/')" :src="docUrl" alt="" style="max-width: 100%; margin-block-start: var(--rg-space-3)" />
          <a v-else-if="docUrl" :href="docUrl" target="_blank" rel="noopener">PDF ↗</a>
        </section>
        <form class="rg-card" @submit.prevent="decide">
          <h2>{{ t('ver.decision') }}</h2>
          <div class="rg-field">
            <label for="dec">{{ t('ver.decision') }}</label>
            <select id="dec" v-model="form.decision" class="rg-select">
              <option v-for="d in ['under_review', 'verified', 'info_requested', 'rejected']" :key="d" :value="d">{{ t(`ver.decision.${d}`) }}</option>
            </select>
          </div>
          <div class="rg-field"><label for="rc">{{ t('ver.reason_code') }}</label><input id="rc" v-model="form.reason_code" class="rg-input" dir="ltr" maxlength="60" :required="form.decision === 'rejected'" /></div>
          <div class="rg-field"><label for="nt">{{ t('ver.note') }}</label><textarea id="nt" v-model="form.note" class="rg-textarea" maxlength="2000" :required="form.decision === 'info_requested'" /></div>
          <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
          <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
          <button class="rg-btn rg-btn-primary" :disabled="action.busy.value">{{ t('common.confirm') }}</button>
        </form>
      </div>
      <section class="rg-card" style="margin-block-start: var(--rg-space-4)">
        <h2>{{ t('ver.history') }}</h2>
        <ul class="rg-list">
          <li v-for="(h, i) in res.data.value.history" :key="i" class="rg-list-item">
            <span>{{ h.from_status ? t(`status.${h.from_status}`) + ' ← ' : '' }}{{ t(`status.${h.to_status}`) }}<span v-if="h.reason_code" class="rg-muted"> ({{ h.reason_code }})</span></span>
            <span class="rg-muted">{{ formatDateTime(h.created_at, locale) }}</span>
          </li>
        </ul>
      </section>
    </template>
  </StatePanel>
</template>
