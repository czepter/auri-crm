<script setup lang="ts">
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { toast } from 'vue-sonner'
import { Switch } from '@/ui/switch'
import { isActive, type WorkflowMode } from '@/admin/lib/workflowList'

const props = defineProps<{ workflowId: string; name: string; mode: WorkflowMode; autoSend: boolean; globallyPaused: boolean }>()

const { t } = useI18n()
const pending = ref<boolean | null>(null)
const checked = computed(() => pending.value ?? isActive(props.mode))
const state = (on: boolean) => t(on ? 'automations.state.active' : 'automations.state.paused')

function toggle(on: boolean) {
  if (props.globallyPaused) return
  const before = isActive(props.mode)
  const failed = () => toast.error(t('automations.toggleFailed', { name: props.name, state: state(before) }))
  pending.value = on
  router.patch(
    `/workflows/${props.workflowId}`,
    { mode: on ? (props.autoSend ? 'automatic' : 'draft') : 'paused' },
    {
      preserveScroll: true,
      preserveState: true,
      onSuccess: () => toast.success(t('automations.toggled', { name: props.name, state: state(on) })),
      onError: failed,
      onHttpException: () => {
        failed()

        return false
      },
      onNetworkError: () => {
        toast.error(t('automations.offline'))

        return false
      },
      onFinish: () => (pending.value = null),
    },
  )
}
</script>

<template>
  <Switch
    :model-value="checked"
    :aria-label="$t(checked ? 'automations.disable' : 'automations.enable', { name })"
    :aria-disabled="globallyPaused || undefined"
    :title="globallyPaused ? $t('automations.globalPausedTitle') : undefined"
    class="flex-none after:-inset-x-1 aria-disabled:cursor-not-allowed aria-disabled:opacity-50"
    @update:model-value="(value) => toggle(Boolean(value))"
  />
</template>
