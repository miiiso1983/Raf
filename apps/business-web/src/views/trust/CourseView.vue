<script setup lang="ts">
import { useRouter } from 'vue-router'
import { CourseEditor, useI18n } from '@rafgo/web-core'

const props = defineProps<{ org: string; course: string }>()
const { t } = useI18n()
const router = useRouter()
function saved(id: string) {
  if (props.course === 'new') router.replace({ name: 'course', params: { org: props.org, course: id } })
}
</script>

<template>
  <p><RouterLink :to="{ name: 'courses', params: { org } }">← {{ t('course.title') }}</RouterLink></p>
  <CourseEditor :base="`/organizations/${org}/courses`" :course-id="course" @saved="saved" />
</template>
