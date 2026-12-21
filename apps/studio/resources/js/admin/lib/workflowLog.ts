import type { WorkflowNode } from '@/lib/workflow/graph'
import { summary, type Translate as Named } from '@/lib/workflow/summary'

type Translate = (key: string) => string
type Exists = (key: string) => boolean

const ACTION_RESULTS = ['task', 'note', 'set_status', 'release_questionnaire']

export function logKind(t: Translate, te: Exists, kind: string | null): string | null {
  if (!kind) return null
  const key = [`workflowLog.kind.${kind}`, `workflowEditor.blocks.${kind}`, `workflowEditor.blocks.wait_${kind}`].find(te)
  return key ? t(key) : kind
}

const actionDone = (result: string, kind: string | null): kind is string => result === 'sent' && !!kind && ACTION_RESULTS.includes(kind)

export function logResult(t: Translate, result: string, kind: string | null): string {
  return actionDone(result, kind) ? t(`workflowLog.resultKind.${kind}`) : t(`workflowLog.result.${result}`)
}

export function logMatches(filter: string, result: string, kind: string | null): boolean {
  return !filter || (result === filter && !actionDone(result, kind))
}

export function waitName(t: Named, params: Record<string, unknown>): string {
  return t('workflowLog.wait', { what: summary(t, { id: '', type: 'wait', params } as WorkflowNode) })
}

/** The anchor-missing reason names which date is missing; every other reason reads as logged. */
export function logReason(t: Named, reason: string | null, code: string | null, wait: Record<string, unknown> | null): string | null {
  return code === 'anchor_missing' && typeof wait?.anchor === 'string' ? t('workflowLog.anchorMissing', { anchor: t(`workflowEditor.anchors.${wait.anchor}`) }) : reason
}
