<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { StatePanel, get, patch, useAction, useI18n, useResource } from '@rafgo/web-core'
import { META, SECTIONS, type Meta } from '../settings-catalog'

interface Setting { key: string; value: unknown; type: string; status: 'approved' | 'proposed'; category: string; financial: boolean; version: number }
const { t, locale } = useI18n()
const list = useResource(() => get<{ data: Setting[] }>('/admin/settings'))
const filter = ref('')
const section = ref('')
const editing = ref<Setting | null>(null)
const form = reactive({ value: '', reason: '', approve: false })
const jsonError = ref(false)
const action = useAction()

const meta = (s: Setting): Meta => META[s.key] ?? {}
/** Catalog text when present; otherwise the server key, so nothing is ever blank. */
const tx = (key: string, fallback = '') => { const v = t(key); return v === key ? fallback : v }
const label = (s: Setting) => tx(`${s.key}.l`, s.key)
const help = (s: Setting) => tx(`${s.key}.h`)
const nf = computed(() => new Intl.NumberFormat(locale.value === 'en' ? 'en' : 'ar-IQ-u-nu-latn'))
const num = (n: number) => nf.value.format(n)

const groups = computed(() => {
  const q = filter.value.trim().toLowerCase()
  const rows = (list.data.value?.data ?? []).filter((s) =>
    (!section.value || s.category === section.value)
    && (!q || s.key.toLowerCase().includes(q) || label(s).toLowerCase().includes(q) || help(s).toLowerCase().includes(q)))
  const order = (c: string) => { const i = (SECTIONS as readonly string[]).indexOf(c); return i < 0 ? 999 : i }
  const by = new Map<string, Setting[]>()
  for (const s of rows) by.set(s.category, [...(by.get(s.category) ?? []), s])
  return [...by.entries()].sort((a, b) => order(a[0]) - order(b[0])).map(([cat, items]) => ({ cat, items }))
})
const categories = computed(() => [...new Set((list.data.value?.data ?? []).map((s) => s.category))]
  .sort((a, b) => (SECTIONS as readonly string[]).indexOf(a) - (SECTIONS as readonly string[]).indexOf(b)))
const catTitle = (c: string) => tx(`cat.${c}`, c)

/** Readable value: number with its unit, yes/no, a named choice, or a short summary of a composite setting. */
function pretty(s: Setting): string {
  const m = meta(s)
  const v = s.value
  if (s.type === 'bool') return v ? t('set.yes') : t('set.no')
  if (m.options) return tx(`opt.${String(v)}`, String(v))
  if (m.unit === 'weekday') return tx(`wd.${v}`, String(v))
  if (m.unit === 'share') return `${num(Math.round(Number(v) * 100))}%`
  if (m.unit === 'pct') return `${num(Number(v))}%`
  if (m.unit === 'factor') return `×${num(Number(v))} ${t('unit.factor')}`
  if (m.unit) return `${num(Number(v))} ${t(`unit.${m.unit}`)}`
  if (s.type === 'json') return summary(s.key, v)
  return String(v)
}
function summary(key: string, v: unknown): string {
  try {
    if (key === 'matching.waves') {
      return (v as [number, number | null][]).map(([min, m], i) => m === null
        ? t('sum.wave_all', { min }) : t(i === 0 && min === 0 ? 'sum.wave_first' : 'sum.wave', { min, km: num(m / 1000) })).join(' · ')
    }
    if (key === 'matching.weights') {
      return Object.entries(v as Record<string, number>).map(([k, w]) => `${tx(`sum.w.${k}`, k)} ${Math.round(w * 100)}%`).join('، ')
    }
    if (key === 'cancellation.policy') {
      const p = v as { worker: { min_notice_h: number; reliability: string }[]; requester: { min_notice_h: number; compensation_pct: number }[] }
      return [...p.worker.map((r) => t('sum.worker_cancel', { h: r.min_notice_h, effect: t(`sum.eff.${r.reliability}`) })),
        ...p.requester.map((r) => t('sum.req_cancel', { h: r.min_notice_h, pct: r.compensation_pct }))].join(' · ')
    }
    if (key === 'academy.levels') {
      return Object.entries(v as Record<string, { tasks: number; reliability?: number; pro_courses?: number; orientation?: boolean }>).map(([lv, c]) =>
        t('sum.level', { name: tx(`sum.lv.${lv}`, lv), tasks: c.tasks })
        + (c.reliability ? t('sum.lv.rel', { r: c.reliability }) : '') + (c.pro_courses ? t('sum.lv.pro', { n: c.pro_courses }) : '')
        + (c.orientation ? t('sum.lv.orient') : '')).join(' · ')
    }
    if (key === 'billing.legal_entity') {
      const e = v as { name: Record<string, string>; registration: string; address: string }
      return `${e.name[locale.value] ?? e.name.ar} · ${e.registration} · ${e.address}`
    }
  } catch { /* fall through to raw */ }
  return JSON.stringify(v)
}

