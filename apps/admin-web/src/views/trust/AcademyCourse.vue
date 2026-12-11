<script setup lang="ts">
import { useRouter } from 'vue-router'
import { CourseEditor, useI18n } from '@rafgo/web-core'

const props = defineProps<{ id: string }>()
const { t } = useI18n()
const router = useRouter()
function saved(id: string) {
  if (props.id === 'new') router.replace({ name: 'academy-course', params: { id } })
}
</script>

<template>
  <p><RouterLink :to="{ name: 'academy' }">← {{ t('aca.courses') }}</RouterLink></p>
  <CourseEditor base="/admin/academy/courses" :course-id="id" platform @saved="saved" />
</template>
