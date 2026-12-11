<script setup lang="ts">
import { useRoute } from 'vue-router'
import { useI18n } from '@rafgo/web-core'

const { t } = useI18n()
const route = useRoute()
const tabs = ['finance', 'fin-invoices', 'fin-rules', 'fin-credit', 'fin-disputes'] as const
</script>

<template>
  <nav class="rg-row rg-section" :aria-label="t('nav.finance')">
    <RouterLink v-for="name in tabs" :key="name" :to="{ name }" :class="['rg-btn', route.name === name ? 'rg-btn-primary' : 'rg-btn-secondary']" :aria-current="route.name === name ? 'page' : undefined">{{ t(`afin.tab.${name}`) }}</RouterLink>
  </nav>
</template>
