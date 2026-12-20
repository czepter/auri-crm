<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, provide, ref, shallowRef, toRaw, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { useMediaQuery } from '@vueuse/core'
import { useI18n } from 'vue-i18n'
import { toast } from 'vue-sonner'
import { EllipsisVertical, Lock, Minus, Plus, Redo2, Undo2, Workflow, X } from 'lucide-vue-next'
import {
  canRedo,
  canUndo,
  createHistory,
  edgesOf,
  edit,
  firstErrorNodeId,
  insertAfter,
  nodeById,
  paramsLoss,
  push,
  redo as redoHistory,
  removeNode,
  replaceLoss,
  replaceNode,
  setParams,
  subtreeSize,
  undo as undoHistory,
  walk,
  type BlockKind,
} from '@/lib/workflow/edit'
import type { EdgeName, WorkflowGraph, WorkflowNode } from '@/lib/workflow/graph'
import type { Channel } from '@/lib/workflow/registry'
import { blockTitle } from '@/lib/workflow/summary'
import { validate, type ValidationError } from '@/lib/workflow/validate'
import { AlertDialog, AlertDialogAction, AlertDialogBody, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { Button } from '@/ui/button'
import { ChoiceGroup } from '@/ui/choice-group'
import Chip from '@/ui/page/Chip.vue'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { Toaster } from '@/ui/sonner'
import { editorKey } from '@/admin/components/workflow/context'
import WorkflowPanel from '@/admin/components/workflow/WorkflowPanel.vue'
import WorkflowTree from '@/admin/components/workflow/WorkflowTree.vue'
import TestRun, { type TestRunResult } from '@/admin/components/workflow/TestRun.vue'
import VersionList, { type VersionRow } from '@/admin/components/workflow/VersionList.vue'

const props = defineProps<{
  workflow: {
    id: string
    name: string
    mode: 'off' | 'draft' | 'automatic' | 'paused'
    resettable: boolean
    publishedVersion: number | null
    draftVersion: number | null
    revision: string | null
    graph: WorkflowGraph | null
  }
  versions: VersionRow[]
  autoSend: boolean
  studio: { channels: Channel[]; ai: boolean; projectTypes: string[]; shortNoticeDays: number; stages: { key: string; name: string }[]; sampleCase: { id: string; label: string } | null; testCases: { id: string; label: string }[] }
}>()

const { t, te } = useI18n()
const sampleCase = props.studio.sampleCase

const EMPTY: WorkflowGraph = {
  schema_version: 1,
  nodes: [{ id: 'start', type: 'trigger', params: { kind: 'event', event: 'inquiry_received', filters: [] } }],
}

const history = shallowRef(createHistory(props.workflow.graph ? toRaw(props.workflow.graph) : EMPTY))
const graph = computed(() => history.value.present)
const savedJson = ref(JSON.stringify(graph.value))
const dirty = computed(() => JSON.stringify(graph.value) !== savedJson.value)
const saving = ref(false)

const desktop = useMediaQuery('(min-width: 768px)')
const zoom = ref(100)
const selectedId = ref<string | null>(null)
const pendingDelete = ref<WorkflowNode | null>(null)
const confirmClose = ref(false)

const unlocked = ref(false)
const locked = computed(() => props.workflow.publishedVersion !== null && props.workflow.draftVersion === null && !unlocked.value)
const nextVersion = computed(() => props.workflow.draftVersion ?? Math.max(0, ...props.versions.map((v) => v.version)) + 1)
const runningOn = (version: number | null) => props.versions.find((v) => v.version === version)?.runningCount ?? 0

const publishText = computed(() => {
  const running = runningOn(props.workflow.publishedVersion)

  return [
    t('workflowEditor.publishBody', { version: nextVersion.value }),
    props.workflow.mode === 'off' || props.workflow.mode === 'paused' ? t('workflowEditor.publishSwitchesOn', { mode: t(`automations.modes.${props.workflow.mode}`) }) : '',
    running ? t('workflowEditor.publishRunning', { n: running, v: props.workflow.publishedVersion }, running) : '',
  ].filter(Boolean).join(' ')
})
const canActivate = computed(() => !locked.value && (dirty.value || props.workflow.draftVersion !== null))
const chip = computed(() => t('workflowEditor.modeChip', { mode: t(`automations.modes.${props.workflow.mode}`), n: props.workflow.publishedVersion }))

const errors = computed(() => validate(graph.value, props.studio))
// A block just inserted is empty by design; its field errors wait until the panel is closed or publishing is tried.
const fresh = ref(new Set<string>())
const readable = (error: ValidationError): ValidationError => {
  const node = error.code === 'field_required' && error.nodeId ? nodeById(graph.value, error.nodeId) : undefined
  const key = node?.type === 'action' ? `workflowEditor.fields.${node.params.kind}.${error.field?.split('.').at(-1)}` : ''
  return key && te(key) ? { ...error, message: t('workflowEditor.fieldMissing', { label: t(key) }) } : error
}
const shown = (id: string) => errors.value.filter((e) => e.nodeId === id && !(fresh.value.has(id) && e.code === 'field_required')).map(readable)
const graphErrors = computed(() => errors.value.filter((e) => e.nodeId === null))
const order = computed(() => new Map(walk(graph.value).map((node, i) => [node.id, i + 1])))
const trigger = computed(() => graph.value.nodes.find((n) => n.type === 'trigger'))
const selected = computed(() => (selectedId.value ? nodeById(graph.value, selectedId.value) : undefined))

const announcement = ref('')
const publishOpen = ref(false)
const modeHint = computed(() => (props.workflow.mode === 'automatic' ? undefined : t(`automations.modeHints.${props.workflow.mode}`)))
const publishMode = ref('draft')
const discardOpen = ref(false)
const resetOpen = ref(false)
const showVersions = ref(false)
const testResult = ref<TestRunResult | null>(null)
const testing = ref(false)
const visited = computed(() => new Set(testResult.value?.steps.map((step) => step.nodeId)))
const modes = computed(() => [
  { value: 'draft', label: t('automations.modes.draft') },
  { value: 'automatic', label: t('automations.modes.automatic'), disabled: !props.autoSend },
])

const commit = (next: WorkflowGraph) => (history.value = push(history.value, next))
const undo = () => (history.value = undoHistory(history.value))
const redo = () => (history.value = redoHistory(history.value))

const offerUndo = (message: string) => toast(message, { action: { label: t('common.undo'), onClick: undo } })

function closePanel() {
  const id = selectedId.value
  selectedId.value = null
  fresh.value = new Set([...fresh.value].filter((other) => other !== id))
  nextTick(() => document.querySelector<HTMLElement>(`[data-node-id="${id}"]`)?.focus())
}

function doRemove(node: WorkflowNode) {
  commit(removeNode(graph.value, node.id))
  if (selectedId.value === node.id) selectedId.value = null
  offerUndo(t('workflowEditor.deleted'))
}

provide(editorKey, {
  graph,
  editable: desktop,
  locked,
  visited,
  channels: props.studio.channels,
  ai: props.studio.ai,
  workflowId: props.workflow.id,
  projectTypes: props.studio.projectTypes,
  shortNoticeDays: props.studio.shortNoticeDays,
  stages: props.studio.stages,
  sampleCase: props.studio.sampleCase,
  order,
  selectedId,
  errorsOf: (id: string) => shown(id).filter((e) => e.code !== 'path_not_ending'),
  fieldError: (id: string, field: string) => shown(id).find((e) => e.field === `params.${field}`)?.message,
  openEdgeError: (id: string) => errors.value.find((e) => e.nodeId === id && e.code === 'path_not_ending'),
  insert: (parentId: string, edge: EdgeName, kind: BlockKind) => {
    const inserted = insertAfter(graph.value, parentId, edge, kind)
    commit(inserted.graph)
    fresh.value = new Set([...fresh.value, inserted.id])
  },
  replace: (id: string, kind: BlockKind) => {
    const lost = replaceLoss(graph.value, id, kind)
    commit(replaceNode(graph.value, id, kind))
    if (lost) offerUndo(t('workflowEditor.replaced', { n: lost }))
  },
  remove: (node: WorkflowNode) => (edgesOf(node).length === 2 ? (pendingDelete.value = node) : doRemove(node)),
  update: (id: string, params: WorkflowNode['params'], key?: string) => {
    const node = nodeById(graph.value, id)
    if (!node || JSON.stringify(node.params) === JSON.stringify(params)) return
    const lost = paramsLoss(graph.value, id, params)
    const next = setParams(graph.value, id, params)
    history.value = key ? edit(history.value, next, key) : push(history.value, next)
    if (lost) offerUndo(t('workflowEditor.replaced', { n: lost }))
  },
  closePanel,
})

const deleteOpen = computed({
  get: () => pendingDelete.value !== null,
  set: (open) => {
    if (!open) pendingDelete.value = null
  },
})
const removedCount = computed(() => (pendingDelete.value ? subtreeSize(graph.value, pendingDelete.value.id) - 1 : 0))

const leave = () => router.visit('/einstellungen/automationen')
const close = () => (dirty.value ? (confirmClose.value = true) : leave())

function refuse() {
  announcement.value = ''
  fresh.value = new Set()
  const id = firstErrorNodeId(graph.value, errors.value)
  if (id) {
    selectedId.value = id
    nextTick(() => {
      const card = document.querySelector<HTMLElement>(`[data-node-id="${id}"]`)
      card?.scrollIntoView({ block: 'center', inline: 'center' })
      card?.focus()
    })
  }
  nextTick(() => (announcement.value = t('workflowEditor.errors', { n: errors.value.length })))
}

function activate() {
  if (errors.value.length) return refuse()
  publishMode.value = 'draft'
  publishOpen.value = true
}

function publish() {
  const post = () =>
    router.post(
      `/einstellungen/workflows/${props.workflow.id}/veroeffentlichen`,
      { mode: publishMode.value },
      { preserveScroll: true, preserveState: 'errors', onError: (bag) => toast.error(Object.values(bag)[0] ?? t('workflowEditor.run.failed')) },
    )
  if (dirty.value) save(post)
  else post()
}

const duplicate = () => router.post(`/einstellungen/workflows/${props.workflow.id}/duplizieren`, { to_editor: true })
const resetToStandard = () => router.post(`/einstellungen/workflows/${props.workflow.id}/zuruecksetzen`, {}, { preserveState: false })

const discardDraft = () => router.delete(`/einstellungen/workflows/${props.workflow.id}/entwurf`, { preserveScroll: true, preserveState: false })

async function runTest(testCase = testResult.value?.case.id) {
  if (errors.value.length) return refuse()
  testing.value = true
  try {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? ''
    const response = await fetch(`/einstellungen/workflows/${props.workflow.id}/testlauf`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, Accept: 'application/json' },
      body: JSON.stringify({ graph: graph.value, case: testCase }),
    })
    if (!response.ok) throw new Error(String(response.status))
    testResult.value = await response.json()
    selectedId.value = null
    showVersions.value = false
  } catch {
    toast.error(t('workflowEditor.run.failed'))
  } finally {
    testing.value = false
  }
}

