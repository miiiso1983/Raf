<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { get, patch, post } from '../api'
import { localized } from '../format'
import { useI18n } from '../i18n'
import { useAction } from '../resource'
import StatusChip from './StatusChip.vue'

type L = { ar: string; en?: string }
interface Lesson { kind: 'text' | 'video' | 'document'; title: L; body: L; video_url: string | null; duration_min: number | null }
interface Question { prompt: L; options: L[]; correct: number[] }

/**
 * Course editor shared by companies and platform staff (REQ-ACA-001). Draft courses only: a published course is
 * shown read-only. `base` is the courses collection path; `platform` adds the orientation/professional choice.
 */
const props = defineProps<{ base: string; courseId: string; platform?: boolean }>()
const emit = defineEmits<{ saved: [id: string] }>()
const { t, locale } = useI18n()
const action = useAction()
const status = ref('draft')
const stats = ref<{ enrolled: number; passed: number; average_score: number | null } | null>(null)
const f = reactive({ kind: 'professional', title: { ar: '', en: '' } as L, summary: { ar: '', en: '' } as L, passing_score: 70, estimated_minutes: 15,
  lessons: [] as Lesson[], questions: [] as Question[] })
const isNew = computed(() => props.courseId === 'new')
const editable = computed(() => isNew.value || status.value === 'draft')

function blankLesson(): Lesson { return { kind: 'text', title: { ar: '' }, body: { ar: '' }, video_url: null, duration_min: 5 } }
function blankQuestion(): Question { return { prompt: { ar: '' }, options: [{ ar: '' }, { ar: '' }], correct: [0] } }

async function load() {
  if (isNew.value) { f.lessons = [blankLesson()]; f.questions = [blankQuestion()]; return }
  const c = await get<any>(`${props.base}/${props.courseId}`)
  status.value = c.status
  stats.value = c.stats ?? null
  Object.assign(f, { kind: c.kind, title: c.title, summary: c.summary ?? { ar: '' }, passing_score: c.passing_score, estimated_minutes: c.estimated_minutes })
  f.lessons = c.lessons.map((l: any) => ({ kind: l.kind, title: l.title, body: l.body ?? { ar: '' }, video_url: l.video_url, duration_min: l.duration_min }))
  f.questions = c.questions.map((q: any) => ({ prompt: q.prompt, options: q.options, correct: q.correct ?? [] }))
}
watch(() => props.courseId, load, { immediate: true })

function toggleCorrect(q: Question, i: number) {
  q.correct = q.correct.includes(i) ? q.correct.filter((x) => x !== i) : [...q.correct, i].sort()
}
function payload() {
  const p: Record<string, unknown> = { title: f.title, summary: f.summary.ar ? f.summary : null, passing_score: f.passing_score, estimated_minutes: f.estimated_minutes,
    lessons: f.lessons.map((l) => ({ ...l, video_url: l.kind === 'video' ? l.video_url : null })), questions: f.questions }
  if (props.platform && isNew.value) p.kind = f.kind
  return p
}
async function save() {
  const r = await action.run(() => (isNew.value ? post<{ id: string }>(props.base, payload()) : patch<{ id: string }>(`${props.base}/${props.courseId}`, payload())), t('course.saved'))
  if (r) emit('saved', r.id)
}
async function setStatus(to: 'published' | 'archived') {
  const r = await action.run(() => post<{ status: string }>(`${props.base}/${props.courseId}/status`, { status: to }))
  if (r) status.value = r.status
}
</script>

