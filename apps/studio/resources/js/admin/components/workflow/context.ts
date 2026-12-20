import type { ComputedRef, InjectionKey, Ref } from 'vue'
import type { BlockKind } from '@/lib/workflow/edit'
import type { EdgeName, WorkflowGraph, WorkflowNode } from '@/lib/workflow/graph'
import type { Channel } from '@/lib/workflow/registry'
import type { ValidationError } from '@/lib/workflow/validate'

export interface EditorContext {
  graph: ComputedRef<WorkflowGraph>
  editable: ComputedRef<boolean>
  channels: readonly Channel[]
  order: ComputedRef<Map<string, number>>
  selectedId: Ref<string | null>
  errorsOf: (id: string) => ValidationError[]
  openEdgeError: (id: string) => ValidationError | undefined
  insert: (parentId: string, edge: EdgeName, kind: BlockKind) => void
  replace: (id: string, kind: BlockKind) => void
  remove: (node: WorkflowNode) => void
}

export const editorKey: InjectionKey<EditorContext> = Symbol('workflow-editor')
