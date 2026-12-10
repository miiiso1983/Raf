<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { StatePanel, get, localized, post, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'

interface Tpl { id: string; name: Record<string, string>; scope: 'platform' | 'organization'; latest_version: { version: number } | null }

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const router = useRouter()
const list = useResource(() => get<{ data: Tpl[] }>(`/organizations/${props.org}/sop-templates`))
const action = useAction()
const dialog = ref<HTMLDialogElement>()
const source = ref<Tpl | null>(null)
const name = ref('')

function startCopy(tpl: Tpl | null) {
  source.value = tpl
  name.value = tpl ? `${localized(tpl.name, locale.value)} — ${t('sop.our_copy')}` : ''
  dialog.value?.showModal()
}
async function create() {
  const r = await action.run(() => post<{ id: string }>(`/organizations/${props.org}/sop-templates`, { name: { ar: name.value }, copy_from: source.value?.id ?? null }))
  if (r) router.push({ name: 'sop', params: { org: props.org, template: r.id } })
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.sops') }}</h1>
    <button v-if="can('forms.manage')" class="rg-btn rg-btn-primary" @click="startCopy(null)">{{ t('sop.new') }}</button>
  </div>
  <p class="rg-muted">{{ t('sop.hint') }}</p>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('common.name') }}</th><th>{{ t('sop.scope') }}</th><th>{{ t('sop.version') }}</th><th>{{ t('common.actions') }}</th></tr></thead>
      <tbody>
        <tr v-for="x in list.data.value?.data" :key="x.id">
          <td :data-label="t('common.name')"><RouterLink :to="{ name: 'sop', params: { org, template: x.id } }">{{ localized(x.name, locale) }}</RouterLink></td>
          <td :data-label="t('sop.scope')">{{ t(`sop.scope.${x.scope}`) }}</td>
          <td :data-label="t('sop.version')" class="rg-num">{{ x.latest_version ? `v${x.latest_version.version}` : t('status.draft') }}</td>
          <td :data-label="t('common.actions')"><button v-if="can('forms.manage') && x.latest_version" class="rg-btn rg-btn-secondary" @click="startCopy(x)">{{ t('sop.copy') }}</button></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>
  <dialog ref="dialog" class="rg-dialog" aria-labelledby="sop-new-title">
    <form @submit.prevent="create">
      <h2 id="sop-new-title">{{ source ? t('sop.copy') : t('sop.new') }}</h2>
      <div class="rg-field"><label for="sopname">{{ t('common.name') }}</label><input id="sopname" v-model="name" class="rg-input" required maxlength="120" /></div>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <div class="rg-row">
        <button class="rg-btn rg-btn-primary" :disabled="action.busy.value">{{ t('common.save') }}</button>
        <button class="rg-btn rg-btn-secondary" type="button" @click="dialog?.close()">{{ t('common.cancel') }}</button>
      </div>
    </form>
  </dialog>
</template>
