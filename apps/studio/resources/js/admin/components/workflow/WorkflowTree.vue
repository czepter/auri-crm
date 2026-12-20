<script setup lang="ts">
import { computed, inject } from 'vue'
import { edgesOf, joinOf, nodeById, targetOf } from '@/lib/workflow/edit'
import type { EdgeName } from '@/lib/workflow/graph'
import EdgeConnector from './EdgeConnector.vue'
import WorkflowCard from './WorkflowCard.vue'
import { editorKey } from './context'

const props = withDefaults(defineProps<{ nodeId: string; path?: string[]; stop?: string[] }>(), { path: () => [], stop: () => [] })

const LABELS: Record<EdgeName, string> = {
  next: '',
  then: 'workflowEditor.yes',
  else: 'workflowEditor.else',
  on_event: 'workflowEditor.onEvent',
  on_timeout: 'workflowEditor.onTimeout',
  free: 'workflowEditor.calendarEdges.free',
  booked: 'workflowEditor.calendarEdges.booked',
  short_notice: 'workflowEditor.calendarEdges.short_notice',
}

const editor = inject(editorKey)!
const node = computed(() => nodeById(editor.graph.value, props.nodeId))
const edges = computed(() => (node.value ? edgesOf(node.value) : []))
const branching = computed(() => edges.value.length > 1)
const below = computed(() => [...props.path, props.nodeId])

// A step several branches lead to renders once, below the branches, by the level that first sees it.
const meets = computed(() => joinOf(editor.graph.value, props.nodeId))
const join = computed(() => (meets.value && !props.stop.includes(meets.value) && !below.value.includes(meets.value) ? meets.value : null))
const stops = computed(() => (join.value ? [...props.stop, join.value] : props.stop))

const target = (edge: EdgeName) => {
  const id = node.value ? targetOf(node.value, edge) : undefined
  return id && !below.value.includes(id) && nodeById(editor.graph.value, id) ? id : undefined
}

const ends = (edge: EdgeName) => stops.value.includes(target(edge) ?? '')

const side = computed(() => editor.editable.value)
</script>

<template>
  <li v-if="node" :class="['m-0 flex list-none flex-col items-center p-0', side ? '' : 'w-full gap-2']">
    <WorkflowCard :node="node" />
    <span v-if="branching && side" class="h-6 w-px bg-line-hover" aria-hidden="true" />
    <div
      v-if="edges.length"
      :class="branching ? (side ? 'grid auto-cols-fr grid-flow-col' : 'flex w-full flex-col gap-4') : side ? 'flex flex-col items-center' : 'flex w-full flex-col gap-2'"
    >
      <div
        v-for="(edge, i) in edges"
        :key="edge"
        :role="branching ? 'group' : undefined"
        :aria-label="branching ? $t('workflowEditor.branchGroup', { label: $t(LABELS[edge]) }) : undefined"
        :class="
          branching
            ? side
              ? 'relative flex flex-col items-center px-4'
              : 'flex flex-col gap-2 border-l border-line-hover pl-4'
            : side
              ? 'flex flex-col items-center'
              : 'flex w-full flex-col gap-2'
        "
      >
        <span v-if="branching && side" :class="['absolute top-0 h-px bg-line-hover', i === 0 ? 'left-1/2 right-0' : i === edges.length - 1 ? 'left-0 right-1/2' : 'left-0 right-0']" aria-hidden="true" />
        <span v-if="branching && side" class="h-6 w-px bg-line-hover" aria-hidden="true" />
        <p v-if="branching" class="m-0 rounded-[var(--r-sm)] bg-sunk-2 px-2 py-1 text-small font-semibold text-muted-foreground">{{ $t(LABELS[edge]) }}</p>
        <EdgeConnector v-if="side" :parent-id="node.id" :edge="edge" />
        <ol v-if="!ends(edge)" :class="['m-0 flex list-none flex-col items-center p-0', side ? '' : 'w-full']">
          <WorkflowTree v-if="target(edge)" :node-id="target(edge)!" :path="below" :stop="stops" />
          <li v-else :class="['m-0 list-none rounded-[var(--r)] border border-dashed border-destructive p-4 text-small text-destructive', side ? 'w-[340px]' : 'w-full']">
            {{ editor.openEdgeError(node.id)?.message ?? $t('workflowEditor.openEdge') }}
          </li>
        </ol>
        <span v-if="meets && side" :class="['absolute bottom-0 h-px bg-line-hover', i === 0 ? 'left-1/2 right-0' : i === edges.length - 1 ? 'left-0 right-1/2' : 'left-0 right-0']" aria-hidden="true" />
        <span v-if="meets && side" class="mt-auto h-6 w-px bg-line-hover" aria-hidden="true" />
      </div>
    </div>
    <template v-if="join">
      <span v-if="side" class="h-6 w-px bg-line-hover" aria-hidden="true" />
      <ol :class="['m-0 flex list-none flex-col items-center p-0', side ? '' : 'w-full']">
        <WorkflowTree :node-id="join" :path="below" :stop="stop" />
      </ol>
    </template>
  </li>
</template>