/** Edit box value: percents for shares, plain numbers otherwise, pretty JSON for composite settings. */
function toForm(s: Setting): string {
  if (meta(s).unit === 'share') return String(Math.round(Number(s.value) * 100))
  if (s.type === 'json') return JSON.stringify(s.value, null, 2)
  return String(s.value)
}
function edit(s: Setting) {
  editing.value = s
  Object.assign(form, { value: toForm(s), reason: '', approve: false })
  jsonError.value = false
  action.error.value = null
}
/** Back to the declared type; decimals stay strings (exact math server-side). */
function parse(s: Setting): unknown {
  const m = meta(s)
  if (s.type === 'int') return Number.parseInt(form.value, 10)
  if (s.type === 'bool') return form.value === 'true'
  if (s.type === 'json') return JSON.parse(form.value)
  if (m.unit === 'share') return (Number(form.value) / 100).toFixed(2)
  if (m.unit === 'pct') return Number(form.value).toFixed(4)
  return form.value
}
async function save() {
  const s = editing.value!
  let value: unknown
  try { value = parse(s) } catch { jsonError.value = true; return }
  const r = await action.run(
    () => patch<{ version: number }>(`/admin/settings/${encodeURIComponent(s.key)}`, { value, reason: form.reason, status: form.approve ? 'approved' : null }),
    (r) => t('settings.saved', { version: r.version }),
  )
  if (r) {
    editing.value = null
    list.reload()
  }
}
const unitOf = (s: Setting) => { const u = meta(s).unit; return u && u !== 'weekday' ? t(`unit.${u}`) : '' }
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('settings.title') }}</h1>
    <div class="rg-row">
      <select v-model="section" class="rg-select" :aria-label="t('set.cats_all')">
        <option value="">{{ t('set.cats_all') }}</option>
        <option v-for="c in categories" :key="c" :value="c">{{ catTitle(c) }}</option>
      </select>
      <input v-model="filter" class="rg-input" type="search" :placeholder="t('set.search')" :aria-label="t('set.search')" />
    </div>
  </div>
  <p class="rg-muted set-intro">{{ t('set.intro') }}</p>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>

  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!groups.length" @retry="list.reload">
    <section v-for="g in groups" :key="g.cat" class="rg-card set-section" :aria-labelledby="`cat-${g.cat}`">
      <header class="set-head">
        <h2 :id="`cat-${g.cat}`">{{ catTitle(g.cat) }}</h2>
        <span class="rg-muted">{{ tx(`cat.${g.cat}.d`) }}</span>
      </header>
      <ul class="set-list">
        <li v-for="s in g.items" :key="s.key" class="set-item">
          <div class="set-text">
            <div class="set-name">
              <strong>{{ label(s) }}</strong>
              <span v-if="s.financial" class="rg-chip rg-chip-warning">{{ t('settings.financial') }}</span>
              <span :class="['rg-chip', s.status === 'approved' ? 'rg-chip-success' : 'rg-chip-info']">{{ t(`settings.${s.status}`) }}</span>
            </div>
            <p v-if="help(s)" class="set-help">{{ help(s) }}</p>
            <small class="rg-muted" dir="ltr">{{ s.key }}</small>
          </div>
          <div class="set-value">
            <span class="set-current">{{ pretty(s) }}</span>
            <span v-if="meta(s).locked" class="rg-muted set-locked">{{ t('set.locked') }}</span>
            <button v-else class="rg-btn rg-btn-secondary" @click="edit(s)">{{ t('set.change') }}</button>
          </div>
        </li>
      </ul>
    </section>
  </StatePanel>

  <dialog :open="!!editing" class="rg-dialog set-dialog" aria-labelledby="set-title" style="position: fixed; inset-block-start: 10vh">
    <form v-if="editing" @submit.prevent="save">
      <h2 id="set-title">{{ label(editing) }}</h2>
      <p v-if="help(editing)">{{ help(editing) }}</p>
      <p class="rg-muted">{{ t('set.current') }}: <strong>{{ pretty(editing) }}</strong></p>
      <div class="rg-field">
        <label for="sv">{{ t('settings.value') }}</label>
        <select v-if="editing.type === 'bool'" id="sv" v-model="form.value" class="rg-select">
          <option value="true">{{ t('set.yes') }}</option><option value="false">{{ t('set.no') }}</option>
        </select>
        <select v-else-if="meta(editing).options" id="sv" v-model="form.value" class="rg-select">
          <option v-for="o in meta(editing).options" :key="o" :value="o">{{ tx(`opt.${o}`, o) }}</option>
        </select>
        <select v-else-if="meta(editing).unit === 'weekday'" id="sv" v-model="form.value" class="rg-select">
          <option v-for="d in 7" :key="d" :value="String(d)">{{ t(`wd.${d}`) }}</option>
        </select>
        <template v-else-if="editing.type === 'json'">
          <p class="rg-muted">{{ t('set.advanced') }}</p>
          <textarea id="sv" v-model="form.value" class="rg-textarea set-json" dir="ltr" rows="10" required />
          <p v-if="jsonError" class="rg-error" role="alert">{{ t('set.bad_json') }}</p>
        </template>
        <div v-else class="rg-row set-num">
          <input id="sv" v-model="form.value" class="rg-input rg-num" dir="ltr" :inputmode="editing.type === 'int' ? 'numeric' : 'decimal'" required />
          <span>{{ unitOf(editing) }}</span>
        </div>
      </div>
      <div class="rg-field">
        <label for="sr">{{ t('common.reason') }}</label>
        <textarea id="sr" v-model="form.reason" class="rg-textarea" required minlength="5" maxlength="500" :placeholder="t('set.reason_ph')" />
        <small class="rg-muted">{{ t('settings.reason_hint') }}</small>
      </div>
      <label v-if="editing.status === 'proposed'" class="rg-row"><input v-model="form.approve" type="checkbox" /> {{ t('settings.approve') }}</label>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <div class="rg-row">
        <button class="rg-btn rg-btn-primary" :disabled="action.busy.value">{{ t('common.save') }}</button>
        <button class="rg-btn rg-btn-secondary" type="button" @click="editing = null">{{ t('common.cancel') }}</button>
      </div>
    </form>
  </dialog>
