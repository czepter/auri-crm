import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import {
  BLOCKS,
  canRedo,
  canUndo,
  createHistory,
  edit,
  firstErrorNodeId,
  insertAfter,
  kindOf,
  newNode,
  nodeById,
  paramsLoss,
  parentsOf,
  push,
  redo,
  removeNode,
  replaceLoss,
  replaceNode,
  setParams,
  subtreeSize,
  triggerAs,
  undo,
  waitAs,
  walk,
  withEmptyTexts,
} from './edit'
import type { WorkflowGraph } from './graph'
import { validate } from './validate'

const studio = { channels: ['mail', 'whatsapp', 'telegram'] as const, projectTypes: ['wedding'] }
const seed = (file: string): WorkflowGraph => JSON.parse(readFileSync(new URL(`../../../workflows/${file}`, import.meta.url), 'utf8')).graph

const buchung = () => seed('03-buchung.json')
const codes = (graph: WorkflowGraph) => validate(graph, studio).map((e) => e.code)

describe('insertAfter', () => {
  it('puts a linear step between parent and old target', () => {
    const { graph, id } = insertAfter(buchung(), 'danke', 'next', 'wait_duration')
    expect(nodeById(graph, 'danke')).toMatchObject({ next: id })
    expect(nodeById(graph, id)).toMatchObject({ type: 'wait', next: 'buchen' })
    expect(codes(graph)).toEqual([])
  })

  it('moves the old target under then and ends else', () => {
    const { graph, id } = insertAfter(buchung(), 'danke', 'next', 'branch')
    const branch = nodeById(graph, id) as Extract<WorkflowGraph['nodes'][number], { type: 'branch' }>
    expect(branch.then).toBe('buchen')
    expect(nodeById(graph, branch.else!)?.type).toBe('end')
    expect(codes(graph)).toEqual([])
  })

  it('moves the old target under on_event and ends on_timeout', () => {
    const { graph, id } = insertAfter(buchung(), 'danke', 'next', 'wait_event')
    expect(nodeById(graph, id)).toMatchObject({ on_event: 'buchen' })
    expect(nodeById(graph, (nodeById(graph, id) as { on_timeout: string }).on_timeout)?.type).toBe('end')
  })

  it('moves the old target under free and ends booked and short notice', () => {
    const { graph, id } = insertAfter(buchung(), 'danke', 'next', 'calendar')
    const check = nodeById(graph, id) as { free: string; booked: string; short_notice: string }
    expect(check.free).toBe('buchen')
    expect([nodeById(graph, check.booked)?.type, nodeById(graph, check.short_notice)?.type]).toEqual(['end', 'end'])
    expect(codes(graph)).toEqual([])
  })

  it('fills both edges of a branch on an open edge', () => {
    const { graph, id } = insertAfter(removeNode(buchung(), 'kontakt'), 'halbes_jahr', 'next', 'branch')
    const branch = nodeById(graph, id) as { then: string; else: string }
    expect([nodeById(graph, branch.then)?.type, nodeById(graph, branch.else)?.type]).toEqual(['end', 'end'])
  })

  it('offers an end only where nothing follows, and numbers ids past the highest', () => {
    expect(() => insertAfter(buchung(), 'danke', 'next', 'end')).toThrow()
    const once = insertAfter(buchung(), 'danke', 'next', 'note')
    const twice = insertAfter(once.graph, 'danke', 'next', 'note')
    expect([once.id, twice.id]).toEqual(['n1', 'n2'])
  })

  it('never mutates its input', () => {
    const input = buchung()
    const before = JSON.stringify(input)
    insertAfter(input, 'danke', 'next', 'branch')
    expect(JSON.stringify(input)).toBe(before)
  })

  it('leaves a new block with empty texts for validate to flag', () => {
    const { graph } = insertAfter(buchung(), 'danke', 'next', 'message_mail')
    expect(codes(graph)).toContain('field_required')
  })
})

