<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { StatePanel, get, localized, post, put, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'

interface Opt { value: string; label: Record<string, string> }
interface Field { key: string; type: string; label: Record<string, string>; required?: boolean; category?: string; min_count?: number; options?: Opt[]; items?: Opt[]; min?: number; max?: number }
interface Section { key: string; title: Record<string, string>; fields: Field[]; repeat?: 'products' }
interface Schema { sections: Section[]; alerts?: unknown[] }
interface Version { id: string; version: number; status: string; schema: Schema }
interface Tpl { id: string; name: Record<string, string>; scope: string; versions: Version[] }

const TYPES = ['text', 'number', 'currency', 'yes_no', 'single_choice', 'multiple_choice', 'checklist', 'date', 'time', 'photo', 'rating', 'barcode']
const props = defineProps<{ org: string; template: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const res = useResource(() => get<Tpl>(`/organizations/${props.org}/sop-templates/${props.template}`))
const action = useAction()
const schema = ref<Schema | null>(null)
const editable = computed(() => res.data.value?.scope === 'organization' && can('forms.manage'))
const draft = computed(() => res.data.value?.versions.find((v) => v.status === 'draft'))
const shown = computed(() => draft.value ?? res.data.value?.versions[0])
watch(shown, (v) => (schema.value = v ? JSON.parse(JSON.stringify(v.schema)) : null), { immediate: true })
const problems = computed(() => (action.error.value?.extra.problems as string[] | undefined) ?? [])

/** Choice options are edited as one line: "value:label, value:label". */
const optionsText = (f: Field) => (f.type === 'checklist' ? f.items : f.options)?.map((o) => `${o.value}:${o.label.ar}`).join(', ') ?? ''
function setOptions(f: Field, text: string) {
  const list = text.split(',').map((p) => p.trim()).filter(Boolean).map((p, i) => {
    const [v, l] = p.includes(':') ? p.split(':') : [`o${i + 1}`, p]
    return { value: v.trim(), label: { ar: (l ?? v).trim() } }
  })
  if (f.type === 'checklist') f.items = list
  else f.options = list
}
function addField(s: Section) {
  const n = s.fields.length + 1
  s.fields.push({ key: `${s.key}_f${n}_${Date.now() % 1000}`, type: 'text', label: { ar: '' }, required: false })
}
const move = (s: Section, i: number, d: number) => s.fields.splice(i + d, 0, ...s.fields.splice(i, 1))
async function save() {
  if (await action.run(() => put(`/organizations/${props.org}/sop-templates/${props.template}/draft`, { schema: schema.value }), t('sop.saved'))) res.reload()
}
async function publish() {
  if (await action.run(() => post(`/organizations/${props.org}/sop-templates/${props.template}/publish`), t('sop.published'))) res.reload()
}
</script>

<template>
  <StatePanel :loading="res.loading.value && !res.data.value" :error="res.error.value" :empty="false" @retry="res.reload">
    <template v-if="res.data.value && schema">
      <p><RouterLink :to="{ name: 'sops', params: { org } }">← {{ t('nav.sops') }}</RouterLink></p>
      <div class="rg-toolbar">
        <h1>{{ localized(res.data.value.name, locale) }} <span class="rg-muted">v{{ shown?.version }} · {{ t(`status.${shown?.status}`) }}</span></h1>
        <div v-if="editable" class="rg-row">
          <button class="rg-btn rg-btn-secondary" :disabled="action.busy.value" @click="save">{{ t('sop.save_draft') }}</button>
          <button class="rg-btn rg-btn-primary" :disabled="action.busy.value || !draft" @click="publish">{{ t('sop.publish') }}</button>
        </div>
      </div>
      <p v-if="!editable" class="rg-muted">{{ t('sop.readonly_hint') }}</p>
      <p v-else-if="!draft" class="rg-muted">{{ t('sop.published_hint') }}</p>
      <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
      <div v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}<ul><li v-for="p in problems" :key="p" dir="ltr">{{ p }}</li></ul></div>

      <section v-for="s in schema.sections" :key="s.key" class="rg-card rg-section">
        <h2>{{ localized(s.title, locale) }}</h2>
        <label v-if="editable || s.repeat" class="rg-row"><input type="checkbox" :checked="s.repeat === 'products'" :disabled="!editable" @change="s.repeat = ($event.target as HTMLInputElement).checked ? 'products' : undefined" />{{ t('sop.per_product') }}</label>
        <fieldset v-for="(f, i) in s.fields" :key="f.key" class="rg-field-editor" :disabled="!editable">
          <legend class="rg-sr-only">{{ f.key }}</legend>
          <div class="rg-row" style="flex-wrap: wrap">
            <div class="rg-field" style="flex: 2"><label :for="`l-${f.key}`">{{ t('sop.label') }}</label><input :id="`l-${f.key}`" v-model="f.label.ar" class="rg-input" required /></div>
            <div class="rg-field">
              <label :for="`t-${f.key}`">{{ t('sop.type') }}</label>
              <select :id="`t-${f.key}`" v-model="f.type" class="rg-select"><option v-for="ty in TYPES" :key="ty" :value="ty">{{ t(`sop.type.${ty}`) }}</option></select>
            </div>
            <label class="rg-row"><input v-model="f.required" type="checkbox" />{{ t('sop.required') }}</label>
            <template v-if="editable">
              <button type="button" class="rg-btn rg-btn-secondary" :disabled="i === 0" :aria-label="t('sop.up')" @click="move(s, i, -1)">↑</button>
              <button type="button" class="rg-btn rg-btn-secondary" :disabled="i === s.fields.length - 1" :aria-label="t('sop.down')" @click="move(s, i, 1)">↓</button>
              <button type="button" class="rg-btn rg-btn-secondary" :aria-label="t('member.remove')" @click="s.fields.splice(i, 1)">✕</button>
            </template>
          </div>
          <div v-if="['single_choice', 'multiple_choice', 'checklist'].includes(f.type)" class="rg-field">
            <label :for="`o-${f.key}`">{{ t('sop.options') }}</label>
            <input :id="`o-${f.key}`" class="rg-input" :value="optionsText(f)" @change="setOptions(f, ($event.target as HTMLInputElement).value)" />
          </div>
          <div v-if="f.type === 'photo'" class="rg-row">
            <div class="rg-field">
              <label :for="`c-${f.key}`">{{ t('sop.photo_category') }}</label>
              <select :id="`c-${f.key}`" v-model="f.category" class="rg-select"><option v-for="c in ['before', 'after', 'other']" :key="c" :value="c">{{ t(`work.photo.${c}`) }}</option></select>
            </div>
            <div class="rg-field"><label :for="`m-${f.key}`">{{ t('sop.min_photos') }}</label><input :id="`m-${f.key}`" v-model.number="f.min_count" type="number" min="0" max="20" class="rg-input rg-num" /></div>
          </div>
        </fieldset>
        <button v-if="editable" type="button" class="rg-btn rg-btn-secondary" @click="addField(s)">+ {{ t('sop.add_field') }}</button>
      </section>
    </template>
  </StatePanel>
</template>

<style scoped>
.rg-field-editor { border: 0; border-block-end: 1px solid var(--rg-border); padding: 8px 0; margin: 0; }
</style>
