<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, provide, ref, shallowRef, toRaw, useTemplateRef, watch } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { useMediaQuery } from '@vueuse/core'
import { useI18n } from 'vue-i18n'
import { toast } from 'vue-sonner'
import { EllipsisVertical, Redo2, Undo2, X } from 'lucide-vue-next'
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
  withEmptyTexts,
  type BlockKind,
} from '@/lib/workflow/edit'
import type { EdgeName, WorkflowGraph, WorkflowNode } from '@/lib/workflow/graph'
import type { Channel } from '@/lib/workflow/registry'
import { blockTitle, stepPath } from '@/lib/workflow/summary'
import { hasEmptyNumber, validate, type ValidationError } from '@/lib/workflow/validate'
import { AlertDialog, AlertDialogAction, AlertDialogBody, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { Button } from '@/ui/button'
import { ChoiceGroup } from '@/ui/choice-group'
import Chip from '@/ui/page/Chip.vue'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { Toaster } from '@/ui/sonner'
import { isActive } from '@/admin/lib/workflowList'
import { xsrfHeader } from '@/admin/lib/multipartUpload'
import TemplateUpdate, { type TemplateUpdateData } from '@/admin/components/workflow/TemplateUpdate.vue'
import WorkflowSwitch from '@/admin/components/workflow/WorkflowSwitch.vue'
import { editorKey } from '@/admin/components/workflow/context'
import MailEditor, { type MailText } from '@/admin/components/workflow/MailEditor.vue'
import WorkflowCanvas from '@/admin/components/workflow/WorkflowCanvas.vue'
import WorkflowPanel from '@/admin/components/workflow/WorkflowPanel.vue'
import WorkflowTree from '@/admin/components/workflow/WorkflowTree.vue'
import TestRun, { type TestRunResult } from '@/admin/components/workflow/TestRun.vue'
import VersionList, { type VersionRow } from '@/admin/components/workflow/VersionList.vue'

const props = defineProps<{
  workflow: {
    id: string
    name: string
    mode: 'off' | 'draft' | 'automatic'
    stopped: boolean
    resettable: boolean
    publishedVersion: number | null
    draftVersion: number | null
    revision: string | null
    graph: WorkflowGraph | null
    update: TemplateUpdateData | null
  }
  versions: VersionRow[]
  autoSend: boolean
  workflowsPaused: boolean
  studio: { channels: Channel[]; ai: boolean; projectTypes: string[]; shortNoticeDays: number; stages: { key: string; name: string }[]; sampleCase: { id: string; label: string } | null; testCases: { id: string; label: string }[] }
}>()

const { t, te } = useI18n()
const sampleCase = props.studio.sampleCase

const EMPTY: WorkflowGraph = {
  schema_version: 1,
  nodes: [{ id: 'start', type: 'trigger', params: { kind: 'event', event: 'inquiry_received', filters: [] } }],
}

const history = shallowRef(createHistory(props.workflow.graph ? withEmptyTexts(toRaw(props.workflow.graph)) : EMPTY))
const graph = computed(() => history.value.present)
const savedJson = ref(JSON.stringify(graph.value))
const dirty = computed(() => JSON.stringify(graph.value) !== savedJson.value)
// What this tab's graph is based on: the draft revision, else the live one. A props reload (the header switch) may bring a newer
// revision without its graph, so it moves only together with the graph: on load and on this tab's own save.
const baseRevision = ref(props.workflow.revision)
const loadNewerOpen = ref(false)
const saving = ref(false)

const desktop = useMediaQuery('(min-width: 768px)')
const canvas = useTemplateRef<InstanceType<typeof WorkflowCanvas>>('canvas')
const selectedId = ref<string | null>(null)
const pendingDelete = ref<WorkflowNode | null>(null)
// Its own flag: the dialog closes before the action's click runs, so closing must not forget the node.
const deleteOpen = ref(false)
const confirmClose = ref(false)

const unlocked = ref(false)
const locked = computed(() => props.workflow.publishedVersion !== null && props.workflow.draftVersion === null && !unlocked.value)
const nextVersion = computed(() => props.workflow.draftVersion ?? Math.max(0, ...props.versions.map((v) => v.version)) + 1)
const runningOn = (version: number | null) => props.versions.find((v) => v.version === version)?.runningCount ?? 0

const publishText = computed(() => {
  const running = runningOn(props.workflow.publishedVersion)

  return [
    t('workflowEditor.publishBody', { version: nextVersion.value }),
    props.workflow.mode === 'off' ? t('workflowEditor.publishSwitchesOn', { mode: t(`automations.modes.${props.workflow.mode}`) }) : '',
    running ? t('workflowEditor.publishRunning', { n: running, v: props.workflow.publishedVersion }, running) : '',
    t('workflowEditor.publishRules'),
  ].filter(Boolean).join(' ')
})
const canActivate = computed(() => !locked.value && (dirty.value || props.workflow.draftVersion !== null))

const statusText = computed(() => {
  if (props.workflow.stopped) return t('automations.status.errorStop')

  const status = t(isActive(props.workflow.mode) ? 'automations.status.active' : 'automations.status.paused')

  return props.workflowsPaused ? t('automations.status.global', { status }) : status
})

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
const publishMode = ref('draft')
const discardOpen = ref(false)
const resetOpen = ref(false)
const rulesOpen = ref(false)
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
  nextTick(() => document.querySelector<HTMLElement>(`[data-node-id="${id}"]`)?.focus({ preventScroll: true }))
}

