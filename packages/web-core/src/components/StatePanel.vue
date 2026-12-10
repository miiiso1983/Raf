<script setup lang="ts">
import { t } from '../i18n'
import type { ApiError } from '../api'

defineProps<{ loading?: boolean; error?: ApiError | Error | null; empty?: boolean; emptyText?: string }>()
defineEmits<{ retry: [] }>()
</script>

<template>
  <div v-if="loading" class="rg-state" role="status" aria-live="polite">{{ t('common.loading') }}</div>
  <div v-else-if="error" class="rg-state rg-banner rg-banner-danger" role="alert">
    <p>{{ error.message }}</p>
    <button class="rg-btn rg-btn-secondary" type="button" @click="$emit('retry')">{{ t('common.retry') }}</button>
  </div>
  <div v-else-if="empty" class="rg-state">{{ emptyText ?? t('common.empty') }}</div>
  <slot v-else />
</template>
