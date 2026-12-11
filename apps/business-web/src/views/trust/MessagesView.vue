<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ConversationThread, StatePanel, formatDateTime, get, post, useAction, useI18n, useResource, type ConversationSummary } from '@rafgo/web-core'

defineProps<{ org: string }>()
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const list = useResource(() => get<{ data: ConversationSummary[]; unread: number }>('/conversations'))
const active = computed(() => (typeof route.query.c === 'string' ? route.query.c : list.data.value?.data[0]?.id))
function pick(id: string) {
  router.replace({ query: { c: id } })
}
const dlg = ref<HTMLDialogElement>()
const support = reactive({ subject: '', body: '' })
const action = useAction()
async function startSupport() {
  const c = await action.run(() => post<ConversationSummary>('/conversations', { type: 'support', subject: support.subject, body: support.body }))
  if (c) { dlg.value?.close(); await list.reload(); pick(c.id) }
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('msg.title') }}</h1>
    <button class="rg-btn rg-btn-secondary" data-testid="new-support" @click="dlg?.showModal()">{{ t('msg.new_support') }}</button>
  </div>
  <StatePanel :loading="list.loading.value && !list.data.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <div class="rg-split">
      <ul class="rg-convs" :aria-label="t('msg.title')">
        <li v-for="c in list.data.value?.data" :key="c.id">
          <button type="button" :class="{ active: c.id === active }" :aria-current="c.id === active" @click="pick(c.id)">
            <span class="rg-conv-top"><span>{{ c.title }}</span><span v-if="c.unread" class="rg-badge">{{ c.unread }}</span></span>
            <span class="rg-muted" style="font-size: 12px">{{ t(`msg.type.${c.type}`) }}<template v-if="c.last_message"> · {{ formatDateTime(c.last_message.at, locale) }}</template></span>
            <span v-if="c.last_message?.preview" class="rg-muted" style="font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ c.last_message.preview }}</span>
          </button>
        </li>
      </ul>
      <ConversationThread v-if="active" :base="`/conversations/${active}`" mark-read @changed="list.reload()" />
      <p v-else class="rg-state">{{ t('msg.pick') }}</p>
    </div>
  </StatePanel>
  <dialog ref="dlg" class="rg-dialog" aria-labelledby="sup-title">
    <form @submit.prevent="startSupport">
      <h2 id="sup-title">{{ t('msg.new_support') }}</h2>
      <div class="rg-field"><label for="ss">{{ t('msg.subject') }}</label><input id="ss" v-model="support.subject" class="rg-input" required maxlength="200" /></div>
      <div class="rg-field"><label for="sb">{{ t('msg.first_message') }}</label><textarea id="sb" v-model="support.body" class="rg-textarea" required maxlength="4000" /></div>
      <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
      <div class="rg-row">
        <button class="rg-btn rg-btn-primary" :disabled="action.busy.value">{{ t('msg.start') }}</button>
        <button class="rg-btn rg-btn-secondary" type="button" @click="dlg?.close()">{{ t('common.cancel') }}</button>
      </div>
    </form>
  </dialog>
</template>
