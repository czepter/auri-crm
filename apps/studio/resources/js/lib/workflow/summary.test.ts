import { describe, expect, it } from 'vitest'
import { insertAfter, nodeById } from './edit'
import type { WorkflowGraph, WorkflowNode } from './graph'
import { branchAnswer, resultText, stepPath, summary } from './summary'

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

  it('shows a dash for an emptied amount, in the plural', () => {
    const wait = { id: 'warten', type: 'wait', params: { kind: 'duration', amount: null, unit: 'days' }, next: 'ende' } as unknown as WorkflowNode
    const named = (key: string, values?: Record<string, unknown>, plural?: number) => `${key}(${values?.n}|${plural})`

    expect(summary(named, wait)).toContain('workflowEditor.units.days(–|2)')
  })
})

it('names the branches above a step', () => {
  const start: WorkflowGraph = {
    schema_version: 1,
    nodes: [{ id: 'start', type: 'trigger', params: { kind: 'event', event: 'inquiry_received', filters: [] } }],
  }
  const branched = insertAfter(start, 'start', 'next', 'branch')
  const { graph, id } = insertAfter(branched.graph, branched.id, 'else', 'message_mail')
  expect(nodeById(graph, id)?.type).toBe('action')
  expect(stepPath(t, graph, id)).toEqual(['workflowEditor.else', 'workflowEditor.blocks.message_mail'])
  expect(stepPath(t, graph, 'start')).toHaveLength(1)
})

describe('resultText', () => {
  const action = (kind: string) => ({ id: 'a', type: 'action', params: { kind } }) as WorkflowNode

  it('names what a non-message action would do', () => {
    expect(resultText(t, action('task'), 'draft')).toBe('workflowEditor.run.resultKind.task')
    expect(resultText(t, action('note'), 'sent')).toBe('workflowEditor.run.resultKind.note')
    expect(resultText(t, action('message'), 'draft')).toBe('workflowEditor.run.result.draft')
    expect(resultText(t, action('task'), 'skipped')).toBe('workflowEditor.run.result.skipped')
    expect(resultText(t, undefined, 'sent')).toBe('workflowEditor.run.result.sent')
  })
})
