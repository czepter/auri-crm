import { expect, it } from 'vitest'
import { blockTitle } from './summary'
import type { WorkflowNode } from './graph'

const t = (key: string) => key

it('titles a branch on the requested date as the calendar check', () => {
  const branch = (condition: string) => ({ id: 'b', type: 'branch', params: { match: 'all', rules: [{ condition, is: true }] }, then: 'x', else: 'y' }) as unknown as WorkflowNode

  expect(blockTitle(t, branch('calendar_free'))).toBe('workflowEditor.calendarCheck')
  expect(blockTitle(t, branch('quote_accepted'))).toBe('workflowEditor.blocks.branch')
})