const mailId = ref<string | null>(null)
const mail = computed(() => {
  const node = mailId.value ? nodeById(graph.value, mailId.value) : undefined
  return node?.type === 'action' && node.params.kind === 'message' ? { id: node.id, node, params: node.params } : undefined
})
const mailCases = sampleCase ? [sampleCase] : []

function openMail(id: string) {
  selectedId.value = id
  mailId.value = id
}

function closeMail() {
  const id = mailId.value
  mailId.value = null
  nextTick(() => document.querySelector<HTMLElement>(`[data-node-id="${id}"]`)?.focus({ preventScroll: true }))
}

function applyMail(text: MailText) {
  if (mail.value) commit(setParams(graph.value, mail.value.id, { ...mail.value.params, ...text }))
  closeMail()
}

const panelOpen = computed(() => desktop.value && (!!selected.value || !!testResult.value || showVersions.value))
watch(selectedId, (id) => id && nextTick(() => canvas.value?.reveal(id)))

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
  remove: (node: WorkflowNode) => {
    if (edgesOf(node).length !== 2) return doRemove(node)
    pendingDelete.value = node
    deleteOpen.value = true
  },
  update: (id: string, params: WorkflowNode['params'], key?: string) => {
    const node = nodeById(graph.value, id)
    if (!node || JSON.stringify(node.params) === JSON.stringify(params)) return
    const lost = paramsLoss(graph.value, id, params)
    const next = setParams(graph.value, id, params)
    history.value = key ? edit(history.value, next, key) : push(history.value, next)
    if (lost) offerUndo(t('workflowEditor.replaced', { n: lost }))
  },
  closePanel,
  openMail,
})

const removedCount = computed(() => (pendingDelete.value ? subtreeSize(graph.value, pendingDelete.value.id) - 1 : 0))

const leave = () => router.visit('/workflows')
const close = () => (dirty.value ? (confirmClose.value = true) : leave())

function refuse() {
  announcement.value = ''
  fresh.value = new Set()
  const id = firstErrorNodeId(graph.value, errors.value)
  if (id) {
    selectedId.value = id
    nextTick(() => document.querySelector<HTMLElement>(`[data-node-id="${id}"]`)?.focus({ preventScroll: true }))
  }
  nextTick(() => (announcement.value = t('workflowEditor.errors', { n: errors.value.length })))
}

function activate() {
  if (errors.value.length) return refuse()
  publishMode.value = 'draft'
  publishOpen.value = true
}

const conflict = () =>
  toast.error(t('workflowEditor.conflict'), { action: { label: t('workflowEditor.loadNewer'), onClick: () => (loadNewerOpen.value = true) } })

const failed = (errors: Record<string, string>) => (errors.revision ? conflict() : toast.error(Object.values(errors)[0] ?? t('workflowEditor.run.failed')))

const loadNewer = () => router.get(`/workflows/${props.workflow.id}`, {}, { preserveScroll: true, preserveState: false })

function publish() {
  const post = () =>
    router.post(
      `/workflows/${props.workflow.id}/veroeffentlichen`,
      { mode: publishMode.value, expected_revision: baseRevision.value },
      { preserveScroll: true, preserveState: 'errors', onError: failed },
    )
  if (dirty.value) save(post)
  else post()
}

const duplicate = () => router.post(`/workflows/${props.workflow.id}/duplizieren`, { to_editor: true })
const resetToStandard = () => router.post(`/workflows/${props.workflow.id}/zuruecksetzen`, { expected_revision: baseRevision.value }, { preserveState: 'errors', onError: failed })

const discardDraft = () => router.delete(`/workflows/${props.workflow.id}/entwurf`, { data: { expected_revision: baseRevision.value }, preserveScroll: true, preserveState: 'errors', onError: failed })

