<script setup lang="ts">
import { computed, reactive } from 'vue'
import { StatePanel, formatDateTime, get, patch, post, useAction, useI18n, useResource } from '@rafgo/web-core'
import type { Lead } from './CrmView.vue'

interface Full extends Lead {
  contacts: { id: string; name: string; role: string | null; phone: string | null; email: string | null }[]
  activities: { kind: string; body: string | null; data: Record<string, unknown> | null; by: string; at: string }[]
  offers: { id: string; title: string; commission_pct: number | null; free_tasks: number | null; terms: string | null; valid_until: string | null; status: string }[]
}
const props = defineProps<{ id: string }>()
const { t, locale } = useI18n()
const base = computed(() => `/admin/crm/leads/${props.id}`)
const res = useResource(() => get<Full>(base.value))
const l = computed(() => res.data.value)
const action = useAction()
const STAGES = ['new', 'contacted', 'qualified', 'proposal', 'negotiation', 'won', 'lost']
const f = reactive({ stage: '', lost: '', kind: 'call', body: '', cname: '', role: '', phone: '', email: '', otitle: '', pct: null as number | null, free: null as number | null, valid: '', terms: '' })
async function move() {
  const r = await action.run(() => patch<Full>(base.value, { stage: f.stage, lost_reason: f.stage === 'lost' ? f.lost : null, lock_version: l.value!.lock_version }), t('adm.saved'))
  if (r) res.data.value = r
}
async function act(body: Record<string, unknown>) {
  const r = await action.run(() => post<Full>(`${base.value}/actions`, body), t('adm.saved'))
  if (r) { res.data.value = r; Object.assign(f, { body: '', cname: '', role: '', phone: '', email: '', otitle: '', terms: '' }) }
}
async function offerStatus(id: string, status: string) {
  const r = await action.run(() => post<Full>(`/admin/crm/offers/${id}/status`, { status }))
  if (r) res.data.value = r
}
</script>

