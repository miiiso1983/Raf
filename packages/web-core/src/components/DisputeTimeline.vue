<script setup lang="ts">
import { formatDateTime } from '../format'
import { useI18n } from '../i18n'

export interface DisputeEvent { id: string; kind: string; side: string | null; by: string | null; body: string | null; data: Record<string, unknown> | null; visible_to: string; file: { mime: string; url: string } | null; at: string }
defineProps<{ events: DisputeEvent[] }>()
const { t, locale } = useI18n()
</script>

<template>
  <ol class="rg-timeline">
    <li v-for="e in events" :key="e.id" :class="[`side-${e.side ?? 'system'}`, { internal: e.visible_to === 'staff' }]">
      <div class="rg-timeline-head">
        <strong>{{ t(`dispute.event.${e.kind}`) }}</strong>
        <span class="rg-muted">{{ t(`dispute.side.${e.side ?? 'system'}`) }}<template v-if="e.by"> · {{ e.by }}</template> · {{ formatDateTime(e.at, locale) }}</span>
      </div>
      <p v-if="e.body" class="rg-timeline-body">{{ e.body }}</p>
      <p v-if="e.data?.outcome" class="rg-muted">{{ t(`dispute.outcome.${e.data.outcome}`) }}</p>
      <a v-if="e.file" :href="e.file.url" target="_blank" rel="noopener">{{ t('dispute.file') }} ({{ e.file.mime }})</a>
    </li>
  </ol>
</template>
