import type { ComputedRef, InjectionKey, Ref } from 'vue'
import type { BlockKind } from '@/lib/workflow/edit'
import type { EdgeName, WorkflowGraph, WorkflowNode } from '@/lib/workflow/graph'
import type { Channel } from '@/lib/workflow/registry'
import type { ValidationError } from '@/lib/workflow/validate'

export interface EditorContext {
  graph: ComputedRef<WorkflowGraph>
  editable: ComputedRef<boolean>
  locked: ComputedRef<boolean>
  visited: ComputedRef<ReadonlySet<string>>
  channels: readonly Channel[]
  ai: boolean
  workflowId: string
  projectTypes: readonly string[]
  shortNoticeDays: number
  stages: readonly { key: string; name: string }[]
  sampleCase: { id: string; label: string } | null
  order: ComputedRef<Map<string, number>>
  selectedId: Ref<string | null>
  errorsOf: (id: string) => ValidationError[]
  fieldError: (id: string, field: string) => string | undefined
  openEdgeError: (id: string) => ValidationError | undefined
  insert: (parentId: string, edge: EdgeName, kind: BlockKind) => void
  replace: (id: string, kind: BlockKind) => void
  remove: (node: WorkflowNode) => void
  update: (id: string, params: WorkflowNode['params'], key?: string) => void
  closePanel: () => void
  openMail: (id: string) => void
}

export const editorKey: InjectionKey<EditorContext> = Symbol('workflow-editor')
