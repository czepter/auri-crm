import { describe, expect, it } from 'vitest'
import { logKind, logMatches, logReason, logResult, waitName } from './workflowLog'

const keys = new Set(['workflowLog.kind.task', 'workflowEditor.blocks.wait_relative_date', 'workflowEditor.blocks.release_questionnaire'])
const t = (key: string) => key
const te = (key: string) => keys.has(key)

describe('logKind', () => {
  it('names a wait by its block, not its raw kind', () => {
    expect(logKind(t, te, 'relative_date')).toBe('workflowEditor.blocks.wait_relative_date')
    expect(logKind(t, te, 'task')).toBe('workflowLog.kind.task')
    expect(logKind(t, te, 'release_questionnaire')).toBe('workflowEditor.blocks.release_questionnaire')
    expect(logKind(t, te, 'unknown')).toBe('unknown')
    expect(logKind(t, te, null)).toBeNull()
  })
})

describe('logResult', () => {
  it('says what a non-message action did instead of sent', () => {
    expect(logResult(t, 'sent', 'task')).toBe('workflowLog.resultKind.task')
    expect(logResult(t, 'sent', 'message')).toBe('workflowLog.result.sent')
    expect(logResult(t, 'sent', 'notify_team')).toBe('workflowLog.result.sent')
    expect(logResult(t, 'sent', 'manual_send')).toBe('workflowLog.result.sent')
    expect(logResult(t, 'skipped', 'task')).toBe('workflowLog.result.skipped')
  })
})

describe('logMatches', () => {
  it('keeps a created task out of the sent filter', () => {
    expect(logMatches('sent', 'sent', 'task')).toBe(false)
    expect(logMatches('sent', 'sent', 'message')).toBe(true)
    expect(logMatches('', 'sent', 'task')).toBe(true)
    expect(logMatches('skipped', 'skipped', 'task')).toBe(true)
  })
})

describe('waitName and logReason', () => {
  const named = (key: string, values?: Record<string, unknown>) => (values ? `${key}(${Object.values(values).join('|')})` : key)
  const wait = { kind: 'relative_date', amount: 6, unit: 'months', direction: 'before', anchor: 'shoot_date' }

  it('names a wait by its span and the missing date by its anchor', () => {
    expect(waitName(named, wait)).toBe('workflowLog.wait(workflowEditor.span.before(workflowEditor.units.months(6)|workflowEditor.anchorsDative.shoot_date))')
    expect(logReason(named, 'Datum fehlt', 'anchor_missing', wait)).toBe('workflowLog.anchorMissing(workflowEditor.anchors.shoot_date)')
    expect(logReason(named, 'Kein Empfänger', 'no_recipient', wait)).toBe('Kein Empfänger')
    expect(logReason(named, 'Datum fehlt', 'anchor_missing', null)).toBe('Datum fehlt')
  })
})
