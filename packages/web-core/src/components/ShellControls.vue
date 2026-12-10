<script setup lang="ts">
import { useI18n } from '../i18n'
import { useTheme } from '../theme'

const { locale, setLocale, t } = useI18n()
const { theme, toggle } = useTheme()
</script>

<template>
  <div class="rg-row">
    <button class="rg-btn rg-btn-secondary" type="button" @click="setLocale(locale === 'en' ? 'ar' : 'en')">{{ t('shell.language') }}</button>
    <button class="rg-btn rg-btn-secondary" type="button" :aria-pressed="theme === 'dark'" @click="toggle">
      {{ theme === 'dark' ? t('shell.theme_light') : t('shell.theme_dark') }}
    </button>
  </div>
</template>
