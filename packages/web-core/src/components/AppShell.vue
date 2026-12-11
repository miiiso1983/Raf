<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, type RouteLocationRaw } from 'vue-router'
import { useI18n } from '../i18n'
import NavIcon from './NavIcon.vue'

export interface NavItem { to: RouteLocationRaw; label: string; icon: string; exact?: boolean }
export interface NavGroup { label: string; items: NavItem[] }

/**
 * Dashboard shell (web redesign, ADR-054): fixed sidebar with grouped, iconed navigation,
 * a top header with a quick page search, and slots for the account switcher and user area.
 */
const props = defineProps<{ appName: string; groups: NavGroup[] }>()
const { t } = useI18n()
const route = useRoute()
const open = ref(false)
const q = ref('')
watch(() => route.fullPath, () => { open.value = false; q.value = '' })
const visible = computed(() => props.groups.filter((g) => g.items.length))
const hits = computed(() => {
  const s = q.value.trim().toLowerCase()
  if (!s) return []
  return visible.value.flatMap((g) => g.items).filter((i) => i.label.toLowerCase().includes(s)).slice(0, 8)
})
</script>

<template>
  <div class="rg-shell" :class="{ 'is-open': open }">
    <nav class="rg-sidebar" :aria-label="appName">
      <div class="rg-brand">
        <span class="rg-logo" aria-hidden="true">R</span>
        <span><span dir="ltr">Raf<b>Go</b></span><small>{{ appName }}</small></span>
      </div>
      <div v-for="g in visible" :key="g.label" class="rg-nav-group">
        <p class="rg-nav-label">{{ g.label }}</p>
        <RouterLink v-for="i in g.items" :key="i.label" :to="i.to" v-bind="i.exact ? { 'exact-active-class': 'router-link-active', 'active-class': '' } : {}">
          <NavIcon :name="i.icon" />{{ i.label }}
        </RouterLink>
      </div>
    </nav>
    <div class="rg-frame">
      <header class="rg-topbar">
        <button class="rg-iconbtn rg-menu-btn" type="button" :aria-expanded="open" :aria-label="t('shell.menu')" @click="open = !open"><NavIcon name="menu" /></button>
        <div class="rg-search" role="search">
          <NavIcon name="search" />
          <input v-model="q" type="search" :placeholder="t('shell.search')" :aria-label="t('shell.search')" />
          <ul v-if="q.trim()" class="rg-search-results">
            <li v-for="h in hits" :key="h.label"><RouterLink :to="h.to"><NavIcon :name="h.icon" />{{ h.label }}</RouterLink></li>
            <li v-if="!hits.length" class="rg-muted">{{ t('shell.search_empty') }}</li>
          </ul>
        </div>
        <slot name="context" />
        <div class="rg-topbar-end"><slot name="user" /></div>
      </header>
      <main id="rg-main" class="rg-main"><slot /></main>
    </div>
    <div class="rg-scrim" @click="open = false" />
  </div>
</template>
