<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { StatePanel, formatDateTime, get, post, useAction, useI18n, useResource } from '@rafgo/web-core'
import type { Signal } from './RiskCenter.vue'

interface Case { id: string; title: string; severity: string; status: string; outcome: string | null; subject: { type: string; name: string | null }; assigned_to: string | null; restricted_until: string | null
  signals: Signal[]; notes: { kind: string; body: string | null; by: string; at: string }[]; other_signals: Signal[] }
const props = defineProps<{ id: string }>()
const { t, locale } = useI18n()
const res = useResource(() => get<Case>(`/admin/risk/cases/${props.id}`))
const c = computed(() => res.data.value)
const action = useAction()
const f = reactive({ note: '', outcome: 'warning', days: 7 })
const link = ref<number[]>([])
async function act(body: Record<string, unknown>) {
  if (await action.run(() => post(`/admin/risk/cases/${props.id}/actions`, body), t('adm.saved'))) { f.note = ''; link.value = []; res.reload() }
}
</script>

<template>
  <StatePanel :loading="res.loading.value && !c" :error="res.error.value" :empty="false" @retry="res.reload">
    <template v-if="c">
      <p><RouterLink :to="{ name: 'risk' }">← {{ t('nav.risk_center') }}</RouterLink></p>
      <div class="rg-toolbar">
        <h1>{{ c.title }}</h1>
        <div class="rg-row"><span class="rg-chip rg-chip-warning">{{ t(`risk.status.${c.status}`) }}</span><span v-if="c.outcome" class="rg-chip rg-chip-info">{{ t(`risk.outcome.${c.outcome}`) }}</span></div>
      </div>
      <p class="rg-muted">{{ t('risk.subject') }}: <strong>{{ c.subject.name ?? '—' }}</strong> · {{ t('dispute.assigned_to') }}: {{ c.assigned_to ?? '—' }}</p>
      <p v-if="c.restricted_until" class="rg-banner rg-banner-danger">{{ t('risk.restricted_until', { d: formatDateTime(c.restricted_until, locale) }) }}</p>
      <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <div class="rg-grid">
        <section class="rg-card">
          <div class="rg-field"><label for="rn">{{ t('adm.note') }}</label><textarea id="rn" v-model="f.note" class="rg-textarea" /></div>
          <div class="rg-row">
            <button v-if="!c.assigned_to" class="rg-btn rg-btn-secondary" @click="act({ action: 'assign_me' })">{{ t('risk.assign_me') }}</button>
            <button class="rg-btn rg-btn-secondary" :disabled="!f.note" @click="act({ action: 'note', note: f.note })">{{ t('adm.add_note') }}</button>
            <button v-if="['open', 'investigating'].includes(c.status)" class="rg-btn rg-btn-primary" :disabled="!f.note" @click="act({ action: 'confirm', note: f.note })">{{ t('risk.confirm') }}</button>
            <button v-if="c.restricted_until" class="rg-btn rg-btn-secondary" :disabled="!f.note" @click="act({ action: 'lift', note: f.note })">{{ t('risk.lift') }}</button>
          </div>
          <template v-if="c.status !== 'closed'">
            <hr />
            <div class="rg-row">
              <select v-model="f.outcome" class="rg-select" :aria-label="t('adm.outcome')">
                <option v-for="k in ['no_action', 'warning', 'temporary_restriction', 'referred']" :key="k" :value="k" :disabled="k === 'temporary_restriction' && c.status !== 'confirmed'">{{ t(`risk.outcome.${k}`) }}</option>
              </select>
              <input v-if="f.outcome === 'temporary_restriction'" v-model.number="f.days" type="number" min="1" max="365" class="rg-input rg-num" :aria-label="t('risk.restrict_days')" style="width: 100px" />
              <button class="rg-btn rg-btn-primary" :disabled="!f.note" @click="act({ action: 'close', note: f.note, outcome: f.outcome, restrict_days: f.outcome === 'temporary_restriction' ? f.days : null })">{{ t('risk.close') }}</button>
            </div>
          </template>
        </section>
        <section class="rg-card">
          <h2>{{ t('risk.notes') }}</h2>
          <ul class="rg-list"><li v-for="(n, i) in c.notes" :key="i" class="rg-list-item" style="flex-direction: column; align-items: flex-start"><span class="rg-muted">{{ n.by }} · {{ formatDateTime(n.at, locale) }}</span><span>{{ n.body }}</span></li></ul>
        </section>
      </div>
      <section class="rg-section">
        <h2>{{ t('risk.linked') }}</h2>
        <ul class="rg-list"><li v-for="s in c.signals" :key="s.id" class="rg-list-item"><span>{{ t(`risk.kind.${s.kind}`) }} · {{ t(`risk.sev.${s.severity}`) }}</span><span class="rg-muted">{{ formatDateTime(s.created_at, locale) }}</span></li></ul>
      </section>
      <section v-if="c.other_signals.length" class="rg-section">
        <h2>{{ t('risk.other_open') }}</h2>
        <ul class="rg-list"><li v-for="s in c.other_signals" :key="s.id" class="rg-list-item"><label class="rg-row" style="gap: 6px"><input v-model="link" type="checkbox" :value="s.id" />{{ t(`risk.kind.${s.kind}`) }}</label><span class="rg-muted">{{ formatDateTime(s.created_at, locale) }}</span></li></ul>
        <button class="rg-btn rg-btn-secondary" style="margin-block-start: 8px" :disabled="!link.length" @click="act({ action: 'link', signal_ids: link })">{{ t('risk.link') }}</button>
      </section>
    </template>
  </StatePanel>
</template>
