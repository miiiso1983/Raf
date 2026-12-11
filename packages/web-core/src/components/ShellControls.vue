<script setup lang="ts">
import { useI18n } from '../i18n'
import { useTheme } from '../theme'
import NavIcon from './NavIcon.vue'

defineProps<{ compact?: boolean }>()
const { locale, setLocale, t } = useI18n()
const { theme, toggle } = useTheme()
</script>

<template>
  <div class="rg-row rg-controls" :class="{ compact }">
    <button class="rg-btn rg-btn-ghost" type="button" @click="setLocale(locale === 'en' ? 'ar' : 'en')"><NavIcon name="globe" />{{ t('shell.language') }}</button>
    <button class="rg-btn rg-btn-ghost" type="button" :aria-pressed="theme === 'dark'" :title="theme === 'dark' ? t('shell.theme_light') : t('shell.theme_dark')" @click="toggle">
      <NavIcon :name="theme === 'dark' ? 'sun' : 'moon'" /><span :class="{ 'rg-sr-only': compact }">{{ theme === 'dark' ? t('shell.theme_light') : t('shell.theme_dark') }}</span>
    </button>
  </div>
</template>