async function runTest(testCase = testResult.value?.case.id) {
  if (errors.value.length) return refuse()
  testing.value = true
  try {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? ''
    const response = await fetch(`/workflows/${props.workflow.id}/testlauf`, {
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

// The answer to this tab's own request is the only outcome it trusts: a flashed error reaches whichever tab of the session reloads first.
// Anything but a clear answer leaves base and changes as they are, so the next save conflicts rather than overwrites.
async function save(done?: () => void) {
  if (hasEmptyNumber(graph.value, errors.value)) return refuse()
  const sent = JSON.stringify(graph.value)
  saving.value = true
  try {
    const response = await fetch(`/workflows/${props.workflow.id}/entwurf`, {
      method: 'PUT',
      headers: { ...xsrfHeader(), 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ graph: graph.value, expected_revision: baseRevision.value }),
    })
    if (response.status === 409) return conflict()
    const body = await response.json()
    if (response.status === 422) return toast.error(Object.values<string[]>(body.errors ?? {}).flat()[0] ?? body.message)
    if (!response.ok || typeof body.revision !== 'string') throw new Error(String(response.status))
    savedJson.value = sent
    baseRevision.value = body.revision
    // The reload brings what the header and lists show; graph and base of this tab are set once and stay.
    if (done) done()
    else router.reload({ only: ['workflow', 'versions'] })
  } catch {
    toast.error(t('workflowEditor.notSaved'))
  } finally {
    saving.value = false
  }
}

function onKey(event: KeyboardEvent) {
  if (mailId.value) return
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

onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

const GUARDRAILS = ['draft', 'stopOnReply', 'facts', 'consent'] as const
</script>

<template>
  <div class="flex h-dvh flex-col bg-background text-foreground">
    <header class="flex items-center gap-2 border-b border-rule px-4 py-2 max-sm:flex-wrap">
      <h1 class="m-0 min-w-24 truncate text-body font-semibold max-sm:flex-1" :title="workflow.name">{{ workflow.name }}</h1>
      <div class="contents max-sm:order-1 max-sm:flex max-sm:basis-full max-sm:flex-wrap max-sm:items-center max-sm:gap-2">
      <WorkflowSwitch :workflow-id="workflow.id" :name="workflow.name" :mode="workflow.mode" :auto-send="autoSend" :globally-paused="workflowsPaused" />
      <span class="flex-none text-small text-ink-2">{{ statusText }}</span>
      <Chip v-if="workflow.publishedVersion !== null">{{ $t('workflowEditor.versionChip', { n: workflow.publishedVersion }) }}</Chip>
      <Chip v-if="!locked && (workflow.draftVersion !== null || dirty)" tone="info">{{ $t('workflowEditor.draftChip', { n: nextVersion }) }}</Chip>
      <button v-if="errors.length" type="button" class="flex-none rounded-[var(--r-sm)]" :title="errors.map((e) => readable(e).message).join('\n')" @click="refuse">
        <Chip tone="danger">{{ $t('workflowEditor.errors', { n: errors.length }) }}</Chip>
      </button>
      </div>
      <div class="ml-auto flex items-center gap-4 max-sm:gap-2">
        <template v-if="desktop">
          <Button variant="ghost" type="button" class="max-xl:hidden max-sm:h-11" :disabled="!sampleCase || testing" @click="runTest()">{{ $t('workflowEditor.testRun') }}</Button>
          <Button variant="ghost" type="button" class="max-xl:hidden" :aria-expanded="showVersions" @click="openVersions">{{ $t('workflowEditor.versionsButton') }}</Button>
          <Button v-if="locked" type="button" class="max-sm:h-11" @click="unlocked = true">{{ $t('workflowEditor.editNew') }}</Button>
          <template v-else>
            <Button v-if="workflow.draftVersion !== null" variant="ghost" type="button" class="max-xl:hidden" @click="discardOpen = true">{{ $t('workflowEditor.discardChanges') }}</Button>
            <Button variant="ghost" type="button" class="max-xl:hidden" :disabled="!dirty || saving" @click="save()">{{ $t('workflowEditor.saveDraft') }}</Button>
            <Button type="button" class="max-sm:h-11" :disabled="!canActivate || saving" @click="activate">{{ $t('workflowEditor.activate') }}</Button>
          </template>
        </template>
        <DropdownMenu>
          <DropdownMenuTrigger as-child>
            <Button variant="ghost" size="icon" type="button" class="max-sm:size-11" :aria-label="$t('workflowEditor.more')"><EllipsisVertical /></Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="end">
            <DropdownMenuItem class="max-md:hidden max-sm:min-h-11 xl:hidden" :disabled="!sampleCase || testing" @select="runTest()">{{ $t('workflowEditor.testRun') }}</DropdownMenuItem>
            <DropdownMenuItem class="max-sm:min-h-11 xl:hidden" @select="openVersions">{{ $t('workflowEditor.versionsButton') }}</DropdownMenuItem>
            <template v-if="!locked">
              <DropdownMenuItem v-if="workflow.draftVersion !== null" class="max-md:hidden max-sm:min-h-11 xl:hidden" @select="discardOpen = true">{{ $t('workflowEditor.discardChanges') }}</DropdownMenuItem>
              <DropdownMenuItem class="max-md:hidden max-sm:min-h-11 xl:hidden" :disabled="!dirty || saving" @select="save()">{{ $t('workflowEditor.saveDraft') }}</DropdownMenuItem>
            </template>
            <DropdownMenuItem as-child class="max-sm:min-h-11"><Link :href="`/workflows/${workflow.id}/laeufe`">{{ $t('automations.viewRuns') }}</Link></DropdownMenuItem>
            <DropdownMenuItem class="max-sm:min-h-11" @select="duplicate">{{ $t('automations.duplicate') }}</DropdownMenuItem>
            <DropdownMenuItem v-if="workflow.resettable" class="max-sm:min-h-11" @select="resetOpen = true">{{ $t('automations.reset') }}</DropdownMenuItem>
            <DropdownMenuItem class="max-sm:min-h-11" @select="rulesOpen = true">{{ $t('workflowEditor.rules') }}</DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>
        <span v-if="desktop" class="h-4 w-px bg-line-hover" aria-hidden="true" />
        <Button variant="ghost" size="icon" type="button" class="max-sm:size-11" :aria-label="$t('common.close')" @click="close"><X /></Button>
      </div>
    </header>

    <div v-if="workflow.update && !dirty" class="border-b border-rule bg-sunk px-4 py-2">
      <TemplateUpdate :workflow-id="workflow.id" :name="workflow.name" :update="workflow.update" :base="baseRevision" @conflict="conflict" />
    </div>
    <p class="sr-only" aria-live="polite">{{ errors.length ? $t('workflowEditor.errors', { n: errors.length }) : '' }}</p>
    <p class="sr-only" aria-live="assertive">{{ announcement }}</p>
    <p v-if="locked" class="m-0 border-b border-rule bg-sunk px-4 py-2 text-small">
      {{ $t('workflowEditor.locked', { v: workflow.publishedVersion }) }}
      <template v-if="runningOn(workflow.publishedVersion)">{{ $t('workflowEditor.lockedRunning', { n: runningOn(workflow.publishedVersion), v: workflow.publishedVersion }, runningOn(workflow.publishedVersion)) }}</template>
    </p>
    <ul v-if="graphErrors.length" class="m-0 list-none border-b border-rule bg-late-bg px-4 py-2">
      <li v-for="error in graphErrors" :key="error.code" class="text-small text-destructive">{{ error.message }}</li>
    </ul>

    <div class="flex min-h-0 flex-1">
      <WorkflowCanvas v-if="desktop" ref="canvas" :panel-open="panelOpen" @background="selectedId && closePanel()">
        <ol :aria-label="workflow.name" class="m-0 flex list-none flex-col items-center p-0">
          <WorkflowTree v-if="trigger" :node-id="trigger.id" />
        </ol>
        <template #tools>
          <Button variant="ghost" size="icon" type="button" :disabled="!canUndo(history)" :aria-label="$t('common.undo')" @click="undo"><Undo2 /></Button>
          <Button variant="ghost" size="icon" type="button" :disabled="!canRedo(history)" :aria-label="$t('workflowEditor.redo')" @click="redo"><Redo2 /></Button>
        </template>
        <template #panel>
          <WorkflowPanel v-if="selected" :key="selected.id" :node="selected" />
          <TestRun v-else-if="testResult" :result="testResult" :graph="graph" :cases="studio.testCases" @case="runTest" @close="testResult = null" />
          <VersionList v-else-if="showVersions" :workflow-id="workflow.id" :versions="versions" :base="baseRevision" :dirty="dirty" @error="failed" @close="showVersions = false" />
        </template>
      </WorkflowCanvas>
      <main v-else class="min-w-0 flex-1 overflow-auto bg-sunk">
        <VersionList v-if="showVersions" :workflow-id="workflow.id" :versions="versions" :base="baseRevision" :dirty="dirty" class="m-4 rounded-[var(--r)] border border-rule bg-background" @error="failed" @close="showVersions = false" />
        <p class="m-0 px-4 pt-4 text-small text-muted-foreground">{{ $t('workflowEditor.mobileHint') }}</p>
        <div class="p-4">
          <ol :aria-label="workflow.name" class="m-0 flex w-full list-none flex-col items-center p-0">
            <WorkflowTree v-if="trigger" :node-id="trigger.id" />
          </ol>
        </div>
      </main>
    </div>

    <MailEditor
      v-if="desktop && mail"
      :key="mail.id"
      :workflow-id="workflow.id"
      :title="blockTitle(t, mail.node)"
      :path="[workflow.name, ...stepPath(t, graph, mail.id)].join(' › ')"
      :badge="locked ? null : $t('workflowEditor.draftChip', { n: nextVersion })"
      :locked="locked"
      :channel="mail.params.channel"
      :text="{ subject: mail.params.channel === 'mail' ? mail.params.subject : undefined, body: mail.params.body }"
      :cases="mailCases"
      :subject-error="errors.find((e) => e.nodeId === mail!.id && e.field === 'params.subject')?.message"
      :body-error="errors.find((e) => e.nodeId === mail!.id && e.field === 'params.body')?.message"
      @done="applyMail"
      @close="closeMail"
    />

    <AlertDialog v-model:open="deleteOpen">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ pendingDelete ? $t('workflowEditor.deleteTitle', { title: blockTitle(t, pendingDelete) }) : '' }}</AlertDialogTitle>
          <AlertDialogDescription>{{ $t('workflowEditor.deleteBody', { n: removedCount }) }}</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction class="max-sm:h-11" tone="destructive" @click="pendingDelete && doRemove(pendingDelete)">{{ $t('common.delete') }}</AlertDialogAction>
          <AlertDialogCancel class="max-sm:h-11">{{ $t('common.cancel') }}</AlertDialogCancel>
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
          <AlertDialogAction class="max-sm:h-11" @click="publish">{{ $t('workflowEditor.publish', { n: nextVersion }) }}</AlertDialogAction>
          <AlertDialogCancel class="max-sm:h-11">{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <AlertDialog v-model:open="loadNewerOpen">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('workflowEditor.loadNewerTitle') }}</AlertDialogTitle>
          <AlertDialogDescription>{{ $t('workflowEditor.loadNewerBody') }}</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction class="max-sm:h-11" tone="destructive" @click="loadNewer">{{ $t('workflowEditor.loadNewer') }}</AlertDialogAction>
          <AlertDialogCancel class="max-sm:h-11">{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <AlertDialog v-model:open="discardOpen">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('workflowEditor.discardTitle', { n: workflow.draftVersion }) }}</AlertDialogTitle>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction class="max-sm:h-11" tone="destructive" @click="discardDraft">{{ $t('workflowEditor.discard') }}</AlertDialogAction>
          <AlertDialogCancel class="max-sm:h-11">{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <AlertDialog v-model:open="resetOpen">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('workflowEditor.resetTitle') }}</AlertDialogTitle>
          <AlertDialogDescription>{{ workflow.draftVersion === null ? $t('workflowEditor.resetBodyNew', { n: nextVersion }) : $t('workflowEditor.resetBody', { n: workflow.draftVersion }) }}</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction class="max-sm:h-11" tone="destructive" @click="resetToStandard">{{ $t('workflowEditor.resetConfirm') }}</AlertDialogAction>
          <AlertDialogCancel class="max-sm:h-11">{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <AlertDialog v-model:open="rulesOpen">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('workflowEditor.rules') }}</AlertDialogTitle>
        </AlertDialogHeader>
        <AlertDialogBody>
          <ul class="m-0 flex list-disc flex-col gap-2 pl-4">
            <li v-for="key in GUARDRAILS" :key="key" class="text-body">{{ $t(`workflowEditor.guardrail.${key}`) }}</li>
          </ul>
        </AlertDialogBody>
        <AlertDialogFooter>
          <AlertDialogCancel class="max-sm:h-11">{{ $t('common.close') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <AlertDialog v-model:open="confirmClose">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('workflowEditor.unsavedTitle') }}</AlertDialogTitle>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction class="max-sm:h-11" @click="save(leave)">{{ $t('common.save') }}</AlertDialogAction>
          <AlertDialogAction class="max-sm:h-11" tone="destructive" @click="leave">{{ $t('workflowEditor.discard') }}</AlertDialogAction>
          <AlertDialogCancel class="max-sm:h-11">{{ $t('common.back') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <Toaster position="bottom-right" rich-colors />
  </div>
</template>
