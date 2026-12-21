import { router } from '@inertiajs/vue3'
import { toast } from 'vue-sonner'

export const restoreWorkflowVersion = (workflowId: string, version: number, message: string) =>
  router.post(`/workflows/${workflowId}/versionen/${version}/wiederherstellen`, {}, {
    preserveScroll: true,
    preserveState: false,
    onSuccess: () => toast.success(message),
  })
