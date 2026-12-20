import { expectedEdges, type EdgeName, type WorkflowGraph, type WorkflowNode } from './graph'
import type { ActionKind, Channel } from './registry'

type Edges = Partial<Record<EdgeName, string>>

export type BlockKind =
  | Exclude<ActionKind, 'message'>
  | 'message_mail'
  | 'message_whatsapp'
  | 'wait_duration'
  | 'wait_relative_date'
  | 'wait_event'
  | 'branch'
  | 'calendar'
  | 'end'

export type BlockGroup = 'contact' | 'message' | 'internal' | 'wait' | 'flow'

export const BLOCKS: readonly { kind: BlockKind; group: BlockGroup; channel?: Channel }[] = [
  { kind: 'set_status', group: 'contact' },
  { kind: 'release_questionnaire', group: 'contact' },
  { kind: 'message_mail', group: 'message', channel: 'mail' },
  { kind: 'message_whatsapp', group: 'message', channel: 'whatsapp' },
  { kind: 'manual_send', group: 'message' },
  { kind: 'note', group: 'internal' },
  { kind: 'task', group: 'internal' },
  { kind: 'notify_team', group: 'internal', channel: 'telegram' },
  { kind: 'wait_duration', group: 'wait' },
  { kind: 'wait_relative_date', group: 'wait' },
  { kind: 'wait_event', group: 'wait' },
  { kind: 'branch', group: 'flow' },
  { kind: 'calendar', group: 'flow' },
  { kind: 'end', group: 'flow' },
]

export function kindOf(node: WorkflowNode): BlockKind | 'trigger' {
  switch (node.type) {
    case 'trigger':
    case 'branch':
    case 'calendar':
    case 'end':
      return node.type
    case 'wait':
      return `wait_${node.params.kind}`
    default:
      return node.params.kind === 'message' && node.params.channel === 'whatsapp' ? 'message_whatsapp' : node.params.kind === 'message' ? 'message_mail' : node.params.kind
  }
}

export function edgesOf(node: WorkflowNode): EdgeName[] {
  return expectedEdges(node)
}

export function targetOf(node: WorkflowNode, edge: EdgeName): string | undefined {
  return (node as Edges)[edge]
}

export const nodeById = (graph: WorkflowGraph, id: string) => graph.nodes.find((n) => n.id === id)

/** The tree from the trigger down, each node once, the first branch before the second. */
export function walk(graph: WorkflowGraph): WorkflowNode[] {
  const start = graph.nodes.find((n) => n.type === 'trigger')
  const out: WorkflowNode[] = []
  const seen = new Set<string>()
  const visit = (node: WorkflowNode | undefined) => {
    if (!node || seen.has(node.id)) return
    seen.add(node.id)
    out.push(node)
    for (const edge of edgesOf(node)) {
      const target = targetOf(node, edge)
      if (target) visit(nodeById(graph, target))
    }
  }
  visit(start)
  return out
}

/** The first node in walk order that has an error; errors on nodes off the tree come last. */
export function firstErrorNodeId(graph: WorkflowGraph, errors: readonly { nodeId: string | null }[]): string | null {
  const ids = new Set(errors.map((e) => e.nodeId))
  return walk(graph).find((node) => ids.has(node.id))?.id ?? errors.find((e) => e.nodeId !== null)?.nodeId ?? null
}

export function parentOf(graph: WorkflowGraph, id: string): { node: WorkflowNode; edge: EdgeName } | null {
  for (const node of graph.nodes) {
    for (const edge of edgesOf(node)) {
      if (targetOf(node, edge) === id) return { node, edge }
    }
  }
  return null
}

/** The node and everything below it. */
export function subtreeSize(graph: WorkflowGraph, id: string): number {
  const node = nodeById(graph, id)
  if (!node) return 0
  return 1 + edgesOf(node).reduce((sum, edge) => sum + subtreeSize(graph, targetOf(node, edge) ?? ''), 0)
}

const subtreeIds = (graph: WorkflowGraph, id: string): string[] => {
  const node = nodeById(graph, id)
  return node ? [id, ...edgesOf(node).flatMap((edge) => subtreeIds(graph, targetOf(node, edge) ?? ''))] : []
}

function freeId(graph: WorkflowGraph, taken: string[] = []): string {
  const used = new Set([...graph.nodes.map((n) => n.id), ...taken])
  let n = Math.max(0, ...[...used].map((id) => /^n(\d+)$/.exec(id)?.[1]).filter((d) => d !== undefined).map(Number)) + 1
  while (used.has(`n${n}`)) n++
  return `n${n}`
}

