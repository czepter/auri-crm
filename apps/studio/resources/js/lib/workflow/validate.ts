import type { core } from 'zod'
import { expectedEdges, workflowGraphSchema, type EdgeName, type WorkflowGraph, type WorkflowNode } from './graph'
import {
  ACTIONS,
  MAX_WAIT,
  PLACEHOLDERS,
  type ActionKind,
  type Channel,
  type Condition,
  type Placeholder,
} from './registry'

export interface StudioContext {
  channels: readonly Channel[]
  projectTypes: readonly string[]
}

export const ERROR_CODES = [
  'invalid_shape',
  'field_required',
  'action_unknown',
  'condition_unknown',
  'duplicate_id',
  'trigger_missing',
  'trigger_multiple',
  'edge_target_unknown',
  'edge_unexpected',
  'cycle',
  'unreachable',
  'path_not_ending',
  'placeholder_unknown',
  'placeholder_not_allowed',
  'condition_value_unknown',
  'wait_limit_missing',
  'wait_too_long',
  'channel_unavailable',
] as const
export type ErrorCode = (typeof ERROR_CODES)[number]

export interface ValidationError {
  nodeId: string | null
  code: ErrorCode
  message: string
  field?: string
}

const ALL_EDGES: EdgeName[] = ['next', 'then', 'else', 'on_event', 'on_timeout', 'free', 'booked', 'short_notice']

export function validate(input: unknown, studio: StudioContext): ValidationError[] {
  const parsed = workflowGraphSchema.safeParse(input, { reportInput: true })
  if (!parsed.success) {
    return parsed.error.issues.map((issue) => fromIssue(issue, input))
  }

  return [...structureErrors(parsed.data), ...parsed.data.nodes.flatMap((node) => nodeErrors(node, studio))]
}

const AMOUNT = 'Bitte eine Anzahl eingeben.'

function fromIssue(issue: core.$ZodIssue, input: unknown): ValidationError {
  const [root, index, ...rest] = issue.path
  const rawNode = root === 'nodes' && typeof index === 'number' ? (input as WorkflowGraph).nodes[index] : null
  const nodeId = typeof rawNode?.id === 'string' ? rawNode.id : null
  const field = rest.join('.') || undefined

  if (issue.code === 'invalid_union' && issue.discriminator === 'condition') {
    return { nodeId, code: 'condition_unknown', field, message: 'Unbekannte Bedingung.' }
  }
  if (issue.code === 'invalid_union' && issue.discriminator === 'kind' && rawNode?.type === 'action') {
    return { nodeId, code: 'action_unknown', field, message: 'Unbekannte Aktion.' }
  }
  const empty = issue.input === undefined || issue.input === null || (issue.code === 'too_small' && issue.origin === 'string')
  if (empty && field) {
    return required(nodeId, field)
  }
  const last = field?.split('.').at(-1)
  const message = last === 'amount' ? AMOUNT : last ? `Ungültige Angabe in „${last}“.` : 'Ungültige Angabe.'
  return { nodeId, code: 'invalid_shape', field, message }
}

function required(nodeId: string | null, field: string): ValidationError {
  const last = field.split('.').at(-1)
  return { nodeId, code: 'field_required', field, message: last === 'amount' ? AMOUNT : `Pflichtfeld „${last}“ fehlt.` }
}

function structureErrors(graph: WorkflowGraph): ValidationError[] {
  const errors: ValidationError[] = []
  const byId = new Map<string, WorkflowNode>()
  for (const node of graph.nodes) {
    if (byId.has(node.id)) {
      errors.push({ nodeId: node.id, code: 'duplicate_id', message: 'Die ID kommt mehrfach vor.' })
    }
    byId.set(node.id, node)
  }

  const triggers = graph.nodes.filter((n) => n.type === 'trigger')
  if (triggers.length === 0) {
    errors.push({ nodeId: null, code: 'trigger_missing', message: 'Der Workflow braucht einen Auslöser.' })
  }
  for (const extra of triggers.slice(1)) {
    errors.push({ nodeId: extra.id, code: 'trigger_multiple', message: 'Nur ein Auslöser ist erlaubt.' })
  }

  for (const node of graph.nodes) {
    const expected = expectedEdges(node)
    for (const edge of ALL_EDGES) {
      const target = (node as Partial<Record<EdgeName, string>>)[edge]
      if (target === undefined) continue
      if (!expected.includes(edge)) {
        errors.push({ nodeId: node.id, code: 'edge_unexpected', field: edge, message: `„${edge}“ passt nicht zu diesem Schritt.` })
      } else if (!byId.has(target)) {
        errors.push({ nodeId: node.id, code: 'edge_target_unknown', field: edge, message: `„${edge}“ zeigt auf einen Schritt, den es nicht gibt.` })
      }
    }
  }

  if (triggers.length === 0) return errors

  const reached = new Set<string>()
  const onPath = new Set<string>()
  const walk = (node: WorkflowNode) => {
    if (onPath.has(node.id)) {
      errors.push({ nodeId: node.id, code: 'cycle', message: 'Der Ablauf führt im Kreis.' })
      return
    }
    if (reached.has(node.id)) return
    reached.add(node.id)
    onPath.add(node.id)
    const edges = node as Partial<Record<EdgeName, string>>
    const missing = expectedEdges(node).filter((edge) => !edges[edge] || !byId.has(edges[edge]))
    if (missing.length > 0) {
      errors.push({ nodeId: node.id, code: 'path_not_ending', field: missing[0], message: 'Dieser Zweig endet nicht. Füge „Ende“ hinzu.' })
    }
    for (const edge of expectedEdges(node)) {
      const next = edges[edge] ? byId.get(edges[edge]) : undefined
      if (next) walk(next)
    }
    onPath.delete(node.id)
  }
  walk(triggers[0])

  for (const node of byId.values()) {
    if (!reached.has(node.id)) {
      errors.push({ nodeId: node.id, code: 'unreachable', message: 'Dieser Schritt wird nie erreicht.' })
    }
  }
  return errors
}