<template>
  <StatePanel :loading="res.loading.value && !l" :error="res.error.value" :empty="false" @retry="res.reload">
    <template v-if="l">
      <p><RouterLink :to="{ name: 'crm' }">← {{ t('crm.leads') }}</RouterLink></p>
      <div class="rg-toolbar">
        <h1>{{ l.company_name }}</h1>
        <form class="rg-row" @submit.prevent="move">
          <span class="rg-chip rg-chip-info">{{ t(`crm.stage.${l.stage}`) }}</span>
          <select v-model="f.stage" class="rg-select" :aria-label="t('crm.move')" required><option value="" disabled>{{ t('crm.move') }}</option><option v-for="s in STAGES.filter((s) => s !== l!.stage)" :key="s" :value="s">{{ t(`crm.stage.${s}`) }}</option></select>
          <input v-if="f.stage === 'lost'" v-model="f.lost" class="rg-input" :placeholder="t('crm.lost_reason')" :aria-label="t('crm.lost_reason')" required style="width: 200px" />
          <button class="rg-btn rg-btn-primary" :disabled="!f.stage || action.busy.value">{{ t('common.save') }}</button>
        </form>
      </div>
      <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <div class="rg-grid">
        <section class="rg-card">
          <dl class="rg-dl">
            <dt>{{ t('crm.sector') }}</dt><dd>{{ l.sector ?? '—' }}</dd>
            <dt>{{ t('crm.source') }}</dt><dd>{{ l.source ? t(`crm.src.${l.source}`) : '—' }}</dd>
            <dt>{{ t('crm.owner') }}</dt><dd>{{ l.owner ?? '—' }}</dd>
            <dt>{{ t('crm.expected') }}</dt><dd class="rg-num">{{ l.expected_monthly_tasks ?? '—' }}</dd>
            <dt>{{ t('crm.follow_up') }}</dt><dd>{{ l.next_follow_up_on ?? '—' }}</dd>
          </dl>
        </section>
        <section class="rg-card">
          <h2>{{ t('crm.contacts') }}</h2>
          <ul class="rg-list"><li v-for="c in l.contacts" :key="c.id" class="rg-list-item" style="flex-direction: column; align-items: flex-start"><strong>{{ c.name }}<template v-if="c.role"> · {{ c.role }}</template></strong><span class="rg-muted" dir="ltr">{{ [c.phone, c.email].filter(Boolean).join(' · ') }}</span></li></ul>
          <form style="margin-block-start: 12px" @submit.prevent="act({ action: 'contact', name: f.cname, role: f.role || null, phone: f.phone || null, email: f.email || null })">
            <div class="rg-row"><input v-model="f.cname" class="rg-input" :placeholder="t('crm.contact_name')" :aria-label="t('crm.contact_name')" required style="flex: 1; width: auto" /><input v-model="f.role" class="rg-input" :placeholder="t('crm.role')" :aria-label="t('crm.role')" style="flex: 1; width: auto" /></div>
            <div class="rg-row" style="margin-block: 8px"><input v-model="f.phone" class="rg-input" dir="ltr" :placeholder="t('crm.phone')" :aria-label="t('crm.phone')" style="flex: 1; width: auto" /><input v-model="f.email" type="email" class="rg-input" dir="ltr" :placeholder="t('crm.email')" :aria-label="t('crm.email')" style="flex: 1; width: auto" /></div>
            <button class="rg-btn rg-btn-secondary" :disabled="!f.cname">{{ t('crm.add_contact') }}</button>
          </form>
        </section>
        <section class="rg-card">
          <h2>{{ t('crm.offers') }}</h2>
          <ul class="rg-list">
            <li v-for="o in l.offers" :key="o.id" class="rg-list-item">
              <span><strong>{{ o.title }}</strong><br /><span class="rg-muted rg-num">{{ o.commission_pct !== null ? `${o.commission_pct}%` : '' }} {{ o.free_tasks ? `· ${o.free_tasks} ${t('crm.free_tasks')}` : '' }} {{ o.valid_until ? `· ${o.valid_until}` : '' }}</span></span>
              <select class="rg-select" :value="o.status" :aria-label="t('dispute.title')" @change="offerStatus(o.id, ($event.target as HTMLSelectElement).value)">
                <option v-for="s in ['draft', 'sent', 'accepted', 'rejected', 'expired']" :key="s" :value="s" :disabled="s === 'draft'">{{ t(`crm.offer.${s}`) }}</option>
              </select>
            </li>
          </ul>
          <form style="margin-block-start: 12px" @submit.prevent="act({ action: 'offer', title: f.otitle, commission_pct: f.pct, free_tasks: f.free, valid_until: f.valid || null, terms: f.terms || null })">
            <input v-model="f.otitle" class="rg-input" :placeholder="t('crm.offer_title')" :aria-label="t('crm.offer_title')" required />
            <div class="rg-row" style="margin-block: 8px">
              <input v-model.number="f.pct" type="number" min="0" max="100" step="0.5" class="rg-input rg-num" :placeholder="t('crm.commission')" :aria-label="t('crm.commission')" style="flex: 1; width: auto" />
              <input v-model.number="f.free" type="number" min="0" class="rg-input rg-num" :placeholder="t('crm.free_tasks')" :aria-label="t('crm.free_tasks')" style="flex: 1; width: auto" />
              <input v-model="f.valid" type="date" class="rg-input" :aria-label="t('crm.valid_until')" style="flex: 1; width: auto" />
            </div>
            <button class="rg-btn rg-btn-secondary" :disabled="!f.otitle">{{ t('crm.add_offer') }}</button>
          </form>
        </section>
      </div>
      <section class="rg-section">
        <h2>{{ t('crm.activities') }}</h2>
        <form class="rg-card rg-row" style="margin-block-end: 12px" @submit.prevent="act({ action: 'activity', kind: f.kind, body: f.body })">
          <select v-model="f.kind" class="rg-select" :aria-label="t('crm.add_activity')"><option v-for="k in ['call', 'meeting', 'email', 'note']" :key="k" :value="k">{{ t(`crm.kind.${k}`) }}</option></select>
          <input v-model="f.body" class="rg-input" :aria-label="t('adm.note')" required style="flex: 1; width: auto" />
          <button class="rg-btn rg-btn-secondary" :disabled="!f.body">{{ t('crm.add_activity') }}</button>
        </form>
        <ol class="rg-timeline">
          <li v-for="(a, i) in l.activities" :key="i">
            <div class="rg-timeline-head"><strong>{{ t(`crm.kind.${a.kind}`) }}</strong><span class="rg-muted">{{ a.by }} · {{ formatDateTime(a.at, locale) }}</span></div>
            <p v-if="a.body" class="rg-timeline-body">{{ a.body }}</p>
            <p v-if="a.kind === 'stage' && a.data?.to" class="rg-muted">→ {{ t(`crm.stage.${a.data.to}`) }}</p>
          </li>
        </ol>
      </section>
    </template>
  </StatePanel>
</template>
