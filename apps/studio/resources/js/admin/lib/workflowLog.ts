type Translate = (key: string) => string
type Exists = (key: string) => boolean

const ACTION_RESULTS = ['task', 'manual_send', 'note', 'set_status', 'release_questionnaire']

export function logKind(t: Translate, te: Exists, kind: string | null): string | null {
  if (!kind) return null
  const key = [`workflowLog.kind.${kind}`, `workflowEditor.blocks.${kind}`, `workflowEditor.blocks.wait_${kind}`].find(te)
  return key ? t(key) : kind
}

export function logResult(t: Translate, result: string, kind: string | null): string {
  return result === 'sent' && kind && ACTION_RESULTS.includes(kind) ? t(`workflowLog.resultKind.${kind}`) : t(`workflowLog.result.${result}`)
}
