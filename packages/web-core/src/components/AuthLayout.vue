<script setup lang="ts">
import ShellControls from './ShellControls.vue'

/** Split-screen sign-in (web redesign, ADR-054): form on the start side, brand gradient panel on the end side. */
defineProps<{ eyebrow: string; title: string; subtitle?: string; tagline: string; points: string[] }>()
</script>

<template>
  <main id="rg-main" class="rg-auth">
    <section class="rg-auth-form">
      <div class="rg-auth-inner">
        <div class="rg-brand rg-brand-dark"><span class="rg-logo" aria-hidden="true">R</span><span dir="ltr">Raf<b>Go</b></span></div>
        <p class="rg-eyebrow">{{ eyebrow }}</p>
        <h1>{{ title }}</h1>
        <p v-if="subtitle" class="rg-muted rg-auth-sub">{{ subtitle }}</p>
        <slot />
        <div class="rg-auth-foot"><ShellControls /></div>
      </div>
    </section>
    <aside class="rg-auth-brand" aria-hidden="true">
      <div class="rg-auth-brand-inner">
        <div class="rg-brand"><span class="rg-logo">R</span><span dir="ltr">Raf<b>Go</b></span></div>
        <p class="rg-auth-tagline">{{ tagline }}</p>
        <ul>
          <li v-for="p in points" :key="p"><span class="rg-dot" />{{ p }}</li>
        </ul>
      </div>
      <div class="rg-auth-glow" />
    </aside>
  </main>
</template>
