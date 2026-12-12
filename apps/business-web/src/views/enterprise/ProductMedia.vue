<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import { apiBlobUrl, post, useAction, useI18n, useSession } from '@rafgo/web-core'
import type { Product } from './types'

/** Product photo and planogram: choose a file to add or replace, open the planogram full size. */
const props = defineProps<{ org: string; product: Product }>()
const emit = defineEmits<{ changed: [product: Product] }>()
const { t } = useI18n()
const { can } = useSession()
const action = useAction()
const dialog = ref<HTMLDialogElement>()
const plan = ref('')
const tooBig = ref(false)
const base = `/organizations/${props.org}/products/${props.product.id}`
const MAX = 4096 * 1024   // same limit as the server

async function upload(kind: 'image' | 'planogram', e: Event) {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''   // the same file can be chosen again after a failure
  if (!file) return
  tooBig.value = file.size > MAX
  if (tooBig.value) return
  const body = new FormData()
  body.append('file', file)
  body.append('kind', kind)
  const r = await action.run(() => post<Product>(`${base}/image`, body), t('common.saved'))
  if (r) emit('changed', r)
}
async function openPlan() {
  const url = await action.run(() => apiBlobUrl(`${base}/planogram`))
  if (!url) return
  clear()
  plan.value = url
  dialog.value?.showModal()
}
function clear() {
  if (plan.value) URL.revokeObjectURL(plan.value)
  plan.value = ''
}
onBeforeUnmount(clear)
</script>

<template>
  <div class="rg-row">
    <img v-if="product.image_url" class="rg-thumb" :src="product.image_url" :alt="product.name" loading="lazy" />
    <label v-if="can('catalog.manage')" class="rg-btn rg-btn-secondary">
      {{ t(product.image_url ? 'media.replace_photo' : 'media.add_photo') }}
      <input class="rg-sr-only" type="file" accept="image/jpeg,image/png,image/webp" :disabled="action.busy.value" :data-testid="`photo-${product.sku}`" @change="upload('image', $event)" />
    </label>
    <button v-if="product.has_planogram" class="rg-btn rg-btn-secondary" type="button" :disabled="action.busy.value" :data-testid="`open-plan-${product.sku}`" @click="openPlan">{{ t('media.open_planogram') }}</button>
    <label v-if="can('catalog.manage')" class="rg-btn rg-btn-secondary">
      {{ t(product.has_planogram ? 'media.replace_planogram' : 'media.add_planogram') }}
      <input class="rg-sr-only" type="file" accept="image/jpeg,image/png,image/webp" :disabled="action.busy.value" :data-testid="`plan-${product.sku}`" @change="upload('planogram', $event)" />
    </label>
  </div>
  <p v-if="tooBig" class="rg-error" role="alert">{{ t('media.too_big') }}</p>
  <p v-else-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  <dialog ref="dialog" class="rg-dialog rg-dialog-wide" :aria-label="t('media.planogram')" @close="clear">
    <h2>{{ t('media.planogram') }}: {{ product.name }}</h2>
    <img v-if="plan" class="rg-plan" :src="plan" :alt="t('media.planogram')" />
    <div class="rg-row rg-section"><button class="rg-btn rg-btn-secondary" type="button" @click="dialog?.close()">{{ t('media.close') }}</button></div>
  </dialog>
</template>