<template>
  <form class="rg-stack" @submit.prevent="save">
    <div class="rg-toolbar">
      <h1>{{ isNew ? t('course.new') : localized(f.title, locale) }}</h1>
      <div class="rg-row">
        <StatusChip v-if="!isNew" :status="status" />
        <button v-if="!isNew && status === 'draft'" type="button" class="rg-btn rg-btn-secondary" data-testid="publish-course" :disabled="action.busy.value" @click="setStatus('published')">{{ t('course.publish') }}</button>
        <button v-if="!isNew && status === 'published'" type="button" class="rg-btn rg-btn-secondary" :disabled="action.busy.value" @click="setStatus('archived')">{{ t('course.archive') }}</button>
        <button v-if="editable" class="rg-btn rg-btn-primary" data-testid="save-course" :disabled="action.busy.value">{{ t('course.save_draft') }}</button>
      </div>
    </div>
    <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
    <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
    <p v-if="!editable" class="rg-banner rg-banner-warning">{{ t('course.draft_only') }}</p>
    <p v-if="stats" class="rg-muted rg-num">{{ t('course.stats', { e: stats.enrolled, p: stats.passed, s: stats.average_score ?? '—' }) }}</p>
    <fieldset :disabled="!editable" class="rg-stack" style="border: 0; padding: 0; margin: 0">
      <section class="rg-card">
        <div class="rg-grid">
          <div class="rg-field"><label for="ct">{{ t('course.name') }}</label><input id="ct" v-model="f.title.ar" class="rg-input" required maxlength="200" /></div>
          <div class="rg-field"><label for="cte">{{ t('course.name') }} (EN)</label><input id="cte" v-model="f.title.en" class="rg-input" dir="ltr" maxlength="200" /></div>
          <div v-if="platform" class="rg-field">
            <label for="ck">{{ t('course.kind') }}</label>
            <select id="ck" v-model="f.kind" class="rg-select" :disabled="!isNew">
              <option value="orientation">{{ t('course.kind.orientation') }}</option>
              <option value="professional">{{ t('course.kind.professional') }}</option>
            </select>
          </div>
          <div class="rg-field"><label for="cp">{{ t('course.passing') }}</label><input id="cp" v-model.number="f.passing_score" type="number" min="50" max="100" class="rg-input rg-num" /></div>
          <div class="rg-field"><label for="cm">{{ t('course.minutes') }}</label><input id="cm" v-model.number="f.estimated_minutes" type="number" min="1" max="600" class="rg-input rg-num" /></div>
        </div>
        <div class="rg-field"><label for="cs">{{ t('course.summary') }}</label><textarea id="cs" v-model="f.summary.ar" class="rg-textarea" maxlength="1000" /></div>
      </section>

      <section class="rg-card">
        <h2>{{ t('course.lessons') }}</h2>
        <fieldset v-for="(l, i) in f.lessons" :key="i" class="rg-editor-block">
          <legend>{{ t('course.lesson', { n: i + 1 }) }}</legend>
          <div class="rg-grid">
            <div class="rg-field"><label :for="`lt${i}`">{{ t('course.lesson_title') }}</label><input :id="`lt${i}`" v-model="l.title.ar" class="rg-input" required /></div>
            <div class="rg-field">
              <label :for="`lk${i}`">{{ t('course.lesson_kind') }}</label>
              <select :id="`lk${i}`" v-model="l.kind" class="rg-select"><option v-for="k in ['text', 'video', 'document']" :key="k" :value="k">{{ t(`course.lesson_kind.${k}`) }}</option></select>
            </div>
          </div>
          <div v-if="l.kind === 'video'" class="rg-field"><label :for="`lv${i}`">{{ t('course.lesson_video') }}</label><input :id="`lv${i}`" v-model="l.video_url" class="rg-input" dir="ltr" type="url" /></div>
          <div class="rg-field"><label :for="`lb${i}`">{{ t('course.lesson_body') }}</label><textarea :id="`lb${i}`" v-model="l.body.ar" class="rg-textarea" /></div>
          <button v-if="f.lessons.length > 1" type="button" class="rg-btn rg-btn-ghost" @click="f.lessons.splice(i, 1)">{{ t('course.remove') }}</button>
        </fieldset>
        <button type="button" class="rg-btn rg-btn-secondary" @click="f.lessons.push(blankLesson())">{{ t('course.add_lesson') }}</button>
      </section>

      <section class="rg-card">
        <h2>{{ t('course.questions') }}</h2>
        <fieldset v-for="(q, i) in f.questions" :key="i" class="rg-editor-block">
          <legend>{{ t('course.question', { n: i + 1 }) }}</legend>
          <div class="rg-field"><label :for="`qp${i}`">{{ t('course.prompt') }}</label><input :id="`qp${i}`" v-model="q.prompt.ar" class="rg-input" required /></div>
          <div v-for="(o, j) in q.options" :key="j" class="rg-row" style="flex-wrap: nowrap">
            <input v-model="o.ar" class="rg-input" :aria-label="t('course.option', { n: j + 1 })" :placeholder="t('course.option', { n: j + 1 })" required style="flex: 1; width: auto" />
            <label class="rg-row" style="gap: 4px; white-space: nowrap"><input type="checkbox" :checked="q.correct.includes(j)" @change="toggleCorrect(q, j)" />{{ t('course.correct') }}</label>
            <button v-if="q.options.length > 2" type="button" class="rg-btn rg-btn-ghost" :aria-label="t('course.remove')" @click="q.options.splice(j, 1); q.correct = q.correct.filter((x) => x !== j).map((x) => (x > j ? x - 1 : x))">✕</button>
          </div>
          <div class="rg-row" style="margin-block-start: 8px">
            <button v-if="q.options.length < 6" type="button" class="rg-btn rg-btn-ghost" @click="q.options.push({ ar: '' })">{{ t('course.add_option') }}</button>
            <button v-if="f.questions.length > 1" type="button" class="rg-btn rg-btn-ghost" @click="f.questions.splice(i, 1)">{{ t('course.remove') }}</button>
          </div>
        </fieldset>
        <button type="button" class="rg-btn rg-btn-secondary" @click="f.questions.push(blankQuestion())">{{ t('course.add_question') }}</button>
      </section>
    </fieldset>
  </form>
</template>
