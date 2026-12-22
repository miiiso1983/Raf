<script setup lang="ts">
import { computed, reactive, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { StatePanel, formatDateTime, formatIQD, get, localized, useI18n, useResource, useSession } from '@rafgo/web-core'
import { pages, type ShelfReport, type Visit } from './shelf'

/** Shelf condition per store and product (ADR-073). Filters live in the address, so a store page can come back to them. */
const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const route = useRoute()
const router = useRouter()
const KEYS = ['from', 'to', 'governorate', 'branch_id', 'campaign_id', 'product_id'] as const
const day = (n: number) => new Date(Date.now() - n * 86_400_000 + 3 * 3_600_000).toISOString().slice(0, 10)   // Baghdad date
const q = (k: string) => (typeof route.query[k] === 'string' ? (route.query[k] as string) : '')
const f = reactive(Object.fromEntries(KEYS.map((k) => [k, q(k) || (k === 'from' ? day(29) : k === 'to' ? day(0) : '')])) as Record<(typeof KEYS)[number], string>)
const query = (page = 1) => Object.fromEntries([...KEYS.map((k) => [k, f[k]] as const), ['page', page > 1 ? String(page) : ''] as const].filter(([, v]) => v))

const base = computed(() => `/organizations/${props.org}`)
const report = useResource(() => get<ShelfReport>(`${base.value}/reports/shelf?${new URLSearchParams({ ...query(), page: q('page') || '1' })}`))
const govs = useResource(() => get<{ data: { code: string; name: Record<string, string> }[] }>('/meta/governorates'))
const branches = useResource(() => get<{ data: { id: string; name: Record<string, string> }[] }>(`${base.value}/branches`))
const campaigns = useResource(() => get<{ data: { id: string; name: string }[] }>(`${base.value}/campaigns`))
const products = useResource(() => get<{ data: { id: string; name: string }[] }>(`${base.value}/products`))
const r = computed(() => report.data.value)
const storesLast = computed(() => (r.value ? pages(r.value.stores.meta) : 1))

async function apply(page = 1) {
  await router.replace({ query: query(page) })
}
watch(() => route.query, () => route.name === 'shelf' && report.reload())

const names = (v: Visit, problem: 'missing' | 'mispriced') =>
  v.checks.filter((c) => (problem === 'missing' ? c.on_shelf === false : c.price_status === 'high' || c.price_status === 'low')).map((c) => c.product?.name ?? t('shelf.whole')).join('، ')
const pct = (v: number | null) => (v === null ? '—' : `${v}%`)
const range = (a: number | null, b: number | null) => (a === null || b === null ? '—' : a === b ? formatIQD(a, locale.value) : `${formatIQD(a, locale.value)} – ${formatIQD(b, locale.value)}`)
</script>

<template>
  <div class="rg-toolbar">
    <div><h1>{{ t('shelf.title') }}</h1><p class="rg-muted intro">{{ t('shelf.intro') }}</p></div>
    <a v-if="r?.export && r.summary.visits" class="rg-btn rg-btn-secondary" :href="r.export" data-testid="shelf-export">{{ t('rpt.export_excel') }}</a>
  </div>
  <form class="rg-card rg-row" @submit.prevent="apply()">
    <div class="rg-field"><label for="sfrom">{{ t('rpt.from') }}</label><input id="sfrom" v-model="f.from" type="date" class="rg-input" /></div>
    <div class="rg-field"><label for="sto">{{ t('rpt.to') }}</label><input id="sto" v-model="f.to" type="date" class="rg-input" /></div>
    <div class="rg-field"><label for="sprod">{{ t('shelf.product') }}</label><select id="sprod" v-model="f.product_id" class="rg-select"><option value="">{{ t('rpt.all') }}</option><option v-for="p in products.data.value?.data ?? []" :key="p.id" :value="p.id">{{ p.name }}</option></select></div>
    <div class="rg-field"><label for="sgov">{{ t('rpt.dim.governorate') }}</label><select id="sgov" v-model="f.governorate" class="rg-select"><option value="">{{ t('rpt.all') }}</option><option v-for="g in govs.data.value?.data ?? []" :key="g.code" :value="g.code">{{ localized(g.name, locale) }}</option></select></div>
    <div class="rg-field"><label for="sbr">{{ t('rpt.dim.branch') }}</label><select id="sbr" v-model="f.branch_id" class="rg-select"><option value="">{{ t('rpt.all') }}</option><option v-for="b in branches.data.value?.data ?? []" :key="b.id" :value="b.id">{{ localized(b.name, locale) }}</option></select></div>
    <div v-if="campaigns.data.value?.data.length" class="rg-field"><label for="scmp">{{ t('rpt.dim.campaign') }}</label><select id="scmp" v-model="f.campaign_id" class="rg-select"><option value="">{{ t('rpt.all') }}</option><option v-for="c in campaigns.data.value.data" :key="c.id" :value="c.id">{{ c.name }}</option></select></div>
    <button class="rg-btn rg-btn-primary" type="submit" data-testid="shelf-apply">{{ t('rpt.apply') }}</button>
  </form>

  <StatePanel :loading="report.loading.value && !r" :error="report.error.value" @retry="report.reload">
    <template v-if="r">
      <p v-if="r.summary.awaiting_review" class="rg-banner rg-banner-warning rg-section" role="status">
        {{ t('shelf.awaiting', { n: r.summary.awaiting_review }) }}
        <RouterLink v-if="can('tasks.view')" :to="{ name: 'tasks', params: { org } }">{{ t('shelf.go_review') }}</RouterLink>
      </p>
      <div v-if="!r.summary.visits" class="rg-card rg-section">
        <h2>{{ t('shelf.empty') }}</h2>
        <p class="rg-muted">{{ t('shelf.how') }}</p>
        <RouterLink v-if="can('tasks.create_draft')" class="rg-btn rg-btn-primary" :to="{ name: 'task-new', params: { org } }">{{ t('task.new') }}</RouterLink>
      </div>
      <template v-else>
        <div class="rg-grid rg-section">
          <div class="rg-card"><div class="rg-muted">{{ t('shelf.availability') }}</div><div class="rg-kpi rg-num" data-testid="shelf-availability">{{ pct(r.summary.availability) }}</div><div class="rg-muted">{{ t('shelf.availability_sub', { n: r.summary.out_of_stock, total: r.summary.stock_checks }) }}</div></div>
          <div class="rg-card"><div class="rg-muted">{{ t('shelf.price') }}</div><div class="rg-kpi rg-num" data-testid="shelf-price">{{ pct(r.summary.price_compliance) }}</div><div class="rg-muted">{{ r.summary.price_checks ? t('shelf.price_sub', { n: r.summary.price_mismatches, total: r.summary.price_checks }) : t('shelf.price_none') }}</div></div>
          <div class="rg-card"><div class="rg-muted">{{ t('shelf.stores') }}</div><div class="rg-kpi rg-num">{{ r.summary.stores }}</div><div class="rg-muted">{{ t('shelf.stores_sub', { n: r.summary.visits }) }}</div></div>
        </div>

        <section class="rg-section">
          <h2>{{ t('shelf.stores') }}</h2>
          <table class="rg-table" data-testid="shelf-stores">
            <thead><tr><th>{{ t('shelf.store') }}</th><th>{{ t('shelf.on_shelf') }}</th><th>{{ t('shelf.price') }}</th><th>{{ t('shelf.last_problems') }}</th><th>{{ t('shelf.last_visit') }}</th></tr></thead>
            <tbody>
              <tr v-for="s in r.stores.data" :key="s.key">
                <td :data-label="t('shelf.store')"><div><RouterLink :to="{ name: 'shelf-store', params: { org, store: s.key }, query: query() }"><b>{{ s.name }}</b></RouterLink><div class="rg-muted">{{ s.governorate }}</div></div></td>
                <td :data-label="t('shelf.on_shelf')" class="rg-num">{{ pct(s.availability) }}</td>
                <td :data-label="t('shelf.price')" class="rg-num">{{ pct(s.price_compliance) }}</td>
                <td :data-label="t('shelf.last_problems')">
                  <div class="problems">
                    <span v-if="names(s.last_visit, 'missing')" class="bad">{{ t('shelf.missing', { names: names(s.last_visit, 'missing') }) }}</span>
                    <span v-if="names(s.last_visit, 'mispriced')" class="warn">{{ t('shelf.mispriced', { names: names(s.last_visit, 'mispriced') }) }}</span>
                    <span v-if="!names(s.last_visit, 'missing') && !names(s.last_visit, 'mispriced')" class="rg-muted">{{ t('shelf.no_problems') }}</span>
                  </div>
                </td>
                <td :data-label="t('shelf.last_visit')">{{ formatDateTime(s.last_visit.checked_at, locale) }}</td>
              </tr>
            </tbody>
          </table>
          <nav v-if="storesLast > 1" class="rg-row pager">
            <button class="rg-btn rg-btn-secondary" type="button" :disabled="r.stores.meta.page <= 1" @click="apply(r.stores.meta.page - 1)">{{ t('shelf.prev') }}</button>
            <span class="rg-muted">{{ t('shelf.page', { n: r.stores.meta.page, total: storesLast }) }}</span>
            <button class="rg-btn rg-btn-secondary" type="button" :disabled="r.stores.meta.page >= storesLast" @click="apply(r.stores.meta.page + 1)">{{ t('shelf.next') }}</button>
          </nav>
        </section>

        <section v-if="r.products.data.length" class="rg-section">
          <h2>{{ t('shelf.products') }}</h2>
          <p class="rg-muted">{{ r.summary.price_tolerance_pct ? t('shelf.tolerance', { n: r.summary.price_tolerance_pct }) : t('shelf.tolerance_exact') }}</p>
          <table class="rg-table" data-testid="shelf-products">
            <thead><tr><th>{{ t('shelf.product') }}</th><th>{{ t('shelf.on_shelf') }}</th><th>{{ t('shelf.reference') }}</th><th>{{ t('shelf.found') }}</th><th>{{ t('shelf.price') }}</th></tr></thead>
            <tbody>
              <tr v-for="p in r.products.data" :key="p.id">
                <td :data-label="t('shelf.product')"><div>{{ p.name }}<div class="rg-muted"><bdi>{{ p.sku }}</bdi></div></div></td>
                <td :data-label="t('shelf.on_shelf')" class="rg-num">{{ pct(p.availability) }}</td>
                <td :data-label="t('shelf.reference')" class="rg-num">{{ p.reference_price_iqd === null ? '—' : formatIQD(p.reference_price_iqd, locale) }}</td>
                <td :data-label="t('shelf.found')" class="rg-num">{{ range(p.min_price_iqd, p.max_price_iqd) }}</td>
                <td :data-label="t('shelf.price')" class="rg-num">{{ pct(p.price_compliance) }}</td>
              </tr>
            </tbody>
          </table>
          <p v-if="r.products.total > r.products.data.length" class="rg-muted">{{ t('shelf.products_more', { n: r.products.data.length, total: r.products.total }) }}</p>
        </section>
      </template>
    </template>
  </StatePanel>
</template>

<style scoped>
.intro { margin: 4px 0 0; }
.problems { display: flex; flex-direction: column; gap: 2px; }
.bad { color: var(--rg-danger); }
.warn { color: var(--rg-warning); }
.pager { margin-block-start: var(--rg-space-3); }
</style>
