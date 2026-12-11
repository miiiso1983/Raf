<script setup lang="ts">
import { computed, ref } from 'vue'
import { StatePanel, get, localized, post, useAction, useI18n, useResource } from '@rafgo/web-core'

interface Ref { id: string; status: string; referee: string; created_at?: string }
interface Program { id: string; name: Record<string, string>; reward: Record<string, unknown>; qualification: Record<string, unknown>; ends_on: string | null }
const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const res = useResource(() => get<{ code: string; program: Program | null; applied: boolean; data: Ref[] }>(`/organizations/${props.org}/referral`))
const r = computed(() => res.data.value)
const code = ref('')
const copied = ref(false)
const action = useAction()
async function apply() {
  if (await action.run(() => post(`/organizations/${props.org}/referral/apply`, { code: code.value.trim().toUpperCase() }), t('ref.applied'))) res.reload()
}
async function copy() {
  await navigator.clipboard?.writeText(r.value!.code).catch(() => undefined)
  copied.value = true
}
</script>

<template>
  <h1>{{ t('ref.title') }}</h1>
  <StatePanel :loading="res.loading.value && !r" :error="res.error.value" :empty="false" @retry="res.reload">
    <template v-if="r">
      <div class="rg-grid">
        <section class="rg-card">
          <h2>{{ t('ref.code') }}</h2>
          <div class="rg-row"><span class="rg-code" dir="ltr" data-testid="ref-code">{{ r.code }}</span><button class="rg-btn rg-btn-secondary" @click="copy">{{ copied ? t('ref.copied') : t('ref.copy') }}</button></div>
          <p class="rg-muted">{{ t('ref.share') }}</p>
        </section>
        <section class="rg-card">
          <h2>{{ t('ref.program') }}</h2>
          <p v-if="r.program"><strong>{{ localized(r.program.name, locale) }}</strong></p>
          <p v-else class="rg-muted">{{ t('ref.no_program') }}</p>
        </section>
        <section class="rg-card">
          <h2>{{ t('ref.apply') }}</h2>
          <p v-if="r.applied" class="rg-muted">{{ t('ref.already') }}</p>
          <form v-else @submit.prevent="apply">
            <div class="rg-field"><label for="rcode">{{ t('ref.code') }}</label><input id="rcode" v-model="code" class="rg-input" dir="ltr" maxlength="16" required /></div>
            <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
            <p v-if="action.notice.value" class="rg-banner rg-banner-success">{{ action.notice.value }}</p>
            <button class="rg-btn rg-btn-primary" :disabled="action.busy.value || !code">{{ t('ref.apply_btn') }}</button>
          </form>
        </section>
      </div>
      <section class="rg-section">
        <h2>{{ t('ref.list') }}</h2>
        <ul class="rg-list"><li v-for="x in r.data" :key="x.id" class="rg-list-item"><span>{{ x.referee }}</span><span class="rg-chip rg-chip-info">{{ t(`ref.status.${x.status}`) }}</span></li></ul>
        <p v-if="!r.data.length" class="rg-muted">—</p>
      </section>
    </template>
  </StatePanel>
</template>
