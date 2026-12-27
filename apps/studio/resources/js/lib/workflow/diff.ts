import { kindOf } from './edit'
import type { WorkflowGraph, WorkflowNode } from './graph'

export type GraphChange = { change: 'added' | 'changed' | 'removed'; node: WorkflowNode }

// jsonb hands keys back in its own order, the template file in the author's.
const canonical = (value: unknown): unknown => {
  if (Array.isArray(value)) return value.map(canonical)
  if (value === null || typeof value !== 'object') return value

  return Object.fromEntries(Object.entries(value).sort(([a], [b]) => (a < b ? -1 : 1)).map(([key, inner]) => [key, canonical(inner)]))
}

const same = (a: unknown, b: unknown) => JSON.stringify(canonical(a)) === JSON.stringify(canonical(b))

export function graphChanges(from: WorkflowGraph, to: WorkflowGraph): GraphChange[] {
  const before = new Map(from.nodes.map((node) => [node.id, node]))
  const after = new Set(to.nodes.map((node) => node.id))

  return [
    ...to.nodes.flatMap((node): GraphChange[] => {
      const old = before.get(node.id)
      if (old === undefined) return [{ change: 'added', node }]

      return same(old, node) ? [] : [{ change: 'changed', node }]
    }),
    ...from.nodes.filter((node) => !after.has(node.id)).map((node): GraphChange => ({ change: 'removed', node })),
  ]
}

export type ChangeGroup = { change: GraphChange['change']; kind: ReturnType<typeof kindOf>; nodes: WorkflowNode[] }

const ORDER: GraphChange['change'][] = ['added', 'changed', 'removed']

/** One group per change and block kind, added before changed before removed. */
export function groupChanges(changes: GraphChange[]): ChangeGroup[] {
  const groups = new Map<string, ChangeGroup>()
  for (const { change, node } of changes) {
    const kind = kindOf(node)
    const key = `${change}-${kind}`
    groups.set(key, { change, kind, nodes: [...(groups.get(key)?.nodes ?? []), node] })
  }

  return [...groups.values()].sort((a, b) => ORDER.indexOf(a.change) - ORDER.indexOf(b.change))
}

// Twin of MessageAction::TYPED_GREETINGS; the sender strips these, so the diff must not show them.
const TYPED_GREETINGS = ['Hallo {Vorname},\n\n', 'Guten Tag {Vorname} {Nachname},\n\n']

export function withoutTypedGreeting(body: string): string {
  const greeting = TYPED_GREETINGS.find((g) => body.startsWith(g))

  return greeting === undefined ? body : body.slice(greeting.length)
}

/** Per line of `text`, whether it is missing from `other`; trimmed, empty lines never count. */
export function changedLines(text: string, other: string): boolean[] {
  const known = new Set(other.split('\n').map((line) => line.trim()))

  return text.split('\n').map((line) => line.trim() !== '' && !known.has(line.trim()))
}
