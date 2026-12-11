<script setup lang="ts">
/** 1–5 score picker as a radio group (keyboard and screen-reader friendly). */
const props = defineProps<{ modelValue: number | null; label: string; name: string; readonly?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [v: number] }>()
</script>

<template>
  <fieldset class="rg-stars" :disabled="readonly">
    <legend>{{ label }}</legend>
    <label v-for="n in 5" :key="n" :class="{ on: (props.modelValue ?? 0) >= n }">
      <input type="radio" class="rg-sr-only" :name="name" :value="n" :checked="props.modelValue === n" @change="emit('update:modelValue', n)" />
      <span aria-hidden="true">★</span><span class="rg-sr-only">{{ n }}</span>
    </label>
  </fieldset>
</template>
