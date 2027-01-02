// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { initTheme, resolveTheme, setThemeMode, useTheme } from './theme'

describe('theme', () => {
  let darkMatches = false
  let listeners: ((event: MediaQueryListEvent) => void)[] = []

  beforeEach(() => {
    darkMatches = false
    listeners = []
    localStorage.clear()
    document.documentElement.classList.remove('dark')
    vi.stubGlobal('matchMedia', () => ({
      get matches() {
        return darkMatches
      },
      addEventListener: (_type: string, cb: (event: MediaQueryListEvent) => void) => {
        listeners.push(cb)
      },
      removeEventListener: (_type: string, cb: (event: MediaQueryListEvent) => void) => {
        listeners = listeners.filter((fn) => fn !== cb)
      },
    }))
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('resolves explicit and system modes', () => {
    expect(resolveTheme('light', true)).toBe('light')
    expect(resolveTheme('dark', false)).toBe('dark')
    expect(resolveTheme('system', false)).toBe('light')
    expect(resolveTheme('system', true)).toBe('dark')
  })

  it('applies html.dark from system preference and reacts to OS changes', () => {
    darkMatches = true
    initTheme()
    expect(document.documentElement.classList.contains('dark')).toBe(true)
    expect(useTheme().resolved.value).toBe('dark')

    darkMatches = false
    listeners.forEach((fn) => fn({ matches: false } as MediaQueryListEvent))
    expect(document.documentElement.classList.contains('dark')).toBe(false)
    expect(useTheme().resolved.value).toBe('light')
  })

  it('persists explicit selection and ignores OS changes until reset to system', () => {
    initTheme()
    setThemeMode('dark')
    expect(localStorage.getItem('studio:theme')).toBe('dark')
    expect(document.documentElement.classList.contains('dark')).toBe(true)

    listeners.forEach((fn) => fn({ matches: false } as MediaQueryListEvent))
    expect(document.documentElement.classList.contains('dark')).toBe(true)

    setThemeMode('system')
    expect(localStorage.getItem('studio:theme')).toBeNull()
    expect(document.documentElement.classList.contains('dark')).toBe(false)
  })
})
