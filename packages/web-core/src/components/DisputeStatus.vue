<script setup lang="ts">
import { computed } from 'vue'
import { t } from '../i18n'

const props = defineProps<{ status: string; outcome?: string | null }>()
const tone = computed(() => ({ open: 'warning', awaiting_parties: 'warning', under_review: 'info', resolved: 'success', closed: 'info' }[props.status] ?? 'info'))
</script>

<template>
  <span :class="['rg-chip', `rg-chip-${tone}`]">{{ t(`dispute.status.${status}`) }}<template v-if="outcome"> · {{ t(`dispute.outcome.${outcome}`) }}</template></span>
</template>
