<script setup lang="ts">
import { ref } from 'vue'
import { StatePanel, StatusChip, get, localized, post, useAction, useI18n, useResource } from '@rafgo/web-core'

interface C { id: string; kind: string; title: Record<string, string>; status: string; lessons_count: number; questions_count: number; estimated_minutes: number; stats: { enrolled: number; passed: number; average_score: number | null } }
const { t, locale } = useI18n()
const list = useResource(() => get<{ data: C[] }>('/admin/academy/courses'))
const code = ref('')
const reason = ref('')
const action = useAction()
async function revoke() {
  if (await action.run(() => post(`/admin/academy/certificates/${encodeURIComponent(code.value.trim())}/revoke`, { reason: reason.value }), t('aca.revoked'))) { code.value = ''; reason.value = '' }
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('aca.courses') }}</h1>
    <RouterLink class="rg-btn rg-btn-primary" data-testid="new-course" :to="{ name: 'academy-course', params: { id: 'new' } }">{{ t('course.new') }}</RouterLink>
  </div>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('course.name') }}</th><th>{{ t('course.kind') }}</th><th>{{ t('course.lessons') }}</th><th>{{ t('dispute.title') }}</th></tr></thead>
      <tbody>
        <tr v-for="c in list.data.value?.data" :key="c.id">
          <td :data-label="t('course.name')"><RouterLink :to="{ name: 'academy-course', params: { id: c.id } }">{{ localized(c.title, locale) }}</RouterLink></td>
          <td :data-label="t('course.kind')">{{ t(`course.kind.${c.kind}`) }}</td>
          <td :data-label="t('course.lessons')" class="rg-num">{{ t('course.counts', { l: c.lessons_count, q: c.questions_count, m: c.estimated_minutes }) }}<br /><span class="rg-muted">{{ t('course.stats', { e: c.stats.enrolled, p: c.stats.passed, s: c.stats.average_score ?? '—' }) }}</span></td>
          <td :data-label="t('dispute.title')"><StatusChip :status="c.status" /></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
  <section class="rg-card rg-section" style="max-width: 560px">
    <h2>{{ t('aca.revoke') }}</h2>
    <form @submit.prevent="revoke">
      <div class="rg-field"><label for="cc">{{ t('aca.code') }}</label><input id="cc" v-model="code" class="rg-input" dir="ltr" placeholder="RG-XXXX-XXXX-XXXX" required /></div>
      <div class="rg-field"><label for="cr">{{ t('common.reason') }}</label><textarea id="cr" v-model="reason" class="rg-textarea" required /></div>
      <p v-if="action.notice.value" class="rg-banner rg-banner-success">{{ action.notice.value }}</p>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <button class="rg-btn rg-btn-danger" :disabled="action.busy.value">{{ t('aca.revoke') }}</button>
    </form>
  </section>
</template>
