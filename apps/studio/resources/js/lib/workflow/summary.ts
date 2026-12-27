import type { EdgeName, WorkflowGraph, WorkflowNode } from './graph'
import { edgesOf, kindOf, nodeById, parentsOf } from './edit'
import type { Condition } from './registry'

export type Translate = (key: string, named?: Record<string, unknown>, plural?: number) => string

const span = (t: Translate, amount: number | null, unit: string) => (amount === null ? t(`workflowEditor.units.${unit}`, { n: '–' }, 2) : t(`workflowEditor.units.${unit}`, { n: amount }, amount))

const condition = (t: Translate, c: Condition) => {
  if (c.condition === 'project_type') return t('workflowEditor.conditions.project_type.is', { values: c.values.join(', ') })
  const key = `workflowEditor.conditions.${c.condition}.${c.is ? 'is' : 'not'}`
  return t(key, 'days' in c ? { days: c.days } : undefined)
}

export function blockTitle(t: Translate, node: WorkflowNode): string {
  const kind = kindOf(node)
  if (kind === 'trigger') return t('workflowEditor.trigger')
  return kind.startsWith('wait_') ? t('workflowEditor.wait') : t(`workflowEditor.blocks.${kind}`)
}

const NOT_A_MESSAGE = ['task', 'manual_send', 'note', 'notify_team', 'set_status']

/** The dry run logs every action as sent or draft; only a message or questionnaire is one. */
export function resultText(t: Translate, node: WorkflowNode | undefined, result: string): string {
  const kind = node?.type === 'action' ? node.params.kind : null
  return kind && NOT_A_MESSAGE.includes(kind) && (result === 'sent' || result === 'draft')
    ? t(`workflowEditor.run.resultKind.${kind}`)
    : t(`workflowEditor.run.result.${result}`)
}

export function filterCount(node: WorkflowNode): number {
  return node.type === 'trigger' && node.params.kind !== 'schedule' ? node.params.filters.length : 0
}

const firstLine = (text: string) => text.split('\n')[0]!.trim()

// A recurring date is the occurrence of the yearly trigger's date: the card names that date.
const occursOn = (graph: WorkflowGraph | undefined) => {
  const trigger = graph?.nodes.find((n) => n.type === 'trigger')
  return trigger?.type === 'trigger' && trigger.params.kind === 'yearly' ? trigger.params.anchor : undefined
}

export function summary(t: Translate, node: WorkflowNode, graph?: WorkflowGraph): string {
  switch (node.type) {
    case 'end':
      return ''
    case 'calendar':
      return t('workflowEditor.calendarSummary')
    case 'branch':
      return node.params.rules.map((rule) => condition(t, rule)).join(t(`workflowEditor.match.${node.params.match}`))
    case 'trigger': {
      const p = node.params
      if (p.kind === 'event') return t(`workflowEditor.events.${p.event}`)
      return p.kind === 'yearly' ? t('workflowEditor.span.yearly', { anchor: t(`workflowEditor.anchors.${p.anchor}`) }) : t(`workflowEditor.span.${p.every}`)
    }
    case 'wait': {
      const p = node.params
      if (p.kind === 'duration') {
        const text = span(t, p.amount, p.unit)
        return p.time ? t('workflowEditor.span.at', { span: text, time: p.time }) : text
      }
      if (p.kind === 'relative_date') {
        const key = p.anchor === 'recurring_date' ? (occursOn(graph) ?? p.anchor) : p.anchor
        return p.amount === 0
          ? t('workflowEditor.span.same', { anchor: t(`workflowEditor.anchors.${key}`) })
          : t(`workflowEditor.span.${p.direction}`, { span: span(t, p.amount, p.unit), anchor: t(`workflowEditor.anchorsDative.${key}`) })
      }
      const event = t(`workflowEditor.waitEvents.${p.event}`)
      return p.timeout ? t('workflowEditor.span.untilLimit', { event, span: span(t, p.timeout.amount, p.timeout.unit) }) : t('workflowEditor.span.until', { event })
    }
    case 'action': {
      const p = node.params
      switch (p.kind) {
        case 'message':
          return p.channel === 'mail' ? (p.subject ?? '') : firstLine(p.body)
        case 'task':
          return p.title
        case 'set_status':
          return p.stage
        case 'note':
        case 'notify_team':
          return firstLine(p.text)
        case 'manual_send':
          return firstLine(p.body)
        default:
          return ''
      }
    }
  }
}

/** AURIC-206: in a test run, whether a condition held, read off the step the run took after it. */
export function branchAnswer(t: Translate, node: WorkflowNode, nextId: string | undefined): string {
  if (node.type !== 'branch' || nextId === undefined) return ''
  return t(nextId === node.then ? 'workflowEditor.run.yes' : 'workflowEditor.run.no')
}

export const EDGE_LABELS: Record<EdgeName, string> = {
  next: '',
  then: 'workflowEditor.yes',
  else: 'workflowEditor.else',
  on_event: 'workflowEditor.onEvent',
  on_timeout: 'workflowEditor.onTimeout',
  free: 'workflowEditor.calendarEdges.free',
  booked: 'workflowEditor.calendarEdges.booked',
  short_notice: 'workflowEditor.calendarEdges.short_notice',
}

/** The branches above a step, top first, ending with the step's own title. */
export function stepPath(t: Translate, graph: WorkflowGraph, id: string): string[] {
  const node = nodeById(graph, id)
  if (!node) return []
  const path = [blockTitle(t, node)]
  const seen = new Set([id])
  // Since branches can meet again (#868) a step may have several parents; the path follows the first.
  for (let up = parentsOf(graph, id)[0]; up && !seen.has(up.node.id); up = parentsOf(graph, up.node.id)[0]) {
    seen.add(up.node.id)
    if (edgesOf(up.node).length > 1) path.unshift(t(EDGE_LABELS[up.edge]))
  }
  return path
}
