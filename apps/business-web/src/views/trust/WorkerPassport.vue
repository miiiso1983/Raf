<script setup lang="ts">
import { computed } from 'vue'
import { StatePanel, get, localized, useI18n, useResource } from '@rafgo/web-core'
import type { Passport } from './types'

/** What a company may see of a worker it worked with (REQ-ACA-004): no phone, no exact location, companies only if they opted in. */
const props = defineProps<{ org: string; worker: string }>()
const { t, locale } = useI18n()
const res = useResource(() => get<Passport>(`/organizations/${props.org}/workers/${props.worker}/passport`))
const p = computed(() => res.data.value)
</script>

<template>
  <StatePanel :loading="res.loading.value && !p" :error="res.error.value" :empty="false" @retry="res.reload">
    <template v-if="p">
      <div class="rg-toolbar">
        <div class="rg-passport-head">
          <span class="rg-avatar" aria-hidden="true">{{ p.worker.name.charAt(0) }}</span>
          <div>
            <h1>{{ p.worker.name }} <span v-if="p.worker.verified" class="rg-chip rg-chip-success">✓ {{ t('status.verified') }}</span></h1>
            <p class="rg-muted" style="margin: 0">{{ p.worker.governorate ? localized(p.worker.governorate, locale) : '' }} · {{ t('passport.experience', { n: p.worker.experience_years }) }} · {{ t('passport.member_since', { d: p.worker.member_since }) }}</p>
          </div>
        </div>
        <span class="rg-chip rg-chip-info">{{ t('passport.level') }}: {{ t(`level.${p.level}`) }}</span>
      </div>
      <div class="rg-grid">
        <div class="rg-card rg-stat"><span class="rg-muted">{{ t('passport.completed') }}</span><b class="rg-kpi">{{ p.completed_tasks }}</b></div>
        <div class="rg-card rg-stat"><span class="rg-muted">{{ t('passport.hours') }}</span><b class="rg-kpi">{{ p.hours_worked }}</b></div>
        <div class="rg-card rg-stat"><span class="rg-muted">{{ t('passport.rating') }}</span><b class="rg-kpi">{{ p.rating.average ?? '—' }}</b><span class="rg-muted">{{ t('rating.count', { n: p.rating.count }) }}</span></div>
        <div class="rg-card rg-stat"><span class="rg-muted">{{ t('passport.reliability') }}</span><b class="rg-kpi">{{ p.reliability.score ?? '—' }}</b></div>
      </div>
      <div class="rg-grid rg-section">
        <section class="rg-card">
          <h2>{{ t('passport.rating') }}</h2>
          <dl class="rg-dl"><template v-for="(v, k) in p.rating.criteria" :key="k"><dt>{{ t(`rating.c.${k}`) }}</dt><dd class="rg-num">{{ v ?? '—' }}</dd></template></dl>
        </section>
        <section class="rg-card">
          <h2>{{ t('passport.skills') }}</h2>
          <div class="rg-row"><span v-for="s in p.skills" :key="s.key" class="rg-chip" :class="s.verified ? 'rg-chip-success' : 'rg-chip-info'">{{ localized(s.name, locale) }}</span></div>
          <h2 style="margin-block-start: 16px">{{ t('passport.certificates') }}</h2>
          <ul class="rg-list"><li v-for="c in p.certificates" :key="c.code" class="rg-list-item"><span>{{ localized(c.course, locale) }} · <span class="rg-num">{{ c.score }}%</span></span><span class="rg-muted rg-num" dir="ltr">{{ c.code }}</span></li></ul>
          <p v-if="!p.certificates.length" class="rg-muted">—</p>
        </section>
        <section class="rg-card">
          <h2>{{ t('passport.recent') }}</h2>
          <ul class="rg-list"><li v-for="(r, i) in p.recent_work" :key="i" class="rg-list-item"><span>{{ localized(r.service, locale) }} · {{ r.company ?? t('passport.hidden_company') }}</span><span class="rg-muted rg-num">{{ r.month }}</span></li></ul>
          <p v-if="!p.recent_work.length" class="rg-muted">—</p>
        </section>
      </div>
      <section v-if="p.portfolio.length" class="rg-section">
        <h2>{{ t('passport.portfolio') }}</h2>
        <div class="rg-grid"><figure v-for="i in p.portfolio" :key="i.id" class="rg-card" style="margin: 0"><img :src="i.photo_url" :alt="i.title" style="width: 100%; border-radius: 12px" /><figcaption><strong>{{ i.title }}</strong></figcaption></figure></div>
      </section>
    </template>
  </StatePanel>
</template>
