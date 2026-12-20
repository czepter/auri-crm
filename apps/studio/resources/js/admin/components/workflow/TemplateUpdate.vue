<script setup lang="ts">
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { toast } from 'vue-sonner'
import { graphChanges } from '@/lib/workflow/diff'
import { walk } from '@/lib/workflow/edit'
import type { WorkflowGraph } from '@/lib/workflow/graph'
import { blockTitle, summary } from '@/lib/workflow/summary'
import { Button } from '@/ui/button'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/ui/dialog'
import Chip, { type ChipTone } from '@/ui/page/Chip.vue'
import PlaceholderText from './PlaceholderText.vue'

export type TemplateUpdateData = { current: WorkflowGraph | null; standard: WorkflowGraph; draftVersion: number | null; nextVersion: number }

const props = defineProps<{ workflowId: string; name: string; update: TemplateUpdateData }>()

const { t } = useI18n()
const applying = ref(false)

const TONE: Record<string, ChipTone> = { added: 'success', changed: 'warn', removed: 'danger' }

const columns = computed(() => {
  const current = props.update.current ?? ({ schema_version: 1, nodes: [] } as unknown as WorkflowGraph)
  const changes = graphChanges(current, props.update.standard)
  const column = (key: string, graph: WorkflowGraph, marks: string[]) => ({
    key,
    rows: walk(graph).map((node) => {
      const mark = changes.find((c) => c.node.id === node.id && marks.includes(c.change))?.change

      return { id: node.id, title: blockTitle(t, node), text: summary(t, node, graph), mark }
    }),
  })

  return [column('live', current, ['changed', 'removed']), column('standard', props.update.standard, ['changed', 'added'])]
})

const apply = () =>
  router.post(`/workflows/${props.workflowId}/standard-uebernehmen`, {}, {
    preserveScroll: true,
    preserveState: false,
    onStart: () => (applying.value = true),
    onSuccess: () => toast.success(t('automations.applied')),
    onFinish: () => (applying.value = false),
  })
</script>

<template>
  <Dialog>
    <DialogTrigger as-child>
      <button type="button" class="w-fit cursor-pointer rounded-[var(--r-sm)] border-0 bg-transparent p-0 text-small text-foreground underline underline-offset-2">{{ $t('automations.viewChanges') }}</button>
    </DialogTrigger>
    <DialogContent class="max-w-3xl" :aria-describedby="undefined">
      <DialogHeader>
        <DialogTitle>{{ $t('automations.whatsNew', { name }) }}</DialogTitle>
        <DialogDescription v-if="update.draftVersion !== null">{{ $t('automations.replacesDraft', { n: update.draftVersion }) }}</DialogDescription>
      </DialogHeader>
      <DialogBody>
        <div class="grid gap-4 sm:grid-cols-2">
          <section v-for="column in columns" :key="column.key" class="min-w-0">
            <h3 class="m-0 mb-2 text-small font-semibold">{{ $t(`automations.columns.${column.key}`) }}</h3>
            <ol class="m-0 flex list-none flex-col gap-2 p-0">
              <li v-for="row in column.rows" :key="row.id" class="flex min-w-0 items-start justify-between gap-2 rounded-[var(--r-sm)] border border-rule p-2 text-small">
                <span class="min-w-0 break-words"><span class="font-semibold">{{ row.title }}</span><template v-if="row.text"> · <PlaceholderText :text="row.text" /></template></span>
                <Chip v-if="row.mark" :tone="TONE[row.mark]">{{ $t(`automations.marks.${row.mark}`) }}</Chip>
              </li>
            </ol>
          </section>
        </div>
      </DialogBody>
      <DialogFooter>
        <Button type="button" :disabled="applying" @click="apply">{{ $t('automations.apply') }}</Button>
        <DialogClose as-child>
          <Button variant="secondary" type="button">{{ $t('automations.notNow') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
