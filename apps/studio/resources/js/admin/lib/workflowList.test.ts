import { describe, expect, it } from 'vitest'
import { relativeAgo, sortWorkflows, type WorkflowMode } from './workflowList'

const workflow = (name: string, mode: WorkflowMode, failed?: boolean) => ({ name, mode, lastRun: failed === undefined ? null : { at: '2026-01-01T00:00:00Z', failed, status: failed ? ('failed' as const) : ('done' as const), case: null } })

describe('sortWorkflows', () => {
  it('puts failed first, then active, then paused, each by name', () => {
    const sorted = sortWorkflows([
      workflow('Zahlung', 'paused'),
      workflow('Anfrage', 'off'),
      workflow('Galerie', 'draft'),
      workflow('Vertrag', 'automatic', false),
      workflow('Rechnung', 'paused', true),
      workflow('Angebot', 'draft', true),
    ])

    expect(sorted.map((w) => w.name)).toEqual(['Angebot', 'Rechnung', 'Galerie', 'Vertrag', 'Anfrage', 'Zahlung'])
  })
})

describe('relativeAgo', () => {
  const now = Date.parse('2026-06-10T12:00:00Z')

  it('writes hours and days short', () => {
    expect(relativeAgo('2026-06-10T10:00:00Z', now)).toBe('vor 2 Std.')
    expect(relativeAgo('2026-06-09T11:00:00Z', now)).toBe('vor 1 Tag')
  })

  it('has nothing to say under a minute', () => {
    expect(relativeAgo('2026-06-10T11:59:30Z', now)).toBeNull()
  })
})
