import { router } from '@inertiajs/vue3'
import type { Page } from '@inertiajs/core'
import { toast } from 'vue-sonner'

type Errors = Record<string, string>

/** Loads an archived version as the draft. */
export const restoreWorkflowVersion = (workflowId: string, version: number, expectedRevision: string | null, message: string, onError: (errors: Errors) => void) =>
  router.post(`/workflows/${workflowId}/versionen/${version}/wiederherstellen`, { expected_revision: expectedRevision }, {
    preserveScroll: true,
    preserveState: 'errors',
    onSuccess: () => toast.success(message),
    onError,
  })

/** Puts the version before a just taken over standard live again. */
export const undoStandard = (workflowId: string, version: number, expectedRevision: string | null, message: string) =>
  router.post(`/workflows/${workflowId}/standard-zuruecknehmen/${version}`, { expected_revision: expectedRevision }, {
    preserveScroll: true,
    preserveState: 'errors',
    onSuccess: () => toast.success(message),
    onError: (errors) => toast.error(Object.values(errors)[0]),
  })

/** The base revision a page holds for a workflow: the editor's own, else its row in the list. */
export function baseIn(page: Page, workflowId: string): string | null {
  const props = page.props as { workflow?: { id: string; revision: string | null }; workflows?: { id: string; revision: string | null }[] }
  return props.workflow?.id === workflowId ? props.workflow.revision : (props.workflows?.find((w) => w.id === workflowId)?.revision ?? null)
}
