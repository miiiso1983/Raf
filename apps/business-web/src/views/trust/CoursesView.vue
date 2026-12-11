<script setup lang="ts">
import { computed } from 'vue'
import { StatePanel, StatusChip, get, localized, useI18n, useResource, useSession } from '@rafgo/web-core'
import type { Course } from './types'

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const list = useResource(() => get<{ data: Course[] }>(`/organizations/${props.org}/courses`))
const own = computed(() => list.data.value?.data.filter((c) => c.own) ?? [])
const platform = computed(() => list.data.value?.data.filter((c) => !c.own) ?? [])
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('course.title') }}</h1>
    <RouterLink v-if="can('training.manage')" class="rg-btn rg-btn-primary" data-testid="new-course" :to="{ name: 'course', params: { org, course: 'new' } }">{{ t('course.new') }}</RouterLink>
  </div>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="false" @retry="list.reload">
    <section v-for="[title, rows] in ([[t('course.own'), own], [t('course.platform'), platform]] as const)" :key="title" class="rg-section">
      <h2>{{ title }}</h2>
      <p v-if="!rows.length" class="rg-muted">—</p>
      <div class="rg-grid">
        <component :is="c.own && can('training.manage') ? 'RouterLink' : 'div'" v-for="c in rows" :key="c.id" class="rg-card rg-course-card" :to="{ name: 'course', params: { org, course: c.id } }">
          <div class="rg-row" style="justify-content: space-between"><strong>{{ localized(c.title, locale) }}</strong><StatusChip :status="c.status" /></div>
          <p class="rg-muted">{{ c.summary ? localized(c.summary, locale) : '' }}</p>
          <p class="rg-muted rg-num">{{ t('course.counts', { l: c.lessons_count, q: c.questions_count, m: c.estimated_minutes }) }}</p>
        </component>
      </div>
    </section>
  </StatePanel>
</template>
