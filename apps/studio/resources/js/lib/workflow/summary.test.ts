import { describe, expect, it } from 'vitest'
import type { WorkflowNode } from './graph'
import { branchAnswer } from './summary'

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