export function newNode(kind: BlockKind, id: string): WorkflowNode {
  switch (kind) {
    case 'message_mail':
      return { id, type: 'action', params: { kind: 'message', channel: 'mail', subject: '', body: '', stop_on_reply: true } }
    case 'message_whatsapp':
      return { id, type: 'action', params: { kind: 'message', channel: 'whatsapp', body: '', stop_on_reply: true } }
    case 'manual_send':
      return { id, type: 'action', params: { kind: 'manual_send', channel: 'whatsapp', body: '' } }
    case 'task':
      return { id, type: 'action', params: { kind: 'task', title: '', due_in_days: 0 } }
    case 'note':
      return { id, type: 'action', params: { kind: 'note', text: '' } }
    case 'set_status':
      return { id, type: 'action', params: { kind: 'set_status', stage: '' } }
    case 'notify_team':
      return { id, type: 'action', params: { kind: 'notify_team', text: '' } }
    case 'release_questionnaire':
      return { id, type: 'action', params: { kind: 'release_questionnaire' } }
    case 'wait_duration':
      return { id, type: 'wait', params: { kind: 'duration', amount: 1, unit: 'days' } }
    case 'wait_relative_date':
      return { id, type: 'wait', params: { kind: 'relative_date', amount: 1, unit: 'days', direction: 'before', anchor: 'shoot_date' } }
    case 'wait_event':
      return { id, type: 'wait', params: { kind: 'event', event: 'customer_replied', timeout: { amount: 4, unit: 'days' } } }
    case 'branch':
      return { id, type: 'branch', params: { match: 'all', rules: [{ condition: 'customer_replied', is: true }] } }
    case 'calendar':
      return { id, type: 'calendar', params: {} }
    case 'end':
      return { id, type: 'end', params: {} }
  }
}

const setEdge = <T extends WorkflowNode>(node: T, edge: EdgeName, target: string | undefined): T => {
  const copy = JSON.parse(JSON.stringify(node)) as T & Edges
  if (target === undefined) delete copy[edge]
  else copy[edge] = target
  return copy
}

const withEdges = (node: WorkflowNode, targets: (string | undefined)[]): WorkflowNode =>
  edgesOf(node).reduce((acc, edge, i) => setEdge(acc, edge, targets[i]), node)

/** Edges of a freshly built node: the old target carries on, a second edge ends at once. */
function wire(graph: WorkflowGraph, node: WorkflowNode, targets: (string | undefined)[]): { nodes: WorkflowNode[]; node: WorkflowNode } {
  const edges = edgesOf(node)
  const extra: WorkflowNode[] = []
  const wired = edges.map((_, i) => {
    if (targets[i] !== undefined || edges.length < 2) return targets[i]
    const end = newNode('end', freeId(graph, [node.id, ...extra.map((n) => n.id)]))
    extra.push(end)
    return end.id
  })
  return { nodes: extra, node: withEdges(node, wired) }
}

export function canEndAt(graph: WorkflowGraph, parentId: string, edge: EdgeName): boolean {
  const parent = nodeById(graph, parentId)
  return !!parent && targetOf(parent, edge) === undefined
}

/** Puts a new block on the edge, between the parent and the step that followed. Returns the graph and the new id. */
export function insertAfter(graph: WorkflowGraph, parentId: string, edge: EdgeName, kind: BlockKind): { graph: WorkflowGraph; id: string } {
  const parent = nodeById(graph, parentId)
  if (!parent || !edgesOf(parent).includes(edge)) throw new Error(`Kante ${parentId}.${edge} gibt es nicht`)
  const old = targetOf(parent, edge)
  if (kind === 'end' && old !== undefined) throw new Error('Ende nur ohne Fortsetzung')

  const id = freeId(graph)
  const { nodes: extra, node } = wire(graph, newNode(kind, id), [old])
  const at = graph.nodes.findIndex((n) => n.id === parentId) + 1
  const nodes = graph.nodes.map((n) => (n.id === parentId ? setEdge(n, edge, id) : n))
  nodes.splice(at, 0, node, ...extra)
  return { graph: { ...graph, nodes }, id }
}

export function removeNode(graph: WorkflowGraph, id: string): WorkflowGraph {
  const node = nodeById(graph, id)
  const parent = parentOf(graph, id)
  if (!node || !parent || node.type === 'trigger') throw new Error('Dieser Schritt lässt sich nicht löschen')

  const edges = edgesOf(node)
  const gone = new Set(edges.length === 1 ? [id] : subtreeIds(graph, id))
  const next = edges.length === 1 ? targetOf(node, edges[0]!) : undefined
  return {
    ...graph,
    nodes: graph.nodes.filter((n) => !gone.has(n.id)).map((n) => (n.id === parent.node.id ? setEdge(n, parent.edge, next) : n)),
  }
}

/** Steps a replacement would drop: the second branch of a node that stops branching. */
export function replaceLoss(graph: WorkflowGraph, id: string, kind: BlockKind): number {
  const node = nodeById(graph, id)
  if (!node) return 0
  return edgesOf(node)
    .slice(edgesOf(newNode(kind, id)).length)
    .reduce((sum, edge) => sum + subtreeSize(graph, targetOf(node, edge) ?? ''), 0)
}

/**
 * The id stays. Edges carry over by position; a node that gains a second edge
 * ends it at once, one that loses it drops that branch, and an end replaces
 * only a step with nothing after it.
 */
