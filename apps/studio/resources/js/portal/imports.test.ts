import { describe, expect, it } from 'vitest'
import { portalMessages } from './locale'

const portalSources = import.meta.glob<string>(
  ['./**/*.{ts,vue}', '!./**/*.test.ts', '!./**/*.spec.ts', '!./**/*.stories.ts', '!./**/__stories__/**'],
  { query: '?raw', import: 'default', eager: true },
)

const sharedSources = import.meta.glob<string>(
  ['../{ui,lib}/**/*.{ts,vue}', '!../**/*.test.ts', '!../**/*.spec.ts', '!../**/*.stories.ts', '!../**/__stories__/**'],
  { query: '?raw', import: 'default', eager: true },
)

const ADMIN_SPECIFIER = String.raw`['"](?:@\/|(?:\.\.\/)+)admin\/`

export function hasAdminImport(source: string): boolean {
  return new RegExp(String.raw`\b(?:from|import)\s*\(?\s*${ADMIN_SPECIFIER}`).test(source)
}

export function hasRuntimeAdminImport(source: string): boolean {
  if (new RegExp(String.raw`\bimport\s*(?:\(\s*)?${ADMIN_SPECIFIER}`).test(source)) return true

  const pattern = new RegExp(
    String.raw`\b(?:import|export)\s+(type\s+)?([\w*{}\s,$]+?)\s+from\s*${ADMIN_SPECIFIER}`,
    'g',
  )

  for (const match of source.matchAll(pattern)) {
    if (match[1]) continue

    const clause = match[2]!.trim()
    if (clause.startsWith('{') && clause.endsWith('}')) {
      const specs = clause.slice(1, -1).split(',').map((s) => s.trim()).filter(Boolean)
      if (specs.length > 0 && specs.every((s) => /^type\s+/.test(s))) continue
    }

    return true
  }

  return false
}

describe('portal surface isolation', () => {
  it('imports nothing from the admin tree (neither @/admin/ nor relative ../admin/)', () => {
    const offenders = Object.entries(portalSources)
      .filter(([, source]) => hasAdminImport(source))
      .map(([file]) => file)

    expect(offenders).toEqual([])
  })

  it('keeps shared ui and lib modules free of runtime value imports from admin/', () => {
    const offenders = Object.entries(sharedSources)
      .filter(([, source]) => hasRuntimeAdminImport(source))
      .map(([file]) => file)

    expect(offenders).toEqual([])
  })

  it('detects alias, relative, inline-mixed and dynamic admin imports accurately', () => {
    expect(hasAdminImport("import x from '@/admin/foo'")).toBe(true)
    expect(hasAdminImport("import x from '../../admin/foo'")).toBe(true)
    expect(hasAdminImport("const m = () => import('../admin/foo')")).toBe(true)

    expect(hasRuntimeAdminImport("import { computed } from 'vue'\nimport type { SaveState } from '@/admin/lib/autosave'")).toBe(false)
    expect(hasRuntimeAdminImport("import { type SaveState } from '../admin/lib/autosave'")).toBe(false)
    expect(hasRuntimeAdminImport("import { type SaveState, autosave } from '@/admin/lib/autosave'")).toBe(true)
    expect(hasRuntimeAdminImport("import Foo from '../admin/Foo.vue'")).toBe(true)
    expect(hasRuntimeAdminImport("import '../admin/sideEffect'")).toBe(true)
    expect(hasRuntimeAdminImport("import('../../admin/foo')")).toBe(true)
  })

  it('includes every translation key referenced by portal sources in portalMessages', () => {
    const has = (key: string) =>
      key.split('.').reduce<unknown>((node, part) => (node as Record<string, unknown> | undefined)?.[part], portalMessages) !== undefined

    const missing = Object.entries(portalSources).flatMap(([file, source]) =>
      [...source.matchAll(/(?<![\w.])\$?t\(\s*(['"])([A-Za-z][\w-]*(?:\.[\w-]+)+)\1/g)]
        .filter(([, , key]) => !has(key!))
        .map(([, , key]) => `${file}: ${key}`),
    )

    expect(missing).toEqual([])
  })
})