describe('removeNode', () => {
  it('reconnects the parent to the single continuation', () => {
    const graph = removeNode(buchung(), 'buchen')
    expect(nodeById(graph, 'danke')).toMatchObject({ next: 'vertrag' })
    expect(nodeById(graph, 'buchen')).toBeUndefined()
    expect(codes(graph)).toEqual([])
  })

  it('drops both subtrees of a branching node and leaves the parent edge open', () => {
    const graph = removeNode(buchung(), 'kontakt')
    expect(graph.nodes.map((n) => n.id)).toEqual(['start', 'danke', 'buchen', 'vertrag', 'halbes_jahr'])
    expect(nodeById(graph, 'halbes_jahr')).not.toHaveProperty('next')
    expect(validate(graph, studio).map((e) => [e.code, e.nodeId, e.field])).toEqual([['path_not_ending', 'halbes_jahr', 'next']])
  })

  it('counts the steps a delete would take', () => {
    expect(subtreeSize(buchung(), 'kontakt')).toBe(5)
    expect(subtreeSize(buchung(), 'buchen')).toBe(8)
  })

  it('refuses the trigger', () => {
    expect(() => removeNode(buchung(), 'start')).toThrow()
  })

  it('opens the edge above a removed end', () => {
    const graph = removeNode(buchung(), 'gemeldet')
    expect(nodeById(graph, 'melden')).not.toHaveProperty('next')
  })
})

const merging = (): WorkflowGraph => ({
  schema_version: 1,
  nodes: [
    { id: 'start', type: 'trigger', params: { kind: 'event', event: 'inquiry_received', filters: [] }, next: 'b' },
    { id: 'b', type: 'branch', params: { match: 'all', rules: [{ condition: 'customer_replied', is: true }] }, then: 'x', else: 'y' },
    { id: 'x', type: 'action', params: { kind: 'note', text: 'x' }, next: 'join' },
    { id: 'y', type: 'action', params: { kind: 'note', text: 'y' }, next: 'join' },
    { id: 'join', type: 'action', params: { kind: 'note', text: 'join' }, next: 'ende' },
    { id: 'ende', type: 'end', params: {} },
  ],
})

describe('merging branches', () => {
  it('is valid and walks the join once, after both branches', () => {
    expect(codes(merging())).toEqual([])
    expect(walk(merging()).map((n) => n.id)).toEqual(['start', 'b', 'x', 'y', 'join', 'ende'])
  })

  it('reconnects every parent of a removed node to its successor', () => {
    const graph = removeNode(merging(), 'join')
    expect(nodeById(graph, 'x')).toMatchObject({ next: 'ende' })
    expect(nodeById(graph, 'y')).toMatchObject({ next: 'ende' })
    expect(codes(graph)).toEqual([])
  })

  it('keeps the shared join when a branch goes', () => {
    expect(subtreeSize(merging(), 'x')).toBe(1)
    expect(subtreeSize(merging(), 'b')).toBe(5)
    const graph = removeNode(merging(), 'b')
    expect(graph.nodes.map((n) => n.id)).toEqual(['start'])
    expect(replaceLoss(merging(), 'b', 'note')).toBe(1)
    expect(replaceNode(merging(), 'b', 'note').nodes.map((n) => n.id)).toEqual(['start', 'b', 'x', 'join', 'ende'])
  })

  it('inserts on one edge into the join only', () => {
    const { graph, id } = insertAfter(merging(), 'x', 'next', 'note')
    expect(nodeById(graph, 'x')).toMatchObject({ next: id })
    expect(nodeById(graph, id)).toMatchObject({ next: 'join' })
    expect(nodeById(graph, 'y')).toMatchObject({ next: 'join' })
  })
})

