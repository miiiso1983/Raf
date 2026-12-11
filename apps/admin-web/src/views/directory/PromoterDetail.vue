<script setup lang="ts">
import { StatePanel, StatusChip, formatDateTime, get, localized, useI18n, useResource } from '@rafgo/web-core'

interface PromoterDetail {
  id: string; name: string | null; username: string | null; email: string | null; phone: string
  governorate: { code: string; name: Record<string, string> } | null; verification_status: string
  experience_years: number | null; rating_avg: number | null; rating_count: number; completed_slots: number
  registered_at: string; last_login_at: string | null; email_verified: boolean; phone_verified: boolean; account_status: string
  profile: { gender: string | null; age: number | null; transport_mode: string; level: string | null; reliability_score: number | null; is_accepting: boolean; skills: { key: string; name: Record<string, string> }[] } | null
}
const props = defineProps<{ id: string }>()
const { t, locale } = useI18n()
const res = useResource(() => get<PromoterDetail>(`/admin/promoters/${props.id}`))
const yn = (b: boolean) => t(b ? 'dir.yes' : 'dir.no')
</script>

<template>
  <RouterLink :to="{ name: 'promoters' }" class="rg-muted">→ {{ t('dir.back') }}</RouterLink>
  <StatePanel :loading="res.loading.value" :error="res.error.value" @retry="res.reload">
    <template v-if="res.data.value">
      <div class="rg-toolbar">
        <h1>{{ res.data.value.name ?? '—' }}</h1>
        <StatusChip :status="res.data.value.verification_status" />
      </div>
      <section class="rg-card">
        <dl class="rg-dl">
          <dt>{{ t('dir.username') }}</dt><dd dir="ltr">{{ res.data.value.username ? `@${res.data.value.username}` : '—' }}</dd>
          <dt>{{ t('dir.phone') }}</dt><dd class="rg-num" dir="ltr">{{ res.data.value.phone }}</dd>
          <dt>{{ t('dir.phone_verified') }}</dt><dd>{{ yn(res.data.value.phone_verified) }}</dd>
          <dt>{{ t('dir.email') }}</dt><dd dir="ltr">{{ res.data.value.email ?? '—' }}</dd>
          <dt>{{ t('dir.email_verified') }}</dt><dd>{{ yn(res.data.value.email_verified) }}</dd>
          <dt>{{ t('dir.account') }}</dt><dd><StatusChip :status="res.data.value.account_status" /></dd>
          <dt>{{ t('dir.registered') }}</dt><dd>{{ formatDateTime(res.data.value.registered_at, locale) }}</dd>
          <dt>{{ t('dir.last_login') }}</dt><dd>{{ res.data.value.last_login_at ? formatDateTime(res.data.value.last_login_at, locale) : '—' }}</dd>
        </dl>
      </section>
      <section class="rg-card">
        <h2>{{ t('dir.profile') }}</h2>
        <p v-if="!res.data.value.profile" class="rg-muted">{{ t('dir.no_profile') }}</p>
        <dl v-else class="rg-dl">
          <dt>{{ t('dir.governorate') }}</dt><dd>{{ res.data.value.governorate ? localized(res.data.value.governorate.name, locale) : '—' }}</dd>
          <dt>{{ t('dir.gender') }}</dt><dd>{{ res.data.value.profile.gender ? t(`dir.gender.${res.data.value.profile.gender}`) : '—' }}</dd>
          <dt>{{ t('dir.age') }}</dt><dd class="rg-num">{{ res.data.value.profile.age ?? '—' }}</dd>
          <dt>{{ t('dir.experience') }}</dt><dd class="rg-num">{{ res.data.value.experience_years ?? '—' }}</dd>
          <dt>{{ t('dir.transport') }}</dt><dd>{{ t(`dir.transport.${res.data.value.profile.transport_mode}`) }}</dd>
          <dt>{{ t('dir.rating') }}</dt><dd class="rg-num">{{ res.data.value.rating_count ? `${res.data.value.rating_avg?.toFixed(1)} (${res.data.value.rating_count})` : '—' }}</dd>
          <dt>{{ t('dir.completed') }}</dt><dd class="rg-num">{{ res.data.value.completed_slots }}</dd>
          <dt>{{ t('dir.level') }}</dt><dd>{{ res.data.value.profile.level ?? '—' }}</dd>
          <dt>{{ t('dir.reliability') }}</dt><dd class="rg-num">{{ res.data.value.profile.reliability_score ?? '—' }}</dd>
          <dt>{{ t('dir.accepting') }}</dt><dd>{{ yn(res.data.value.profile.is_accepting) }}</dd>
          <dt>{{ t('dir.skills') }}</dt><dd>{{ res.data.value.profile.skills.map((s) => localized(s.name, locale)).join('، ') || '—' }}</dd>
        </dl>
      </section>
    </template>
  </StatePanel>
</template>

<style scoped>
.rg-dl { display: grid; grid-template-columns: max-content 1fr; gap: .5rem 1.5rem; margin: 0; }
.rg-dl dt { opacity: .75; }
.rg-dl dd { margin: 0; }
section { margin-block-end: 1rem; }
</style>
