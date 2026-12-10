<script setup lang="ts">
import { get, localized, useI18n, useResource } from '@rafgo/web-core'

interface Gov { code: string; name: Record<string, string>; districts?: { code: string; name: Record<string, string> }[] }
defineProps<{ id: string; required?: boolean }>()
const model = defineModel<string>()
const { locale } = useI18n()
// Reference data rarely changes; one fetch per screen is enough.
const govs = useResource(() => get<{ data: Gov[] }>('/meta/governorates'))
</script>

<template>
  <select :id="id" v-model="model" class="rg-select" :required="required">
    <option value="" disabled>—</option>
    <option v-for="g in govs.data.value?.data ?? []" :key="g.code" :value="g.code">{{ localized(g.name, locale) }}</option>
  </select>
</template>
