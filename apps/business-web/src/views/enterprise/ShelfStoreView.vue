<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { StatePanel, formatDateTime, formatIQD, get, useI18n, useResource } from '@rafgo/web-core'
import { pages, priceChip, type StoreReport } from './shelf'

/** One store: each visit with its before and after photos side by side and what was found for every product. */
const props = defineProps<{ org: string; store: string }>()
const { t, locale } = useI18n()
const route = useRoute()
const page = ref(1)
const filters = computed(() => Object.fromEntries(Object.entries(route.query).filter(([k, v]) => k !== 'page' && typeof v === 'string')) as Record<string, string>)
const res = useResource(() => get<StoreReport>(`/organizations/${props.org}/reports/shelf/stores/${encodeURIComponent(props.store)}?${new URLSearchParams({ ...filters.value, page: String(page.value) })}`))
watch(page, () => res.reload())
const d = computed(() => res.data.value)
const last = computed(() => (d.value ? pages(d.value.meta) : 1))
const print = () => window.print()
</script>

<template>
  <StatePanel :loading="res.loading.value && !d" :error="res.error.value" @retry="res.reload">
    <template v-if="d">
      <p class="no-print"><RouterLink :to="{ name: 'shelf', params: { org }, query: route.query }">← {{ t('shelf.title') }}</RouterLink></p>
      <div class="rg-toolbar">
        <div><h1>{{ d.store.name }}</h1><p class="rg-muted sub">{{ [d.store.governorate, d.store.address !== d.store.name ? d.store.address : null].filter(Boolean).join(' · ') }}</p></div>
        <button class="rg-btn rg-btn-secondary no-print" type="button" @click="print">{{ t('shelf.print') }}</button>
      </div>
      <div class="rg-grid">
        <div class="rg-card"><div class="rg-muted">{{ t('shelf.availability') }}</div><div class="rg-kpi rg-num">{{ d.summary.availability === null ? '—' : `${d.summary.availability}%` }}</div><div class="rg-muted">{{ t('shelf.availability_sub', { n: d.summary.out_of_stock, total: d.summary.stock_checks }) }}</div></div>
        <div class="rg-card"><div class="rg-muted">{{ t('shelf.price') }}</div><div class="rg-kpi rg-num">{{ d.summary.price_compliance === null ? '—' : `${d.summary.price_compliance}%` }}</div><div class="rg-muted">{{ d.summary.price_checks ? t('shelf.price_sub', { n: d.summary.price_mismatches, total: d.summary.price_checks }) : t('shelf.price_none') }}</div></div>
      </div>

      <article v-for="v in d.visits" :key="v.assignment_id" class="rg-card rg-section visit" data-testid="shelf-visit">
        <div class="rg-toolbar">
          <div><h2>{{ formatDateTime(v.checked_at, locale) }}</h2><span class="rg-muted">{{ v.task_title }}</span></div>
          <RouterLink v-if="v.photos" class="no-print" :to="{ name: 'work', params: { org, task: v.task_id, assignment: v.assignment_id } }">{{ t('shelf.open_work') }}</RouterLink>
        </div>
        <div v-if="v.photos" class="pair">
          <figure v-for="side in (['before', 'after'] as const)" :key="side">
            <figcaption>{{ t(`shelf.${side}`) }}</figcaption>
            <div v-if="v.photos[side].length" class="shots" :class="{ many: v.photos[side].length > 1 }">
              <a v-for="p in v.photos[side]" :key="p.id" :href="p.url" target="_blank" rel="noopener"><img :src="p.url" :alt="`${t(`shelf.${side}`)} — ${d.store.name}`" /></a>
            </div>
            <p v-else class="rg-muted">{{ t('shelf.no_photo') }}</p>
          </figure>
        </div>
        <table class="rg-table">
          <thead><tr><th>{{ t('shelf.product') }}</th><th>{{ t('shelf.on_shelf') }}</th><th>{{ t('shelf.price_found') }}</th><th>{{ t('shelf.reference') }}</th></tr></thead>
          <tbody>
            <tr v-for="(c, i) in v.checks" :key="i">
              <td :data-label="t('shelf.product')">{{ c.product?.name ?? t('shelf.whole') }}</td>
              <td :data-label="t('shelf.on_shelf')">
                <span class="rg-row">
                  <span v-if="c.on_shelf !== null" :class="['rg-chip', c.on_shelf ? 'rg-chip-success' : 'rg-chip-danger']">{{ t(c.on_shelf ? 'shelf.yes' : 'shelf.no') }}<template v-if="c.on_shelf && c.stock_level"> · {{ t(`shelf.level.${c.stock_level}`) }}</template></span>
                  <span v-if="c.planogram_match !== null" :class="['rg-chip', c.planogram_match ? 'rg-chip-success' : 'rg-chip-warning']">{{ t(c.planogram_match ? 'shelf.planogram.yes' : 'shelf.planogram.no') }}</span>
                  <template v-if="c.on_shelf === null && c.planogram_match === null">—</template>
                </span>
              </td>
              <td :data-label="t('shelf.price_found')"><span v-if="c.price_iqd !== null" class="rg-row"><span class="rg-num">{{ formatIQD(c.price_iqd, locale) }}</span><span :class="['rg-chip', priceChip(c.price_status)]">{{ t(`shelf.price.${c.price_status}`) }}</span></span><template v-else>—</template></td>
              <td :data-label="t('shelf.reference')" class="rg-num">{{ c.reference_price_iqd === null ? '—' : formatIQD(c.reference_price_iqd, locale) }}</td>
            </tr>
          </tbody>
        </table>
      </article>
      <nav v-if="last > 1" class="rg-row no-print">
        <button class="rg-btn rg-btn-secondary" type="button" :disabled="page <= 1" @click="page--">{{ t('shelf.prev') }}</button>
        <span class="rg-muted">{{ t('shelf.page', { n: page, total: last }) }}</span>
        <button class="rg-btn rg-btn-secondary" type="button" :disabled="page >= last" @click="page++">{{ t('shelf.next') }}</button>
      </nav>
    </template>
  </StatePanel>
</template>

<style scoped>
.sub { margin: 4px 0 0; }
.visit h2 { margin: 0; }
.pair { display: grid; grid-template-columns: 1fr 1fr; gap: var(--rg-space-4); margin-block-end: var(--rg-space-4); }
figure { margin: 0; min-width: 0; }
figcaption { font-weight: 700; margin-block-end: var(--rg-space-2); }
.shots { display: grid; gap: var(--rg-space-2); }
.shots.many { grid-template-columns: 1fr 1fr; }
.shots img { display: block; width: 100%; aspect-ratio: 4 / 3; object-fit: cover; border-radius: var(--rg-radius-md); border: 1px solid var(--rg-border); }
@media print {
  .no-print { display: none; }
  .visit { break-inside: avoid; }
}
</style>
