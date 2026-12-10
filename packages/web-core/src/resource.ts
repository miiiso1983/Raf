import { ref, shallowRef, type Ref } from 'vue'
import type { ApiError } from './api'

/** Loading / error / data triple for a single fetch, with reload. Every screen uses it so empty, loading and error states stay consistent. */
export function useResource<T>(fetcher: () => Promise<T>, immediate = true) {
  const data = shallowRef<T | null>(null) as Ref<T | null>
  const loading = ref(false)
  const error = shallowRef<ApiError | Error | null>(null)
  async function reload() {
    loading.value = true
    error.value = null
    try {
      data.value = await fetcher()
    } catch (e) {
      error.value = e as Error
    } finally {
      loading.value = false
    }
  }
  if (immediate) void reload()
  return { data, loading, error, reload }
}

/** Runs a mutation and exposes busy/error/notice for forms. */
export function useAction() {
  const busy = ref(false)
  const error = ref<ApiError | null>(null)
  const notice = ref('')
  async function run<T>(fn: () => Promise<T>, success?: string | ((r: T) => string)): Promise<T | undefined> {
    busy.value = true
    error.value = null
    notice.value = ''
    try {
      const r = await fn()
      if (success) notice.value = typeof success === 'function' ? success(r) : success
      return r
    } catch (e) {
      error.value = e as ApiError
      return undefined
    } finally {
      busy.value = false
    }
  }
  return { busy, error, notice, run }
}

/** First validation message for a field, if the last error carried one. */
export function fieldError(err: ApiError | null, field: string): string | undefined {
  return err?.errors?.[field]?.[0]
}
