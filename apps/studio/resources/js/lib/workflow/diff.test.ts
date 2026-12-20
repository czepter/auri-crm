import { expect, it } from 'vitest'
import { graphChanges } from './diff'
import type { WorkflowGraph } from './graph'

const graph = (nodes: unknown[]) => ({ schema_version: 1, nodes }) as WorkflowGraph

it('lists added, changed and removed blocks and ignores key order', () => {
  const from = graph([
    { id: 't', type: 'trigger', params: { kind: 'event', event: 'inquiry_received', filters: [] }, next: 'w' },
    { id: 'w', type: 'wait', params: { kind: 'duration', amount: 2, unit: 'days' }, next: 'e' },
    { id: 'n', type: 'action', params: { kind: 'note', text: 'alt' } },
    { id: 'e', type: 'end', params: {} },
  ])
  const to = graph([
    { next: 'w', params: { filters: [], event: 'inquiry_received', kind: 'event' }, type: 'trigger', id: 't' },
    { id: 'w', type: 'wait', params: { kind: 'duration', amount: 3, unit: 'days' }, next: 'm' },
    { id: 'm', type: 'action', params: { kind: 'task', title: 'Rückruf' }, next: 'e' },
    { id: 'e', type: 'end', params: {} },
  ])

  expect(graphChanges(from, to).map(({ change, node }) => `${change}:${node.id}`)).toEqual(['changed:w', 'added:m', 'removed:n'])
})