</template>

<style scoped>
.set-intro { max-inline-size: 72ch; margin-block: 0 1rem; }
.set-section { margin-block-end: 1rem; padding: 0; overflow: hidden; }
.set-head { display: flex; flex-direction: column; gap: .25rem; padding: 1rem 1.25rem; border-block-end: 1px solid var(--rg-border); }
.set-head h2 { margin: 0; font-size: 1.1rem; }
.set-list { list-style: none; margin: 0; padding: 0; }
.set-item { display: flex; gap: 1rem; justify-content: space-between; align-items: center; padding: .9rem 1.25rem; border-block-end: 1px solid var(--rg-border); }
.set-item:last-child { border-block-end: 0; }
.set-text { flex: 1; min-inline-size: 0; }
.set-name { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
.set-help { margin: .25rem 0; color: var(--rg-text-muted); line-height: 1.6; }
.set-value { display: flex; flex-direction: column; align-items: flex-end; gap: .4rem; min-inline-size: 12rem; text-align: end; }
.set-current { font-weight: 700; color: var(--rg-text); }
.set-locked { font-size: .85rem; max-inline-size: 16rem; }
.set-dialog { max-inline-size: 36rem; inline-size: calc(100% - 2rem); }
.set-json { font-family: ui-monospace, monospace; font-size: .85rem; }
.set-num .rg-input { max-inline-size: 10rem; }
@media (max-width: 720px) {
  .set-item { flex-direction: column; align-items: stretch; }
  .set-value { align-items: flex-start; text-align: start; min-inline-size: 0; }
}
</style>