function openVersions() {
  selectedId.value = null
  testResult.value = null
  showVersions.value = true
}

watch(graph, () => (testResult.value = null))

function save(done?: () => void) {
  const sent = JSON.stringify(graph.value)
  saving.value = true
  router.put(
    `/einstellungen/workflows/${props.workflow.id}/entwurf`,
    { graph: graph.value as unknown as Record<string, never>, expected_revision: props.workflow.revision },
    {
      preserveScroll: true,
      preserveState: true,
      onSuccess: () => {
        savedJson.value = sent
        done?.()
      },
      onError: () => toast.error(t('workflowEditor.conflict')),
      onFinish: () => (saving.value = false),
    },
  )
}

function onKey(event: KeyboardEvent) {
  const target = event.target as HTMLElement | null
  if (target?.closest('input, textarea, select, [contenteditable="true"]')) return
  const mod = event.ctrlKey || event.metaKey
  const key = event.key.toLowerCase()
  if (mod && key === 'z' && !event.shiftKey) undo()
  else if (mod && ((key === 'z' && event.shiftKey) || key === 'y')) redo()
  else if (key === 'escape' && selectedId.value) closePanel()
  else return
  event.preventDefault()
}

onMounted(() => {
  window.addEventListener('keydown', onKey)
  // A branching graph is wider than the canvas, and a scroll box starts at its left edge, beside the trigger.
  document.querySelector(`[data-node-id="${trigger.value?.id}"]`)?.scrollIntoView({ block: 'nearest', inline: 'center' })
})
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