describe('replaceNode', () => {
  it('keeps id and edge when the edge set matches', () => {
    const graph = replaceNode(buchung(), 'danke', 'task')
    expect(nodeById(graph, 'danke')).toMatchObject({ type: 'action', params: { kind: 'task' }, next: 'buchen' })
    expect(kindOf(nodeById(graph, 'danke')!)).toBe('task')
  })

  it('turns a step into a branch that keeps the continuation under then', () => {
    const graph = replaceNode(buchung(), 'danke', 'branch')
    const branch = nodeById(graph, 'danke') as { then: string; else: string }
    expect(branch.then).toBe('buchen')
    expect(nodeById(graph, branch.else)?.type).toBe('end')
    expect(codes(graph)).toEqual([])
  })

  it('swaps branch for wait-event keeping both subtrees', () => {
    const graph = replaceNode(buchung(), 'kontakt', 'wait_event')
    expect(nodeById(graph, 'kontakt')).toMatchObject({ on_event: 'melden', on_timeout: 'lebenszeichen' })
    expect(replaceLoss(buchung(), 'kontakt', 'wait_event')).toBe(0)
  })

  it('drops the second branch when a branch becomes a plain step', () => {
    expect(replaceLoss(buchung(), 'kontakt', 'note')).toBe(2)
    const graph = replaceNode(buchung(), 'kontakt', 'note')
    expect(nodeById(graph, 'kontakt')).toMatchObject({ next: 'melden' })
    expect(nodeById(graph, 'lebenszeichen')).toBeUndefined()
    expect(nodeById(graph, 'ende')).toBeUndefined()
  })

  it('turns an end into any block and only a last step into an end', () => {
    const graph = replaceNode(buchung(), 'gemeldet', 'note')
    expect(nodeById(graph, 'gemeldet')?.type).toBe('action')
    expect(() => replaceNode(buchung(), 'danke', 'end')).toThrow()
    expect(nodeById(replaceNode(buchung(), 'gemeldet', 'end'), 'gemeldet')?.type).toBe('end')
  })

  it('refuses the trigger', () => {
    expect(() => replaceNode(buchung(), 'start', 'note')).toThrow()
  })
})

describe('structure', () => {
  it('walks the tree in reading order and finds parents', () => {
    expect(walk(buchung()).map((n) => n.id)).toEqual(['start', 'danke', 'buchen', 'vertrag', 'halbes_jahr', 'kontakt', 'melden', 'gemeldet', 'lebenszeichen', 'ende'])
    expect(parentsOf(buchung(), 'lebenszeichen')).toMatchObject([{ edge: 'else', node: { id: 'kontakt' } }])
    expect(parentsOf(buchung(), 'start')).toEqual([])
  })

  it('builds every block into a node whose kind it reports', () => {
    for (const { kind } of BLOCKS) expect(kindOf(newNode(kind, 'x'))).toBe(kind)
  })

  it('keeps every seed valid after inserting and removing a step', () => {
    for (const file of ['01-anfrage.json', '02-angebot.json', '08-zahlungen.json', '10-hochzeitstag.json']) {
      const graph = seed(file)
      const first = graph.nodes.find((n) => n.type === 'trigger')!
      const { graph: inserted, id } = insertAfter(graph, first.id, 'next', 'wait_duration')
      expect(validate(inserted, studio), file).toEqual([])
      expect(removeNode(inserted, id)).toEqual(graph)
    }
  })
})

describe('history', () => {
  it('undoes and redoes, and a new change clears redo', () => {
    let h = createHistory('a')
    h = push(push(h, 'b'), 'c')
    expect([canUndo(h), canRedo(h)]).toEqual([true, false])
    h = undo(undo(h))
    expect(h.present).toBe('a')
    expect(canUndo(h)).toBe(false)
    h = redo(h)
    expect(h.present).toBe('b')
    h = push(h, 'd')
    expect(canRedo(h)).toBe(false)
    expect(undo(h).present).toBe('b')
  })

  it('caps its past', () => {
    let h = createHistory(0)
    for (let i = 1; i <= 150; i++) h = push(h, i)
    expect(h.past).toHaveLength(100)
  })
})

