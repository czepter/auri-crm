<script setup lang="ts">
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { ChevronRight } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import { changedLines, graphChanges, withoutTypedGreeting } from '@/lib/workflow/diff'
import { walk } from '@/lib/workflow/edit'
import type { WorkflowGraph, WorkflowNode } from '@/lib/workflow/graph'
import { blockTitle, summary } from '@/lib/workflow/summary'
import { Button } from '@/ui/button'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/ui/dialog'
import Chip, { type ChipTone } from '@/ui/page/Chip.vue'
import { UNDO_WINDOW_MS } from '@/admin/lib/deferredDelete'
import { baseIn, undoStandard } from '@/admin/lib/workflowRestore'
import PlaceholderText from './PlaceholderText.vue'

export type TemplateUpdateData = { current: WorkflowGraph | null; standard: WorkflowGraph; liveVersion: number | null; draftVersion: number | null; nextVersion: number }

const props = defineProps<{ workflowId: string; name: string; update: TemplateUpdateData; base: string | null }>()
const emit = defineEmits<{ conflict: [] }>()

const { t } = useI18n()
const applying = ref(false)

const TONE: Record<string, ChipTone> = { added: 'success', changed: 'warn', removed: 'danger' }
const HIGHLIGHT: Record<string, string> = { live: 'bg-late-bg', standard: 'bg-ok-bg' }

const messageOf = (node: WorkflowNode | undefined) =>
  node?.type === 'action' && node.params.kind === 'message' ? { subject: node.params.channel === 'mail' ? (node.params.subject ?? '') : '', body: node.params.body } : undefined

const withoutGreetings = (graph: WorkflowGraph): WorkflowGraph => ({
  ...graph,
  nodes: graph.nodes.map((node) =>
    node.type === 'action' && node.params.kind === 'message' && node.params.channel === 'mail'
      ? { ...node, params: { ...node.params, body: withoutTypedGreeting(node.params.body) } }
      : node,
  ),
})

const SIGN: Record<string, { symbol: string; mark: string }> = { live: { symbol: '−', mark: 'removed' }, standard: { symbol: '+', mark: 'added' } }

const columns = computed(() => {
  const current = withoutGreetings(props.update.current ?? ({ schema_version: 1, nodes: [] } as unknown as WorkflowGraph))
  const standard = withoutGreetings(props.update.standard)
  const changes = graphChanges(current, standard)
  const column = (key: string, graph: WorkflowGraph, other: WorkflowGraph, marks: string[]) => ({
    key,
    rows: walk(graph).map((node) => {
      const mark = changes.find((c) => c.node.id === node.id && marks.includes(c.change))?.change
      const message = messageOf(node)
      const counterpart = messageOf(other.nodes.find((n) => n.id === node.id))
      const lines = message?.body.split('\n') ?? []
      const marked = counterpart ? changedLines(message!.body, counterpart.body) : []

      return {
        id: node.id,
        title: blockTitle(t, node),
        text: summary(t, node, graph),
        mark,
        subjectChanged: !!message && !!counterpart && message.subject !== counterpart.subject,
        body: message?.body ? lines.map((line, i) => ({ line, changed: marked[i] ?? false })) : [],
      }
    }),
  })

  return [column('live', current, standard, ['changed', 'removed']), column('standard', standard, current, ['changed', 'added'])]
})

const apply = () =>
  router.post(`/workflows/${props.workflowId}/standard-uebernehmen`, { expected_revision: props.base }, {
    preserveScroll: true,
    preserveState: 'errors',
    onStart: () => (applying.value = true),
    onSuccess: (page) => {
      const live = props.update.liveVersion
      const base = baseIn(page, props.workflowId)
      toast.success(t('automations.applied'), {
        duration: UNDO_WINDOW_MS,
        action: live === null ? undefined : { label: t('common.undo'), onClick: () => undoStandard(props.workflowId, live, base, t('workflowEditor.versions.restored', { n: live })) },
      })
    },
    onError: (errors) => (errors.revision ? emit('conflict') : toast.error(Object.values(errors)[0] ?? '')),
    onFinish: () => (applying.value = false),
  })
</script>

<template>
  <Dialog>
    <DialogTrigger as-child>
      <button type="button" class="w-fit cursor-pointer max-sm:inline-flex max-sm:min-h-11 max-sm:items-center rounded-[var(--r-sm)] border-0 bg-transparent p-0 text-small text-foreground underline underline-offset-2">{{ $t('automations.viewChanges') }}</button>
    </DialogTrigger>
    <DialogContent class="max-w-3xl">
      <DialogHeader>
        <DialogTitle>{{ $t('automations.whatsNew', { name }) }}</DialogTitle>
        <DialogDescription>{{ $t('workflowEditor.autoGreeting') }}</DialogDescription>
      </DialogHeader>
      <DialogBody>
        <div class="grid gap-4 sm:grid-cols-2">
          <section v-for="column in columns" :key="column.key" class="min-w-0">
            <h3 class="m-0 mb-2 text-small font-semibold">{{ $t(`automations.columns.${column.key}`) }}</h3>
            <ol class="m-0 flex list-none flex-col gap-2 p-0">
              <li v-for="row in column.rows" :key="row.id" class="flex min-w-0 flex-col gap-2 rounded-[var(--r-sm)] border border-rule p-2 text-small">
                <div class="flex min-w-0 items-start justify-between gap-2">
                  <span class="min-w-0 break-words"><span class="font-semibold">{{ row.title }}</span><template v-if="row.text"> · <span :class="row.subjectChanged ? HIGHLIGHT[column.key] : ''"><template v-if="row.subjectChanged"><span aria-hidden="true">{{ SIGN[column.key].symbol }} </span><span class="sr-only">{{ $t(`automations.marks.${SIGN[column.key].mark}`) }} </span></template><PlaceholderText :text="row.text" /></span></template></span>
                  <Chip v-if="row.mark" :tone="TONE[row.mark]">{{ $t(`automations.marks.${row.mark}`) }}</Chip>
                </div>
                <details v-if="row.body.length" class="group" :open="!!row.mark">
                  <summary class="flex cursor-pointer list-none items-center gap-1 max-sm:min-h-11 [&::-webkit-details-marker]:hidden"><ChevronRight class="size-4 shrink-0 transition-transform group-open:rotate-90 motion-reduce:transition-none" aria-hidden="true" />{{ $t('automations.mailText') }}</summary>
                  <div class="mt-2 whitespace-pre-wrap break-words"><template v-for="(l, i) in row.body" :key="i"><span :class="l.changed ? HIGHLIGHT[column.key] : ''"><template v-if="l.changed"><span aria-hidden="true">{{ SIGN[column.key].symbol }} </span><span class="sr-only">{{ $t(`automations.marks.${SIGN[column.key].mark}`) }} </span></template><PlaceholderText :text="l.line" /></span>{{ i < row.body.length - 1 ? '\n' : '' }}</template></div>
                </details>
              </li>
            </ol>
          </section>
        </div>
      </DialogBody>
      <DialogFooter class="flex-wrap">
        <p v-if="update.draftVersion !== null" class="m-0 basis-full text-small text-foreground">{{ $t('automations.replacesDraft', { n: update.draftVersion }) }}</p>
        <Button class="max-sm:h-11" type="button" :disabled="applying" @click="apply">{{ $t('automations.apply') }}</Button>
        <DialogClose as-child>
          <Button class="max-sm:h-11" variant="secondary" type="button">{{ $t('automations.notNow') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