export function replaceNode(graph: WorkflowGraph, id: string, kind: BlockKind): WorkflowGraph {
  const node = nodeById(graph, id)
  if (!node || node.type === 'trigger') throw new Error('Dieser Schritt lässt sich nicht ersetzen')

  const old = edgesOf(node).map((edge) => targetOf(node, edge))
  if (kind === 'end' && old.some((t) => t !== undefined)) throw new Error('Ende nur ohne Fortsetzung')

  const fresh = newNode(kind, id)
  const dropped = old.slice(edgesOf(fresh).length).flatMap((t) => (t ? subtreeIds(graph, t) : []))
  const { nodes: extra, node: wired } = wire(graph, fresh, old)
  return {
    ...graph,
    nodes: [...graph.nodes.filter((n) => !dropped.includes(n.id)).map((n) => (n.id === id ? wired : n)), ...extra],
  }
}

const EDGE_NAMES: EdgeName[] = ['next', 'then', 'else', 'on_event', 'on_timeout', 'free', 'booked', 'short_notice']

/** Steps a new set of params would drop: a wait that stops waiting for an event loses its timeout branch. */
export function paramsLoss(graph: WorkflowGraph, id: string, params: WorkflowNode['params']): number {
  const node = nodeById(graph, id)
  if (!node) return 0
  const kept = edgesOf({ ...node, params } as WorkflowNode).length
  return edgesOf(node)
    .slice(kept)
    .reduce((sum, edge) => sum + subtreeSize(graph, targetOf(node, edge) ?? ''), 0)
}

/**
 * Same node, other params. A wait that gains or loses its second edge is
 * rewired like replaceNode does it: edges carry over by position.
 */
export function setParams(graph: WorkflowGraph, id: string, params: WorkflowNode['params']): WorkflowGraph {
  const node = nodeById(graph, id)
  if (!node) throw new Error(`Schritt ${id} gibt es nicht`)

  const old = edgesOf(node).map((edge) => targetOf(node, edge))
  const bare = JSON.parse(JSON.stringify(node)) as WorkflowNode & Edges
  for (const edge of EDGE_NAMES) delete bare[edge]
  const fresh = { ...bare, params } as WorkflowNode

  const dropped = old.slice(edgesOf(fresh).length).flatMap((t) => (t ? subtreeIds(graph, t) : []))
  const { nodes: extra, node: wired } = wire(graph, fresh, old)
  return {
    ...graph,
    nodes: [...graph.nodes.filter((n) => !dropped.includes(n.id)).map((n) => (n.id === id ? wired : n)), ...extra],
  }
}

type WaitParams = Extract<WorkflowNode, { type: 'wait' }>['params']
type TriggerParams = Extract<WorkflowNode, { type: 'trigger' }>['params']

const DATE_UNITS = ['days', 'weeks', 'months']

/** The other kind of wait, carrying over the amount, unit and time that still make sense. */
export function waitAs(params: WaitParams, kind: WaitParams['kind']): WaitParams {
  if (params.kind === kind) return params
  const span = params.kind === 'event' ? (params.timeout ?? { amount: 4, unit: 'days' as const }) : { amount: params.amount, unit: params.unit }
  const time = params.kind === 'event' ? undefined : params.time
  const withTime = time ? { time } : {}
  if (kind === 'duration') return { kind, ...span, ...withTime }
  if (kind === 'relative_date') {
    return {
      kind,
      amount: span.amount,
      unit: DATE_UNITS.includes(span.unit) ? (span.unit as 'days' | 'weeks' | 'months') : 'days',
      direction: params.kind === 'relative_date' ? params.direction : 'before',
      anchor: 'shoot_date',
      ...withTime,
    }
  }
  return { kind, event: 'customer_replied', timeout: span }
}

/** The other kind of trigger; its filters stay. */
export function triggerAs(params: TriggerParams, kind: TriggerParams['kind']): TriggerParams {
  if (params.kind === kind) return params
  const filters = params.kind === 'schedule' ? [] : params.filters
  if (kind === 'event') return { kind, event: 'inquiry_received', filters }
  if (kind === 'yearly') return { kind, anchor: 'shoot_date', filters }
  return { kind, every: 'year' }
}

export interface History<T> {
  past: T[]
  present: T
  future: T[]
  /** What the last entry was typed into, so the next keystroke there amends it. */
  key?: string
}

const LIMIT = 100

export const createHistory = <T>(present: T): History<T> => ({ past: [], present, future: [] })

export const push = <T>(h: History<T>, next: T): History<T> => ({ past: [...h.past, h.present].slice(-LIMIT), present: next, future: [] })

/** Like push, but a run of edits under one key stays one entry. */
export const edit = <T>(h: History<T>, next: T, key: string): History<T> =>
  h.key === key ? { ...h, present: next, future: [] } : { ...push(h, next), key }

export const canUndo = <T>(h: History<T>) => h.past.length > 0

export const canRedo = <T>(h: History<T>) => h.future.length > 0

export const undo = <T>(h: History<T>): History<T> =>
  canUndo(h) ? { past: h.past.slice(0, -1), present: h.past.at(-1)!, future: [h.present, ...h.future] } : h

export const redo = <T>(h: History<T>): History<T> =>
  canRedo(h) ? { past: [...h.past, h.present], present: h.future[0]!, future: h.future.slice(1) } : h
