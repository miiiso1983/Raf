<script setup lang="ts">
import { KpiReport } from '@rafgo/web-core'

defineProps<{ org: string }>()
</script>

<template>
  <KpiReport :org="org" />
</template>
