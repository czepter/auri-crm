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
