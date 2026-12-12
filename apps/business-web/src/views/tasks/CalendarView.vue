<script setup lang="ts">
import { computed, ref } from 'vue'
import { StatePanel, StatusChip, WEEK, addMonths, baghdadDay, daysTouched, get, localized, monthDays, useI18n, useResource } from '@rafgo/web-core'

interface Booking {
  id: string; status: string; execution_status: string | null; starts_at: string; ends_at: string
  task: { id: string; title: string; address: string | null; place: Record<string, string> | null }
  worker: { id: string; name: string }
}

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const today = baghdadDay(Date.now())
const month = ref(today.slice(0, 7))
const selected = ref(today)
const days = computed(() => monthDays(month.value))
const res = useResource(() => get<{ data: Booking[]; meta: { truncated: boolean } }>(`/organizations/${props.org}/calendar/bookings?from=${days.value[0]}&to=${days.value[days.value.length - 1]}`))

/** A night shift is shown on both days it touches. */
const byDay = computed(() => {
  const map: Record<string, Booking[]> = {}
  for (const b of res.data.value?.data ?? []) for (const d of daysTouched(b.starts_at, b.ends_at)) (map[d] ??= []).push(b)
  return map
})
const chosen = computed(() => byDay.value[selected.value] ?? [])
const tag = computed(() => (locale.value === 'ar' ? 'ar-IQ-u-nu-latn' : 'en-GB'))
const fmt = (day: string, o: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(tag.value, { ...o, timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`))
const hm = (iso: string) => new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Baghdad' }).format(new Date(iso))
const place = (b: Booking) => (b.task.place ? localized(b.task.place, locale.value) : b.task.address)

async function show(m: string) {
  month.value = m
  selected.value = m === today.slice(0, 7) ? today : `${m}-01`
  await res.reload()
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.calendar') }}</h1>
    <div class="rg-row">
      <button class="rg-btn rg-btn-secondary" @click="show(addMonths(month, -1))">{{ t('cal.prev') }}</button>
      <strong aria-live="polite" data-testid="cal-month">{{ fmt(`${month}-01`, { month: 'long', year: 'numeric' }) }}</strong>
      <button class="rg-btn rg-btn-secondary" @click="show(addMonths(month, 1))">{{ t('cal.next') }}</button>
      <button v-if="month !== today.slice(0, 7)" class="rg-btn rg-btn-ghost" @click="show(today.slice(0, 7))">{{ t('cal.today') }}</button>
    </div>
  </div>
  <p class="rg-muted">{{ t('cal.hint') }}</p>
  <StatePanel :loading="res.loading.value && !res.data.value" :error="res.error.value" :empty="false" @retry="res.reload">
    <p v-if="res.data.value?.meta.truncated" class="rg-banner rg-banner-warning" role="status">{{ t('cal.truncated') }}</p>
    <div class="rg-cal" :aria-busy="res.loading.value">
      <div v-for="d in WEEK" :key="d" class="rg-cal-head">{{ t(`weekday.${d}`) }}</div>
      <button
        v-for="d in days" :key="d" type="button" :class="['rg-cal-day', { out: !d.startsWith(month), today: d === today, selected: d === selected }]"
        :aria-pressed="d === selected" :aria-label="`${fmt(d, { weekday: 'long', day: 'numeric', month: 'long' })}، ${t('cal.count', { n: byDay[d]?.length ?? 0 })}`" :data-testid="`cal-${d}`" @click="selected = d"
      >
        <span class="rg-cal-date">{{ Number(d.slice(8)) }}</span>
        <span v-if="byDay[d]" class="rg-cal-n">{{ byDay[d].length }}</span>
        <span v-for="b in (byDay[d] ?? []).slice(0, 3)" :key="b.id" class="rg-cal-item"><bdi dir="ltr">{{ baghdadDay(b.starts_at) === d ? hm(b.starts_at) : `– ${hm(b.ends_at)}` }}</bdi> {{ b.worker.name }}</span>
        <span v-if="(byDay[d]?.length ?? 0) > 3" class="rg-cal-more"><bdi dir="ltr">+{{ byDay[d].length - 3 }}</bdi></span>
      </button>
    </div>
    <section class="rg-section">
      <h2>{{ fmt(selected, { weekday: 'long', day: 'numeric', month: 'long' }) }}</h2>
      <p v-if="!chosen.length" class="rg-muted">{{ t('cal.none') }}</p>
      <table v-else class="rg-table" data-testid="cal-list">
        <thead><tr><th>{{ t('cal.time') }}</th><th>{{ t('cal.worker') }}</th><th>{{ t('cal.task') }}</th><th>{{ t('cal.place') }}</th><th>{{ t('common.status') }}</th></tr></thead>
        <tbody>
          <tr v-for="b in chosen" :key="b.id">
            <td :data-label="t('cal.time')" class="rg-num"><bdi dir="ltr">{{ hm(b.starts_at) }} – {{ hm(b.ends_at) }}</bdi></td>
            <td :data-label="t('cal.worker')">{{ b.worker.name }}</td>
            <td :data-label="t('cal.task')"><RouterLink :to="{ name: 'task', params: { org, task: b.task.id } }">{{ b.task.title }}</RouterLink></td>
            <td :data-label="t('cal.place')">{{ place(b) ?? '—' }}</td>
            <td :data-label="t('common.status')"><StatusChip :status="b.execution_status ?? b.status" /></td>
          </tr>
        </tbody>
      </table>
    </section>
  </StatePanel>
</template>