const GUARDRAILS = ['draft', 'stopOnReply', 'facts', 'consent'] as const
const step = (delta: number) => (zoom.value = Math.min(150, Math.max(50, zoom.value + delta)))
</script>

<template>
  <div class="flex h-dvh flex-col bg-background text-foreground">
    <header class="flex items-center gap-2 border-b border-rule px-4 py-2">
      <Workflow class="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
      <h1 class="m-0 min-w-0 truncate text-body font-semibold">{{ workflow.name }}</h1>
      <Chip v-if="workflow.publishedVersion !== null" :title="modeHint">{{ chip }}</Chip>
      <Chip v-else :title="modeHint">{{ $t(`automations.modes.${workflow.mode}`) }}</Chip>
      <Chip v-if="!locked && (workflow.draftVersion !== null || dirty)" tone="info">{{ $t('workflowEditor.draftChip', { n: nextVersion }) }}</Chip>
      <Chip v-if="errors.length" tone="danger">{{ $t('workflowEditor.errors', { n: errors.length }) }}</Chip>
      <div class="ml-auto flex items-center gap-4">
        <template v-if="desktop">
          <Button variant="ghost" type="button" :disabled="!sampleCase || testing" @click="runTest()">{{ $t('workflowEditor.testRun') }}</Button>
          <Button variant="ghost" type="button" :aria-expanded="showVersions" @click="openVersions">{{ $t('workflowEditor.versionsButton') }}</Button>
          <Button v-if="locked" type="button" @click="unlocked = true">{{ $t('workflowEditor.editNew') }}</Button>
          <template v-else>
            <Button v-if="workflow.draftVersion !== null" variant="ghost" type="button" @click="discardOpen = true">{{ $t('workflowEditor.discardChanges') }}</Button>
            <Button variant="ghost" type="button" :disabled="!dirty || saving" @click="save()">{{ $t('workflowEditor.saveDraft') }}</Button>
            <Button type="button" :disabled="!canActivate || saving" @click="activate">{{ $t('workflowEditor.activate') }}</Button>
          </template>
          <DropdownMenu>
            <DropdownMenuTrigger as-child>
              <Button variant="ghost" size="icon" type="button" :aria-label="$t('workflowEditor.more')"><EllipsisVertical /></Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
              <DropdownMenuItem @select="duplicate">{{ $t('automations.duplicate') }}</DropdownMenuItem>
              <DropdownMenuItem v-if="workflow.resettable" @select="resetOpen = true">{{ $t('automations.reset') }}</DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
        </template>
        <span v-if="desktop" class="h-4 w-px bg-line-hover" aria-hidden="true" />
        <Button variant="ghost" size="icon" type="button" :aria-label="$t('common.close')" @click="close"><X /></Button>
      </div>
    </header>

    <p class="sr-only" aria-live="polite">{{ errors.length ? $t('workflowEditor.errors', { n: errors.length }) : '' }}</p>
    <p class="sr-only" aria-live="assertive">{{ announcement }}</p>
    <p v-if="locked" class="m-0 border-b border-rule bg-sunk px-4 py-2 text-small">
      {{ $t('workflowEditor.locked', { v: workflow.publishedVersion }) }}
      <template v-if="runningOn(workflow.publishedVersion)">{{ $t('workflowEditor.lockedRunning', { n: runningOn(workflow.publishedVersion), v: workflow.publishedVersion }, runningOn(workflow.publishedVersion)) }}</template>
    </p>
    <ul v-if="graphErrors.length" class="m-0 list-none border-b border-rule bg-late-bg px-4 py-2">
      <li v-for="error in graphErrors" :key="error.code" class="text-small text-destructive">{{ error.message }}</li>
    </ul>

    <div class="flex flex-wrap items-center gap-2 border-b border-rule px-4 py-2">
      <span class="text-small font-semibold">{{ $t('workflowEditor.guardrails') }}</span>
      <span v-for="key in GUARDRAILS" :key="key" class="inline-flex items-center gap-1 rounded-[var(--r-sm)] bg-muted px-2 py-1 text-small text-muted-foreground">
        <Lock class="size-3" aria-hidden="true" />{{ $t(`workflowEditor.guardrail.${key}`) }}
      </span>
    </div>

    <div class="flex min-h-0 flex-1">
      <main class="relative min-w-0 flex-1 overflow-auto bg-sunk bg-[radial-gradient(var(--line-hover)_1px,transparent_1px)] bg-[length:16px_16px]">
        <p v-if="!desktop" class="m-0 px-4 pt-4 text-small text-muted-foreground">{{ $t('workflowEditor.mobileHint') }}</p>
        <div :class="desktop ? 'flex w-max min-w-full justify-center px-4 py-8' : 'p-4'" :style="desktop ? { zoom: zoom / 100 } : undefined">
          <ol :aria-label="workflow.name" class="m-0 flex list-none flex-col items-center p-0" :class="desktop ? '' : 'w-full'">
            <WorkflowTree v-if="trigger" :node-id="trigger.id" />
          </ol>
        </div>
        <div v-if="desktop" class="sticky bottom-4 left-4 ml-4 inline-flex items-center gap-1 rounded-[var(--r)] border border-rule bg-background p-1">
          <Button variant="ghost" size="icon" type="button" :disabled="!canUndo(history)" :aria-label="$t('common.undo')" @click="undo"><Undo2 /></Button>
          <Button variant="ghost" size="icon" type="button" :disabled="!canRedo(history)" :aria-label="$t('workflowEditor.redo')" @click="redo"><Redo2 /></Button>
          <span class="h-4 w-px bg-line-hover" aria-hidden="true" />
          <Button variant="ghost" size="icon" type="button" :disabled="zoom <= 50" :aria-label="$t('workflowEditor.zoomOut')" @click="step(-10)"><Minus /></Button>
          <span class="w-12 text-center text-small tabular-nums">{{ zoom }} %</span>
          <Button variant="ghost" size="icon" type="button" :disabled="zoom >= 150" :aria-label="$t('workflowEditor.zoomIn')" @click="step(10)"><Plus /></Button>
        </div>
      </main>

      <WorkflowPanel v-if="desktop && selected" :key="selected.id" :node="selected" />
      <TestRun v-else-if="desktop && testResult" :result="testResult" :graph="graph" :cases="studio.testCases" @case="runTest" @close="testResult = null" />
      <VersionList v-else-if="desktop && showVersions" :versions="versions" @close="showVersions = false" />
    </div>

    <AlertDialog v-model:open="deleteOpen">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ pendingDelete ? $t('workflowEditor.deleteTitle', { title: blockTitle(t, pendingDelete) }) : '' }}</AlertDialogTitle>
          <AlertDialogDescription>{{ $t('workflowEditor.deleteBody', { n: removedCount }) }}</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction tone="destructive" @click="pendingDelete && doRemove(pendingDelete)">{{ $t('common.delete') }}</AlertDialogAction>
          <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <AlertDialog v-model:open="publishOpen">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('workflowEditor.publishTitle', { n: nextVersion }) }}</AlertDialogTitle>
          <AlertDialogDescription>{{ publishText }}</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogBody>
          <ChoiceGroup v-model="publishMode" :options="modes" :label="$t('workflowEditor.publishMode')" />
        </AlertDialogBody>
        <AlertDialogFooter>
          <AlertDialogAction @click="publish">{{ $t('workflowEditor.publish', { n: nextVersion }) }}</AlertDialogAction>
          <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <AlertDialog v-model:open="discardOpen">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('workflowEditor.discardTitle', { n: workflow.draftVersion }) }}</AlertDialogTitle>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction tone="destructive" @click="discardDraft">{{ $t('workflowEditor.discard') }}</AlertDialogAction>
          <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <AlertDialog v-model:open="resetOpen">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('workflowEditor.resetTitle') }}</AlertDialogTitle>
          <AlertDialogDescription>{{ $t('workflowEditor.resetBody') }}</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction tone="destructive" @click="resetToStandard">{{ $t('workflowEditor.resetConfirm') }}</AlertDialogAction>
          <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <AlertDialog v-model:open="confirmClose">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('workflowEditor.unsavedTitle') }}</AlertDialogTitle>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction @click="save(leave)">{{ $t('common.save') }}</AlertDialogAction>
          <AlertDialogAction tone="destructive" @click="leave">{{ $t('workflowEditor.discard') }}</AlertDialogAction>
          <AlertDialogCancel>{{ $t('common.back') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <Toaster position="bottom-right" rich-colors />
  </div>
</template>
