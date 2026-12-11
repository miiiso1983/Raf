<script setup lang="ts">
import { reactive, ref } from 'vue'
import { StatePanel, formatDateTime, get, localized, post, useAction, useI18n, useResource } from '@rafgo/web-core'

interface P { id: string; name: Record<string, string>; audience: string; qualification: { type: string; count?: number }; reward: { type: string; rate_pct?: number; months?: number; description?: string }; status: string; starts_on: string; ends_on: string | null; referrals: number; qualified: number }
interface R { id: string; status: string; referee: string; referrer: string | null; program: Record<string, string> | null; flags: string[] | null; reward: { id: string; kind: string; status: string } | null; created_at: string }
const { t, locale } = useI18n()
const programs = useResource(() => get<{ data: P[] }>('/admin/referral-programs'))
const refStatus = ref('')
const referrals = useResource(() => get<{ data: R[]; counts: Record<string, number> }>(`/admin/referrals${refStatus.value ? `?status=${refStatus.value}` : ''}`))
const show = ref(false)
const f = reactive({ name: '', audience: 'worker', count: 5, reward: 'non_cash', rate: 10, months: 3, desc: '', starts: new Date().toISOString().slice(0, 10), ends: '' })
const action = useAction()
async function create() {
  const body = { name: { ar: f.name }, audience: f.audience,
    qualification: f.audience === 'worker' ? { type: 'approved_tasks', count: f.count } : { type: 'first_invoice_paid' },
    reward: f.reward === 'commission_discount' ? { type: 'commission_discount', rate_pct: f.rate, months: f.months } : { type: 'non_cash', description: f.desc },
    starts_on: f.starts, ends_on: f.ends || null }
  if (await action.run(() => post('/admin/referral-programs', body), t('adm.saved'))) { show.value = false; programs.reload() }
}
async function status(p: P, s: string) {
  if (await action.run(() => post(`/admin/referral-programs/${p.id}/status`, { status: s }))) programs.reload()
}
async function review(r: R, approve: boolean) {
  if (await action.run(() => post(`/admin/referrals/${r.id}/review`, { approve }))) referrals.reload()
}
async function fulfil(r: R) {
  if (await action.run(() => post(`/admin/referral-rewards/${r.reward!.id}/fulfil`))) referrals.reload()
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('grw.programs') }}</h1>
    <button class="rg-btn rg-btn-primary" data-testid="new-program" @click="show = !show">{{ t('grw.new_program') }}</button>
  </div>
  <p class="rg-banner rg-banner-warning">{{ t('grw.no_cash') }}</p>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  <form v-if="show" class="rg-card rg-section" @submit.prevent="create">
    <div class="rg-grid">
      <div class="rg-field"><label for="pn">{{ t('grw.name') }}</label><input id="pn" v-model="f.name" class="rg-input" required /></div>
      <div class="rg-field"><label for="pa">{{ t('grw.audience') }}</label><select id="pa" v-model="f.audience" class="rg-select"><option value="worker">{{ t('grw.audience.worker') }}</option><option value="organization">{{ t('grw.audience.organization') }}</option></select></div>
      <div class="rg-field"><label for="pq">{{ t('grw.qualification') }}</label><input id="pq" class="rg-input" :value="t(f.audience === 'worker' ? 'grw.q.approved_tasks' : 'grw.q.first_invoice_paid')" readonly /></div>
      <div v-if="f.audience === 'worker'" class="rg-field"><label for="pc">{{ t('grw.count') }}</label><input id="pc" v-model.number="f.count" type="number" min="1" max="100" class="rg-input rg-num" /></div>
      <div class="rg-field"><label for="pr">{{ t('grw.reward') }}</label><select id="pr" v-model="f.reward" class="rg-select"><option value="non_cash">{{ t('grw.r.non_cash') }}</option><option value="commission_discount">{{ t('grw.r.commission_discount') }}</option></select></div>
      <template v-if="f.reward === 'commission_discount'">
        <div class="rg-field"><label for="prr">{{ t('grw.rate') }}</label><input id="prr" v-model.number="f.rate" type="number" min="0" max="100" step="0.5" class="rg-input rg-num" /></div>
        <div class="rg-field"><label for="pm">{{ t('grw.months') }}</label><input id="pm" v-model.number="f.months" type="number" min="1" max="24" class="rg-input rg-num" /></div>
      </template>
      <div v-else class="rg-field"><label for="pd">{{ t('grw.desc') }}</label><input id="pd" v-model="f.desc" class="rg-input" required /></div>
      <div class="rg-field"><label for="ps">{{ t('grw.starts') }}</label><input id="ps" v-model="f.starts" type="date" class="rg-input" required /></div>
      <div class="rg-field"><label for="pe">{{ t('grw.ends') }}</label><input id="pe" v-model="f.ends" type="date" class="rg-input" /></div>
    </div>
    <button class="rg-btn rg-btn-primary" :disabled="action.busy.value">{{ t('common.save') }}</button>
  </form>
  <StatePanel :loading="programs.loading.value" :error="programs.error.value" :empty="!programs.data.value?.data.length" @retry="programs.reload">
    <ul class="rg-list">
      <li v-for="p in programs.data.value?.data" :key="p.id" class="rg-list-item">
        <div>
          <strong>{{ localized(p.name, locale) }}</strong> <span class="rg-chip rg-chip-info">{{ t(`grw.audience.${p.audience}`) }}</span>
          <div class="rg-muted">{{ t(`grw.r.${p.reward.type}`) }}<template v-if="p.reward.rate_pct"> · {{ p.reward.rate_pct }}%</template> · {{ t('grw.stats', { r: p.referrals, q: p.qualified }) }} · {{ p.starts_on }}<template v-if="p.ends_on"> → {{ p.ends_on }}</template></div>
        </div>
        <div class="rg-row">
          <span class="rg-chip" :class="p.status === 'active' ? 'rg-chip-success' : 'rg-chip-warning'">{{ t(`grw.status.${p.status}`) }}</span>
          <button v-if="p.status !== 'active' && p.status !== 'ended'" class="rg-btn rg-btn-secondary" @click="status(p, 'active')">{{ t('grw.activate') }}</button>
          <button v-if="p.status === 'active'" class="rg-btn rg-btn-secondary" @click="status(p, 'paused')">{{ t('grw.pause') }}</button>
          <button v-if="p.status !== 'ended'" class="rg-btn rg-btn-ghost" @click="status(p, 'ended')">{{ t('grw.end') }}</button>
        </div>
      </li>
    </ul>
  </StatePanel>
  <section class="rg-section">
    <div class="rg-toolbar">
      <h2>{{ t('grw.referrals') }}</h2>
      <select v-model="refStatus" class="rg-select" :aria-label="t('dispute.title')" @change="referrals.reload()">
        <option value="">{{ t('adm.all') }}</option><option v-for="s in ['review', 'pending', 'qualified', 'rewarded', 'rejected']" :key="s" :value="s">{{ t(`ref.status.${s}`) }} ({{ referrals.data.value?.counts[s] ?? 0 }})</option>
      </select>
    </div>
    <StatePanel :loading="referrals.loading.value" :error="referrals.error.value" :empty="!referrals.data.value?.data.length" @retry="referrals.reload">
      <table class="rg-table">
        <thead><tr><th>{{ t('grw.referrals') }}</th><th>{{ t('grw.flags') }}</th><th>{{ t('dispute.title') }}</th><th>{{ t('common.date') }}</th><th></th></tr></thead>
        <tbody>
          <tr v-for="r in referrals.data.value?.data" :key="r.id">
            <td :data-label="t('grw.referrals')">{{ r.referrer ?? '—' }} → {{ r.referee }}</td>
            <td :data-label="t('grw.flags')"><span v-for="fl in r.flags ?? []" :key="fl" class="rg-chip rg-chip-danger">{{ t(`grw.flag.${fl}`) }}</span></td>
            <td :data-label="t('dispute.title')">{{ t(`ref.status.${r.status}`) }}<template v-if="r.reward"> · {{ t(`grw.reward.${r.reward.status}`) }}</template></td>
            <td :data-label="t('common.date')">{{ formatDateTime(r.created_at, locale) }}</td>
            <td>
              <div class="rg-row">
                <template v-if="r.status === 'review'"><button class="rg-btn rg-btn-secondary" @click="review(r, true)">{{ t('grw.approve') }}</button><button class="rg-btn rg-btn-ghost" @click="review(r, false)">{{ t('grw.reject') }}</button></template>
                <button v-if="r.reward && r.reward.kind === 'non_cash' && r.reward.status !== 'fulfilled'" class="rg-btn rg-btn-secondary" @click="fulfil(r)">{{ t('grw.fulfil') }}</button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </StatePanel>
  </section>
</template>
