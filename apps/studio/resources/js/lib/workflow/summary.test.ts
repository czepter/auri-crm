import { describe, expect, it } from 'vitest'
import type { WorkflowGraph, WorkflowNode } from './graph'
import { branchAnswer, summary } from './summary'

const t = (key: string) => key
const branch = { id: 'datum', type: 'branch', params: { match: 'all', rules: [{ condition: 'wish_date_known', is: true }] }, then: 'kalender', else: 'termin_klaeren' } as WorkflowNode

describe('branchAnswer', () => {
  it('answers yes or no by the step the run took next', () => {
    expect(branchAnswer(t, branch, 'kalender')).toBe('workflowEditor.run.yes')
    expect(branchAnswer(t, branch, 'termin_klaeren')).toBe('workflowEditor.run.no')
    expect(branchAnswer(t, branch, undefined)).toBe('')
    expect(branchAnswer(t, { id: 'ende', type: 'end', params: {} } as WorkflowNode, 'x')).toBe('')
  })
})

describe('summary', () => {
  it('names the yearly date a recurring wait counts to', () => {
    const wait = { id: 'vorher', type: 'wait', params: { kind: 'relative_date', amount: 7, unit: 'days', direction: 'before', anchor: 'recurring_date' }, next: 'ende' } as WorkflowNode
    const graph = { schema_version: 1, nodes: [{ id: 'start', type: 'trigger', params: { kind: 'yearly', anchor: 'wedding_date', filters: [] }, next: 'vorher' }, wait] } as WorkflowGraph
    const named = (key: string, values?: Record<string, unknown>) => (values ? `${key}(${Object.values(values).join('|')})` : key)

    expect(summary(named, wait, graph)).toBe('workflowEditor.span.before(workflowEditor.units.days(7)|workflowEditor.anchorsDative.wedding_date)')
    expect(summary(named, wait)).toBe('workflowEditor.span.before(workflowEditor.units.days(7)|workflowEditor.anchorsDative.recurring_date)')
  })
})
