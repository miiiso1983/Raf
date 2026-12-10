<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { StatePanel, get, patch, useAction, useI18n, useResource } from '@rafgo/web-core'

interface Setting { key: string; value: unknown; type: string; status: 'approved' | 'proposed'; category: string; financial: boolean; version: number }
const { t } = useI18n()
const list = useResource(() => get<{ data: Setting[] }>('/admin/settings'))
const filter = ref('')
const rows = computed(() => (list.data.value?.data ?? []).filter((s) => !filter.value || s.key.includes(filter.value) || s.category.includes(filter.value)))
const editing = ref<Setting | null>(null)
const form = reactive({ value: '', reason: '', approve: false })
const action = useAction()

const show = (v: unknown) => (typeof v === 'object' ? JSON.stringify(v) : String(v))
function edit(s: Setting) {
  editing.value = s
  Object.assign(form, { value: show(s.value), reason: '', approve: false })
  action.error.value = null
}
/** Turns the text box back into the setting's declared type; decimals stay strings (exact money/percent math server-side). */
function parse(s: Setting): unknown {
  if (s.type === 'int') return Number.parseInt(form.value, 10)
  if (s.type === 'bool') return form.value === 'true'
  if (s.type === 'json') return JSON.parse(form.value)
  return form.value
}
async function save() {
  const s = editing.value!
  const r = await action.run(
    () => patch<{ version: number }>(`/admin/settings/${encodeURIComponent(s.key)}`, { value: parse(s), reason: form.reason, status: form.approve ? 'approved' : null }),
    (r) => t('settings.saved', { version: r.version }),
  )
  if (r) {
    editing.value = null
    list.reload()
  }
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('settings.title') }}</h1>
    <input v-model="filter" class="rg-input" dir="ltr" :placeholder="t('common.search')" :aria-label="t('common.search')" />
  </div>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!rows.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('settings.key') }}</th><th>{{ t('settings.value') }}</th><th>{{ t('common.status') }}</th><th></th></tr></thead>
      <tbody>
        <tr v-for="s in rows" :key="s.key">
          <td :data-label="t('settings.key')" dir="ltr">{{ s.key }} <span v-if="s.financial" class="rg-chip rg-chip-warning">{{ t('settings.financial') }}</span></td>
          <td :data-label="t('settings.value')" dir="ltr" class="rg-num">{{ show(s.value) }}</td>
          <td :data-label="t('common.status')">
            <span :class="['rg-chip', s.status === 'approved' ? 'rg-chip-success' : 'rg-chip-warning']">{{ t(`settings.${s.status}`) }}</span>
          </td>
          <td><button class="rg-btn rg-btn-secondary" @click="edit(s)">{{ t('settings.edit') }}</button></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>

  <dialog :open="!!editing" class="rg-dialog" aria-labelledby="set-title" style="position: fixed; inset-block-start: 15vh">
    <form v-if="editing" @submit.prevent="save">
      <h2 id="set-title" dir="ltr">{{ editing.key }}</h2>
      <p class="rg-muted">{{ t('settings.reason_hint') }}</p>
      <div class="rg-field">
        <label for="sv">{{ t('settings.value') }} ({{ editing.type }})</label>
        <select v-if="editing.type === 'bool'" id="sv" v-model="form.value" class="rg-select"><option>true</option><option>false</option></select>
        <input v-else id="sv" v-model="form.value" class="rg-input rg-num" dir="ltr" required />
      </div>
      <div class="rg-field"><label for="sr">{{ t('common.reason') }}</label><textarea id="sr" v-model="form.reason" class="rg-textarea" required minlength="5" maxlength="500" /></div>
      <label v-if="editing.status === 'proposed'" class="rg-row"><input v-model="form.approve" type="checkbox" /> {{ t('settings.approve') }}</label>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <div class="rg-row">
        <button class="rg-btn rg-btn-primary" :disabled="action.busy.value">{{ t('common.save') }}</button>
        <button class="rg-btn rg-btn-secondary" type="button" @click="editing = null">{{ t('common.cancel') }}</button>
      </div>
    </form>
  </dialog>
</template>
