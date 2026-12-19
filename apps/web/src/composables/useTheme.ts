import { ref } from 'vue'

export type ThemeMode = 'light' | 'dark'

const STORAGE_KEY = 'auditgate-theme'
const isDark = ref<boolean>(false)
let initialized = false

function applyDomTheme(dark: boolean): void {
  if (typeof document === 'undefined') return
  document.documentElement.classList.toggle('dark', dark)
}

export function useTheme() {
  if (!initialized && typeof window !== 'undefined') {
    const saved = window.localStorage.getItem(STORAGE_KEY) as ThemeMode | null
    if (saved === 'dark' || saved === 'light') {
      isDark.value = saved === 'dark'
    } else {
      isDark.value = window.matchMedia?.('(prefers-color-scheme: dark)').matches ?? false
    }
    applyDomTheme(isDark.value)
    initialized = true
  }

  function toggleTheme(): void {
    isDark.value = !isDark.value
    applyDomTheme(isDark.value)
    if (typeof window !== 'undefined') {
      window.localStorage.setItem(STORAGE_KEY, isDark.value ? 'dark' : 'light')
    }
  }

  return {
    isDark,
    toggleTheme,
  }
}
