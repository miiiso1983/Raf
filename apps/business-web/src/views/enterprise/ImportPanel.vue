<script setup lang="ts">
import { ref } from 'vue'
import { StatusChip, apiBlobUrl, post, useAction, useI18n } from '@rafgo/web-core'
import type { ImportResult } from './types'

/** Excel/CSV upload with a dry run first (REQ-TSK-003). The real import is all-or-nothing on the server. */
const props = defineProps<{ org: string; kind: 'tasks' | 'products' }>()
const emit = defineEmits<{ imported: [ImportResult] }>()
const { t } = useI18n()
const file = ref<File | null>(null)
const result = ref<ImportResult | null>(null)
const action = useAction()

function pick(e: Event) {
  file.value = (e.target as HTMLInputElement).files?.[0] ?? null
  result.value = null
}
async function run(dryRun: boolean) {
  if (!file.value) return
  const fd = new FormData()
  fd.append('kind', props.kind)
  fd.append('dry_run', dryRun ? '1' : '0')
  fd.append('file', file.value)
  const r = await action.run(() => post<ImportResult>(`/organizations/${props.org}/imports`, fd))
  if (r) {
    result.value = r
    if (r.status === 'imported') emit('imported', r)
  }
}
async function template() {
  const url = await apiBlobUrl(`/organizations/${props.org}/imports/templates/${props.kind}`)
  const a = document.createElement('a')
  a.href = url
  a.download = `rafgo-${props.kind}-template.csv`
  a.click()
  URL.revokeObjectURL(url)
}
</script>

<template>
  <section class="rg-card rg-stack">
    <h2>{{ t(`imp.title.${kind}`) }}</h2>
    <p class="rg-muted">{{ t('imp.hint') }} <button type="button" class="rg-btn rg-btn-secondary" @click="template">{{ t('imp.template') }}</button></p>
    <div class="rg-row">
      <input :data-testid="`import-file-${kind}`" type="file" accept=".xlsx,.csv" class="rg-input" :aria-label="t('imp.file')" @change="pick" />
      <button class="rg-btn rg-btn-secondary" :disabled="!file || action.busy.value" :data-testid="`import-check-${kind}`" @click="run(true)">{{ t('imp.check') }}</button>
      <button class="rg-btn rg-btn-primary" :disabled="!file || action.busy.value || result?.status !== 'valid'" :data-testid="`import-run-${kind}`" @click="run(false)">{{ t('imp.import') }}</button>
    </div>
    <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
    <div v-if="result" role="status" :data-testid="`import-result-${kind}`">
      <p><StatusChip :status="result.status" /> {{ t(`imp.summary.${result.status}`, { rows: result.total_rows, errors: result.error_rows, created: result.result?.created ?? 0 }) }}</p>
      <table v-if="result.errors?.length" class="rg-table">
        <thead><tr><th>{{ t('imp.row') }}</th><th>{{ t('imp.column') }}</th><th>{{ t('imp.problem') }}</th></tr></thead>
        <tbody><tr v-for="(e, i) in result.errors" :key="i"><td class="rg-num">{{ e.row }}</td><td dir="ltr">{{ e.column }}</td><td>{{ e.message }}</td></tr></tbody>
      </table>
    </div>
  </section>
</template>
