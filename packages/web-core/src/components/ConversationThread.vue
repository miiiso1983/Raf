<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import { api, get, post } from '../api'
import { formatDateTime } from '../format'
import { useI18n } from '../i18n'
import { useAction } from '../resource'

export interface ChatMessage { id: string; kind: string; mine: boolean; side: string; sender: string | null; body: string | null; masked: boolean; attachment: { mime: string; url: string } | null; read: boolean; created_at: string }
export interface ConversationSummary { id: string; type: string; status: string; title: string; unread: number; phones_hidden: boolean; last_message: { preview: string | null; at: string; mine: boolean } | null }

/** One conversation: messages, read receipts, composer with an optional attachment. `base` is the conversation's API path. */
const props = defineProps<{ base: string; markRead?: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t, locale } = useI18n()
const items = ref<ChatMessage[]>([])
const conv = ref<ConversationSummary | null>(null)
const body = ref('')
const file = ref<File | null>(null)
const list = ref<HTMLElement>()
const action = useAction()

async function load() {
  const r = await get<{ conversation: ConversationSummary; data: ChatMessage[] }>(`${props.base}/messages`)
  conv.value = r.conversation
  items.value = r.data
  await nextTick()
  list.value?.scrollTo({ top: list.value.scrollHeight })
  const last = r.data.filter((m) => !m.mine).at(-1)
  if (last && r.conversation.unread && props.markRead) {
    await post(`${props.base}/read`, { message_id: last.id }).catch(() => undefined)
    emit('changed')
  }
}
async function send() {
  const fd = new FormData()
  if (body.value.trim()) fd.append('body', body.value.trim())
  if (file.value) fd.append('file', file.value)
  fd.append('client_uuid', crypto.randomUUID())
  if (await action.run(() => api('POST', `${props.base}/messages`, fd))) {
    body.value = ''
    file.value = null
    await load()
    emit('changed')
  }
}
watch(() => props.base, load, { immediate: true })
defineExpose({ reload: load })
</script>

<template>
  <div class="rg-chat">
    <header v-if="conv" class="rg-chat-head">
      <strong>{{ conv.title }}</strong>
      <span class="rg-chip rg-chip-info">{{ t(`msg.type.${conv.type}`) }}</span>
    </header>
    <p v-if="conv?.phones_hidden" class="rg-chat-note">{{ t('msg.phones_hidden') }}</p>
    <ol ref="list" class="rg-chat-list" aria-live="polite">
      <li v-for="m in items" :key="m.id" :class="['rg-bubble', { mine: m.mine, system: m.kind === 'system' }]">
        <span v-if="!m.mine && m.sender" class="rg-bubble-from">{{ m.sender }}</span>
        <span v-if="m.body" class="rg-bubble-body">{{ m.body }}</span>
        <a v-if="m.attachment" :href="m.attachment.url" target="_blank" rel="noopener">📎 {{ t('msg.attachment') }}</a>
        <span v-if="m.masked" class="rg-bubble-note">{{ t('msg.masked') }}</span>
        <span class="rg-bubble-meta">{{ formatDateTime(m.created_at, locale) }}<template v-if="m.mine && m.read"> · {{ t('msg.read') }}</template></span>
      </li>
    </ol>
    <p v-if="conv?.status === 'closed'" class="rg-muted">{{ t('msg.closed') }}</p>
    <form v-else class="rg-chat-compose" @submit.prevent="send">
      <label class="rg-btn rg-btn-ghost" :title="t('msg.attach')">📎<span class="rg-sr-only">{{ t('msg.attach') }}</span>
        <input type="file" class="rg-sr-only" accept="image/*,application/pdf,audio/*" @change="file = ($event.target as HTMLInputElement).files?.[0] ?? null" />
      </label>
      <input v-model="body" class="rg-input" :placeholder="t('msg.write')" :aria-label="t('msg.write')" maxlength="4000" />
      <button class="rg-btn rg-btn-primary" :disabled="action.busy.value || (!body.trim() && !file)">{{ t('msg.send') }}</button>
    </form>
    <p v-if="file" class="rg-muted">📎 {{ file.name }}</p>
    <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  </div>
</template>
