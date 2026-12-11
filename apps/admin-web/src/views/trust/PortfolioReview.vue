<script setup lang="ts">
import { reactive } from 'vue'
import { StatePanel, get, post, useAction, useI18n, useResource } from '@rafgo/web-core'

interface Item { id: string; worker: string; title: string; description: string | null; status: string; photo_url: string }
const { t } = useI18n()
const list = useResource(() => get<{ data: Item[] }>('/admin/portfolio'))
const reasons = reactive<Record<string, string>>({})
const action = useAction()
async function decide(i: Item, approve: boolean) {
  if (await action.run(() => post(`/admin/portfolio/${i.id}/decision`, { approve, reason: approve ? null : reasons[i.id] }))) list.reload()
}
</script>

<template>
  <h1>{{ t('pf.title') }}</h1>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <div class="rg-grid">
      <article v-for="i in list.data.value?.data" :key="i.id" class="rg-card">
        <img :src="i.photo_url" :alt="i.title" style="width: 100%; border-radius: 12px; aspect-ratio: 4/3; object-fit: cover" />
        <h2 style="margin-block-start: 12px">{{ i.title }}</h2>
        <p class="rg-muted">{{ i.worker }}</p>
        <p v-if="i.description">{{ i.description }}</p>
        <input v-model="reasons[i.id]" class="rg-input" :placeholder="t('pf.reason')" :aria-label="t('pf.reason')" style="margin-block-end: 8px" />
        <div class="rg-row">
          <button class="rg-btn rg-btn-primary" :disabled="action.busy.value" @click="decide(i, true)">{{ t('pf.approve') }}</button>
          <button class="rg-btn rg-btn-secondary" :disabled="action.busy.value || !reasons[i.id]" @click="decide(i, false)">{{ t('pf.reject') }}</button>
        </div>
      </article>
    </div>
  </StatePanel>
</template>