function nodeErrors(node: WorkflowNode, studio: StudioContext): ValidationError[] {
  switch (node.type) {
    case 'trigger':
      return node.params.kind === 'schedule' ? [] : conditionErrors(node.id, node.params.filters, studio)
    case 'branch':
      return conditionErrors(node.id, node.params.rules, studio)
    case 'wait':
      return waitErrors(node)
    case 'action':
      return actionErrors(node.id, node.params, studio)
    default:
      return []
  }
}

function conditionErrors(nodeId: string, conditions: Condition[], studio: StudioContext): ValidationError[] {
  return conditions.flatMap((c) =>
    c.condition === 'project_type'
      ? c.values
          .filter((v) => !studio.projectTypes.includes(v))
          .map((v) => ({ nodeId, code: 'condition_value_unknown' as const, message: `Projekttyp „${v}“ gibt es im Studio nicht.` }))
      : [],
  )
}

function waitErrors(node: Extract<WorkflowNode, { type: 'wait' }>): ValidationError[] {
  const p = node.params
  if (p.kind === 'event' && !p.timeout) {
    return [{ nodeId: node.id, code: 'wait_limit_missing', field: 'params.timeout', message: 'Warten auf ein Ereignis braucht ein Zeitlimit.' }]
  }
  const span = p.kind === 'event' ? p.timeout! : p
  if (span.amount > MAX_WAIT[span.unit]) {
    return [{ nodeId: node.id, code: 'wait_too_long', message: 'Höchstens ein Jahr warten.' }]
  }
  return []
}

function actionErrors(
  nodeId: string,
  params: Extract<WorkflowNode, { type: 'action' }>['params'],
  studio: StudioContext,
): ValidationError[] {
  const errors: ValidationError[] = []
  const definition = ACTIONS[params.kind as ActionKind] as {
    placeholders: readonly Placeholder[]
    textFields: readonly string[]
    channel?: (p: typeof params) => Channel
    missing?: (p: typeof params) => string[]
  }

  for (const field of definition.missing?.(params) ?? []) {
    errors.push(required(nodeId, `params.${field}`))
  }

  const channel = definition.channel?.(params)
  if (channel && !studio.channels.includes(channel)) {
    errors.push({ nodeId, code: 'channel_unavailable', message: `Kanal „${channel}“ ist im Studio nicht eingerichtet.` })
  }

  for (const field of definition.textFields) {
    const text = (params as Record<string, unknown>)[field]
    if (typeof text !== 'string') continue
    for (const [, name] of text.matchAll(/\{([^{}]+)\}/g)) {
      if (!(PLACEHOLDERS as readonly string[]).includes(name)) {
        errors.push({ nodeId, code: 'placeholder_unknown', field: `params.${field}`, message: `Platzhalter {${name}} gibt es nicht.` })
      } else if (!definition.placeholders.includes(name as Placeholder)) {
        errors.push({ nodeId, code: 'placeholder_not_allowed', field: `params.${field}`, message: `Platzhalter {${name}} ist hier nicht erlaubt.` })
      }
    }
  }
  return errors
}

/** A number field left empty: a draft is not saved with it, so it never turns into 0 on the way. */
export function hasEmptyNumber(input: unknown, errors: readonly ValidationError[]): boolean {
  const nodes = (input as { nodes?: { id: string; params?: Record<string, unknown> }[] }).nodes ?? []
  return errors.some((e) => e.nodeId !== null && e.field?.startsWith('params.') && nodes.find((n) => n.id === e.nodeId)?.params?.[e.field.slice(7)] === null)
}
