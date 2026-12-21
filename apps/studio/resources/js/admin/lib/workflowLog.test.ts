import { describe, expect, it } from 'vitest'
import { logKind, logResult } from './workflowLog'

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
