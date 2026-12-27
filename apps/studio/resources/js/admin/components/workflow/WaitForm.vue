<script setup lang="ts">
import { computed, inject } from 'vue'
import { useI18n } from 'vue-i18n'
import { X } from 'lucide-vue-next'
import { waitAs } from '@/lib/workflow/edit'
import type { WorkflowNode } from '@/lib/workflow/graph'
import { ANCHORS, MAX_WAIT, WAIT_EVENTS, WAIT_UNITS, type WaitUnit } from '@/lib/workflow/registry'
import { Button } from '@/ui/button'
import { Field } from '@/ui/field'
import { RadioGroup, RadioGroupItem } from '@/ui/radio-group'
import { TimePicker } from '@/ui/time-picker'
import FieldNumber from './FieldNumber.vue'
import FieldSelect from './FieldSelect.vue'
import { editorKey } from './context'

type Wait = Extract<WorkflowNode, { type: 'wait' }>

const props = defineProps<{ node: Wait }>()
const emit = defineEmits<{ update: [params: Wait['params'], key?: string] }>()

const { t } = useI18n()
const editor = inject(editorKey)!

const params = computed(() => props.node.params)
const KINDS = ['duration', 'relative_date', 'event'] as const
const named = (units: readonly WaitUnit[]) => units.map((value) => ({ value, label: t(`workflowEditor.unitNames.${value}`) }))
const units = named(WAIT_UNITS)
const dateUnits = named(['days', 'weeks', 'months'])
const directions = (['before', 'after'] as const).map((value) => ({ value, label: t(`workflowEditor.waitForm.${value}`) }))
const anchors = ANCHORS.map((value) => ({ value, label: t(`workflowEditor.anchors.${value}`) }))
const events = WAIT_EVENTS.map((value) => ({ value, label: t(`workflowEditor.waitEvents.${value}`) }))

const patch = (change: object, key?: string) => emit('update', { ...params.value, ...change } as Wait['params'], key)
const limit = computed(() => (params.value.kind === 'event' ? params.value.timeout : undefined))
const error = (field: string) => editor.fieldError(props.node.id, field)
const key = (field: string) => `${props.node.id}:${field}`

function setTime(value: string) {
  const p = params.value
  if (p.kind === 'event') return
  const { time: _, ...rest } = p
  emit('update', (value ? { ...rest, time: value } : rest) as Wait['params'], key('time'))
}
</script>

<template>
  <RadioGroup class="gap-2" :model-value="params.kind" :aria-label="$t('workflowEditor.wait')" @update:model-value="(v) => emit('update', waitAs(params, v as Wait['params']['kind']))">
    <div v-for="kind in KINDS" :key="kind" :class="['flex flex-col gap-4 rounded-[var(--r-sm)] border p-4', params.kind === kind ? 'border-action' : 'border-rule']">
      <label class="flex cursor-pointer items-center gap-2 text-body font-semibold">
        <RadioGroupItem :value="kind" />{{ $t(`workflowEditor.blocks.wait_${kind}`) }}
      </label>

      <template v-if="params.kind === kind && params.kind !== 'event'">
        <div class="grid grid-cols-2 gap-2">
          <FieldNumber :model-value="params.amount" :label="$t('workflowEditor.waitForm.amount')" :min="params.kind === 'duration' ? 1 : 0" :max="MAX_WAIT[params.unit]" :error="error('amount')" @update:model-value="(amount) => patch({ amount }, key('amount'))" />
          <FieldSelect :model-value="params.unit" :options="params.kind === 'duration' ? units : dateUnits" :label="$t('workflowEditor.waitForm.unit')" @update:model-value="(unit) => patch({ unit })" />
        </div>
        <template v-if="params.kind === 'relative_date'">
          <FieldSelect :model-value="params.direction" :options="directions" :label="$t('workflowEditor.waitForm.direction')" @update:model-value="(direction) => patch({ direction })" />
          <FieldSelect :model-value="params.anchor" :options="anchors" :label="$t('workflowEditor.waitForm.anchor')" @update:model-value="(anchor) => patch({ anchor })" />
        </template>
        <Field v-slot="{ id }" :label="$t('workflowEditor.waitForm.time')" :error="error('time')">
          <div class="flex items-center gap-2">
            <TimePicker :id="id" class="flex-1" :model-value="params.time" :disabled="editor.locked.value" @update:model-value="setTime" />
            <Button v-if="params.time" variant="ghost" size="icon" type="button" :aria-label="$t('common.remove')" @click="setTime('')"><X /></Button>
          </div>
        </Field>
      </template>

      <template v-else-if="params.kind === kind && params.kind === 'event'">
        <FieldSelect :model-value="params.event" :options="events" :label="$t('workflowEditor.waitForm.event')" @update:model-value="(event) => patch({ event })" />
        <div class="grid grid-cols-2 items-end gap-2">
          <FieldNumber
            :model-value="limit?.amount ?? 4"
            :label="$t('workflowEditor.waitForm.limit')"
            :min="1"
            :max="MAX_WAIT[limit?.unit ?? 'days']"
            :error="error('timeout')"
            @update:model-value="(amount) => patch({ timeout: { amount, unit: limit?.unit ?? 'days' } }, key('timeout'))"
          />
          <FieldSelect :model-value="limit?.unit ?? 'days'" :options="units" :aria-label="$t('workflowEditor.waitForm.unit')" @update:model-value="(unit) => patch({ timeout: { amount: limit?.amount ?? 4, unit } })" />
        </div>
      </template>
    </div>
  </RadioGroup>
</template>