describe('setParams', () => {
  const wait = (graph: WorkflowGraph, id: string) => nodeById(graph, id) as Extract<WorkflowGraph['nodes'][number], { type: 'wait' }> & Record<string, string>

  it('swaps a duration for an event wait and ends the timeout branch', () => {
    const { graph, id } = insertAfter(buchung(), 'danke', 'next', 'wait_duration')
    const next = setParams(graph, id, waitAs(wait(graph, id).params, 'event'))
    const node = wait(next, id)
    expect(node.on_event).toBe('buchen')
    expect(nodeById(next, node.on_timeout!)?.type).toBe('end')
    expect(node.next).toBeUndefined()
    expect(codes(next)).toEqual([])
  })

  it('drops the timeout branch when the wait stops waiting for an event', () => {
    const { graph, id } = insertAfter(buchung(), 'danke', 'next', 'wait_event')
    const params = waitAs(wait(graph, id).params, 'duration')
    expect(paramsLoss(graph, id, params)).toBe(1)
    const next = setParams(graph, id, params)
    expect(wait(next, id)).toMatchObject({ next: 'buchen' })
    expect(next.nodes.length).toBe(graph.nodes.length - 1)
    expect(codes(next)).toEqual([])
  })

  it('keeps the edges when only a value changes', () => {
    const { graph, id } = insertAfter(buchung(), 'danke', 'next', 'wait_duration')
    const next = setParams(graph, id, { kind: 'duration', amount: 3, unit: 'weeks' })
    expect(wait(next, id)).toMatchObject({ params: { amount: 3, unit: 'weeks' }, next: 'buchen' })
    expect(next.nodes.length).toBe(graph.nodes.length)
  })

  it('carries amount, time and a valid unit across wait kinds', () => {
    expect(waitAs({ kind: 'duration', amount: 2, unit: 'hours', time: '09:00' }, 'relative_date')).toMatchObject({ amount: 2, unit: 'days', direction: 'before', time: '09:00' })
    expect(waitAs({ kind: 'relative_date', amount: 2, unit: 'weeks', direction: 'after', anchor: 'delivered' }, 'duration')).toEqual({ kind: 'duration', amount: 2, unit: 'weeks' })
    expect(waitAs({ kind: 'duration', amount: 3, unit: 'days' }, 'event')).toMatchObject({ kind: 'event', timeout: { amount: 3, unit: 'days' } })
  })

  it('keeps trigger filters across kinds', () => {
    const filters = [{ condition: 'first_occurrence' as const, is: true }]
    expect(triggerAs({ kind: 'event', event: 'quote_sent', filters }, 'yearly')).toEqual({ kind: 'yearly', anchor: 'shoot_date', filters })
  })
})

describe('edit', () => {
  it('amends one entry while the same key is typed into', () => {
    let h = createHistory(0)
    h = edit(h, 1, 'a')
    h = edit(h, 2, 'a')
    expect(h.past).toEqual([0])
    h = edit(h, 3, 'b')
    expect(h.past).toEqual([0, 2])
    expect(undo(undo(h)).present).toBe(0)
  })

  it('starts a new entry after undo or another push', () => {
    let h = edit(edit(createHistory(0), 1, 'a'), 2, 'a')
    h = push(h, 5)
    h = edit(h, 6, 'a')
    expect(h.past).toEqual([0, 2, 5])
    expect(undo(h).present).toBe(5)
    expect(edit(undo(h), 7, 'a').past).toEqual([0, 2, 5])
  })
})

describe('firstErrorNodeId', () => {
  it('picks the error that comes first on the canvas, not in the list', () => {
    const graph = buchung()
    const order = walk(graph).map((n) => n.id)
    const errors = [{ nodeId: order[3]! }, { nodeId: null }, { nodeId: order[1]! }]
    expect(firstErrorNodeId(graph, errors)).toBe(order[1])
  })

  it('has nothing to jump to without a node error', () => {
    expect(firstErrorNodeId(buchung(), [{ nodeId: null }])).toBeNull()
    expect(firstErrorNodeId(buchung(), [])).toBeNull()
  })
})

describe('withEmptyTexts', () => {
  it('reads a text the server stored as null as empty, still missing', () => {
    const stored = {
      schema_version: 1,
      nodes: [
        { id: 'start', type: 'trigger', params: { kind: 'event', event: 'inquiry_received', filters: [] }, next: 'notiz' },
        { id: 'notiz', type: 'action', params: { kind: 'note', text: null }, next: 'team' },
        { id: 'team', type: 'action', params: { kind: 'notify_team', text: null }, next: 'aufgabe' },
        { id: 'aufgabe', type: 'action', params: { kind: 'task', title: null, due_in_days: 0, assignee: null }, next: 'ende' },
        { id: 'ende', type: 'end', params: {} },
      ],
    } as unknown as WorkflowGraph
    const graph = withEmptyTexts(stored)
    expect(graph.nodes.map((n) => n.params)).toEqual([
      stored.nodes[0]!.params,
      { kind: 'note', text: '' },
      { kind: 'notify_team', text: '' },
      { kind: 'task', title: '', due_in_days: 0, assignee: '' },
      {},
    ])
    expect(validate(graph, studio).filter((e) => e.code === 'field_required').map((e) => e.nodeId)).toEqual(['notiz', 'team', 'aufgabe'])
  })
})
