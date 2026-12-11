<script setup lang="ts">
import { ref } from 'vue'
import { ConversationThread, StatePanel, formatDateTime, get, post, useAction, useI18n, useResource, type ConversationSummary } from '@rafgo/web-core'

const { t, locale } = useI18n()
const status = ref('open')
const list = useResource(() => get<{ data: (ConversationSummary & { from: string; subject?: string })[] }>(`/admin/support/conversations?status=${status.value}`))
const active = ref<string | null>(null)
const action = useAction()
async function close() {
  if (active.value && (await action.run(() => post(`/admin/support/conversations/${active.value}/close`)))) { active.value = null; list.reload() }
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.support') }}</h1>
    <div class="rg-row">
      <select v-model="status" class="rg-select" :aria-label="t('dispute.title')" @change="active = null; list.reload()"><option value="open">{{ t('sup.open') }}</option><option value="closed">{{ t('sup.closed') }}</option></select>
      <button v-if="active && status === 'open'" class="rg-btn rg-btn-secondary" :disabled="action.busy.value" @click="close">{{ t('sup.close') }}</button>
    </div>
  </div>
  <StatePanel :loading="list.loading.value && !list.data.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <div class="rg-split">
      <ul class="rg-convs">
        <li v-for="c in list.data.value?.data" :key="c.id">
          <button type="button" :class="{ active: c.id === active }" @click="active = c.id">
            <span class="rg-conv-top"><span>{{ c.title }}</span><span v-if="c.unread" class="rg-badge">{{ c.unread }}</span></span>
            <span class="rg-muted" style="font-size: 12px">{{ t('sup.from') }}: {{ c.from }}<template v-if="c.last_message"> · {{ formatDateTime(c.last_message.at, locale) }}</template></span>
          </button>
        </li>
      </ul>
      <ConversationThread v-if="active" :base="`/admin/support/conversations/${active}`" @changed="list.reload()" />
      <p v-else class="rg-state">{{ t('msg.pick') }}</p>
    </div>
  </StatePanel>
</template>
