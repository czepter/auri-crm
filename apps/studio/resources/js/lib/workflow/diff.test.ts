import { expect, it } from 'vitest'
import { changedLines, graphChanges, groupChanges, withoutTypedGreeting } from './diff'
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

it('groups changes by kind, added before changed before removed, one node per group staying a line', () => {
  const mail = (id: string) => ({ id, type: 'action', params: { kind: 'message', channel: 'mail', subject: '', body: '' } })
  const note = { id: 'n', type: 'action', params: { kind: 'note', text: 'x' } }
  const groups = groupChanges([
    { change: 'removed', node: mail('a') },
    { change: 'removed', node: mail('b') },
    { change: 'changed', node: note },
    { change: 'added', node: mail('c') },
    { change: 'removed', node: mail('d') },
  ] as Parameters<typeof groupChanges>[0])

  expect(groups.map(({ change, kind, nodes }) => [change, kind, nodes.map((n) => n.id)])).toEqual([
    ['added', 'message_mail', ['c']],
    ['changed', 'note', ['n']],
    ['removed', 'message_mail', ['a', 'b', 'd']],
  ])
})

it('marks the lines missing from the other text and skips empty ones', () => {
  expect(changedLines('Hallo\n\n  Neu  \nBis bald', 'Hallo\nAlt\nBis bald')).toEqual([false, false, true, false])
})

it('strips only the two typed greetings at the start of a body', () => {
  expect(withoutTypedGreeting('Hallo {Vorname},\n\nText')).toBe('Text')
  expect(withoutTypedGreeting('Guten Tag {Vorname} {Nachname},\n\nText')).toBe('Text')
  expect(withoutTypedGreeting('Liebe {Vorname},\n\nText')).toBe('Liebe {Vorname},\n\nText')
  expect(withoutTypedGreeting('Text\nHallo {Vorname},\n\nMehr')).toBe('Text\nHallo {Vorname},\n\nMehr')
})
