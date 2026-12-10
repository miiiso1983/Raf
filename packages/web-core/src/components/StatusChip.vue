<script setup lang="ts">
import { computed } from 'vue'
import { t } from '../i18n'

const props = defineProps<{ status: string }>()
const tone = computed(() => ({
  verified: 'success', rejected: 'danger', suspended: 'danger', merged: 'info',
  verification_pending: 'warning', under_review: 'warning', info_requested: 'warning', profile_incomplete: 'warning', unverified: 'warning',
}[props.status] ?? 'info'))
const icon = computed(() => ({ success: '✓', danger: '✕', warning: '●', info: 'i' }[tone.value]))
</script>

<template>
  <span :class="['rg-chip', `rg-chip-${tone}`]"><span aria-hidden="true">{{ icon }}</span>{{ t(`status.${status}`) }}</span>
</template>
