import { readonly, ref } from 'vue'

export type ThemeMode = 'system' | 'light' | 'dark'
export type ResolvedTheme = 'light' | 'dark'

const STORAGE_KEY = 'studio:theme'

const mode = ref<ThemeMode>('system')
const resolved = ref<ResolvedTheme>('light')

let mediaQuery: MediaQueryList | null = null
let mediaListener: ((event: MediaQueryListEvent) => void) | null = null

export function isThemeMode(value: unknown): value is ThemeMode {
  return value === 'system' || value === 'light' || value === 'dark'
}

export function resolveTheme(selected: ThemeMode, systemPrefersDark: boolean): ResolvedTheme {
  if (selected === 'system') return systemPrefersDark ? 'dark' : 'light'
  return selected
}

function systemPrefersDark(): boolean {
  if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return false
  return window.matchMedia('(prefers-color-scheme: dark)').matches
}

export function applyTheme(theme: ResolvedTheme): void {
  resolved.value = theme
  if (typeof document !== 'undefined') {
    document.documentElement.classList.toggle('dark', theme === 'dark')
  }
}

export function setThemeMode(next: ThemeMode): void {
  mode.value = next
  try {
    if (next === 'system') localStorage.removeItem(STORAGE_KEY)
    else localStorage.setItem(STORAGE_KEY, next)
  } catch {
    // Private browsing or disabled storage falls back to in-memory state.
  }
  applyTheme(resolveTheme(next, systemPrefersDark()))
}

export function initTheme(): void {
  let stored: string | null = null
  try {
    stored = localStorage.getItem(STORAGE_KEY)
  } catch {
    stored = null
  }
  mode.value = isThemeMode(stored) ? stored : 'system'
  applyTheme(resolveTheme(mode.value, systemPrefersDark()))

  if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return
  if (mediaQuery && mediaListener) {
    mediaQuery.removeEventListener('change', mediaListener)
  }
  mediaQuery = window.matchMedia('(prefers-color-scheme: dark)')
  mediaListener = (event: MediaQueryListEvent) => {
    if (mode.value === 'system') applyTheme(resolveTheme('system', event.matches))
  }
  mediaQuery.addEventListener('change', mediaListener)
}

export function useTheme() {
  return {
    mode: readonly(mode),
    resolved: readonly(resolved),
    setMode: setThemeMode,
  }
}
