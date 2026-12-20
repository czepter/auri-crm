<script setup lang="ts">
import { computed } from 'vue'
import { router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { graphChanges } from '@/lib/workflow/diff'
import type { WorkflowGraph } from '@/lib/workflow/graph'
import { blockTitle, summary } from '@/lib/workflow/summary'
import { AlertDialog, AlertDialogAction, AlertDialogBody, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle, AlertDialogTrigger } from '@/ui/alert-dialog'
import Chip from '@/ui/page/Chip.vue'
import PlaceholderText from './PlaceholderText.vue'

export type TemplateUpdateData = { current: WorkflowGraph | null; standard: WorkflowGraph; draftVersion: number | null; nextVersion: number }

const props = defineProps<{ workflowId: string; name: string; update: TemplateUpdateData }>()

const { t } = useI18n()

const changes = computed(() =>
  graphChanges(props.update.current ?? { schema_version: 1, nodes: [] } as unknown as WorkflowGraph, props.update.standard).map(({ change, node }) => ({
    key: `${change}-${node.id}`,
    change,
    title: blockTitle(t, node),
    text: summary(t, node),
  })),
)

const apply = () => router.post(`/einstellungen/workflows/${props.workflowId}/zuruecksetzen`, {}, { onSuccess: () => router.visit(`/einstellungen/workflows/${props.workflowId}`) })
</script>

<template>
  <AlertDialog>
    <AlertDialogTrigger as-child>
      <button type="button" class="cursor-pointer rounded-[var(--r-sm)] border-0 bg-transparent p-0"><Chip tone="info">{{ $t('automations.templateUpdated') }}</Chip></button>
    </AlertDialogTrigger>
    <AlertDialogContent>
      <AlertDialogHeader>
        <AlertDialogTitle>{{ $t('automations.whatsNew', { name }) }}</AlertDialogTitle>
        <AlertDialogDescription>{{ update.draftVersion === null ? $t('automations.becomesDraft', { n: update.nextVersion }) : $t('automations.replacesDraft', { n: update.draftVersion }) }}</AlertDialogDescription>
      </AlertDialogHeader>
      <AlertDialogBody>
        <ul v-if="changes.length" class="m-0 flex max-h-80 list-none flex-col gap-2 overflow-y-auto p-0 text-body">
          <li v-for="item in changes" :key="item.key" class="min-w-0 break-words">
            <span class="font-semibold">{{ $t(`automations.changes.${item.change}`) }}:</span> {{ item.title }}<template v-if="item.text"> · <PlaceholderText :text="item.text" /></template>
          </li>
        </ul>
        <p v-else class="m-0 text-body">{{ $t('automations.noChanges') }}</p>
      </AlertDialogBody>
      <AlertDialogFooter>
        <AlertDialogAction @click="apply">{{ $t('automations.applyStandard') }}</AlertDialogAction>
        <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
      </AlertDialogFooter>
    </AlertDialogContent>
  </AlertDialog>
</template>
