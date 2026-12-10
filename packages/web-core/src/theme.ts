import { ref } from 'vue'

export type Theme = 'light' | 'dark'
const theme = ref<Theme>((localStorage.getItem('rg.theme') as Theme) || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'))

export function applyTheme(t: Theme = theme.value): void {
  theme.value = t
  localStorage.setItem('rg.theme', t)
  document.documentElement.dataset.theme = t
}

export function useTheme() {
  return { theme, toggle: () => applyTheme(theme.value === 'light' ? 'dark' : 'light') }
}
