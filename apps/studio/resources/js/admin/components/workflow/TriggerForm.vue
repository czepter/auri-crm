<script setup lang="ts">
import { computed, inject } from 'vue'
import { useI18n } from 'vue-i18n'
import { triggerAs } from '@/lib/workflow/edit'
import type { WorkflowNode } from '@/lib/workflow/graph'
import { TRIGGER_EVENTS, YEARLY_ANCHORS } from '@/lib/workflow/registry'
import { ChoiceGroup } from '@/ui/choice-group'
import ConditionRows from './ConditionRows.vue'
import FieldSelect from './FieldSelect.vue'
import { editorKey } from './context'

type Trigger = Extract<WorkflowNode, { type: 'trigger' }>

const props = defineProps<{ node: Trigger }>()
const emit = defineEmits<{ update: [params: Trigger['params']] }>()

const { t } = useI18n()
const editor = inject(editorKey)!

const params = computed(() => props.node.params)
const patch = (change: object) => emit('update', { ...params.value, ...change } as Trigger['params'])
const kinds = computed(() =>
  (['event', 'yearly', ...(params.value.kind === 'schedule' ? ['schedule'] : [])] as const).map((value) => ({ value, label: t(`workflowEditor.triggerForm.kinds.${value}`) })),
)
const events = TRIGGER_EVENTS.map((value) => ({ value, label: t(`workflowEditor.events.${value}`) }))
const anchors = YEARLY_ANCHORS.map((value) => ({ value, label: t(`workflowEditor.anchors.${value}`) }))
const every = (['quarter', 'year'] as const).map((value) => ({ value, label: t(`workflowEditor.span.${value}`) }))
</script>

<template>
  <div class="flex flex-col gap-4">
    <ChoiceGroup :model-value="params.kind" :label="$t('workflowEditor.triggerForm.kind')" :options="kinds" @update:model-value="(v) => emit('update', triggerAs(params, v as Trigger['params']['kind']))" />
    <FieldSelect v-if="params.kind === 'event'" :model-value="params.event" :options="events" :label="$t('workflowEditor.triggerForm.event')" :error="editor.fieldError(node.id, 'event')" @update:model-value="(event) => patch({ event })" />
    <FieldSelect v-else-if="params.kind === 'yearly'" :model-value="params.anchor" :options="anchors" :label="$t('workflowEditor.triggerForm.anchor')" :error="editor.fieldError(node.id, 'anchor')" @update:model-value="(anchor) => patch({ anchor })" />
    <FieldSelect v-else :model-value="params.every" :options="every" :aria-label="$t('workflowEditor.triggerForm.kinds.schedule')" @update:model-value="(v) => patch({ every: v })" />
    <section v-if="params.kind !== 'schedule'" class="flex flex-col gap-2">
      <h3 class="m-0 text-small font-semibold">{{ $t('workflowEditor.triggerForm.filters') }}</h3>
      <ConditionRows :model-value="params.filters" :min="0" :add-label="$t('workflowEditor.triggerForm.addFilter')" :project-types="editor.projectTypes" @update:model-value="(filters) => patch({ filters })" />
    </section>
  </div>
</template>
