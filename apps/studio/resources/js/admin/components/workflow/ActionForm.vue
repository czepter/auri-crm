<script setup lang="ts">
import { computed, inject } from 'vue'
import { useI18n } from 'vue-i18n'
import { fieldsOf } from '@/lib/workflow/fields'
import type { WorkflowNode } from '@/lib/workflow/graph'
import { ACTIONS, type ActionKind } from '@/lib/workflow/registry'
import { ChoiceGroup } from '@/ui/choice-group'
import { Field } from '@/ui/field'
import { Label } from '@/ui/label'
import { Switch } from '@/ui/switch'
import FieldNumber from './FieldNumber.vue'
import FieldSelect from './FieldSelect.vue'
import PlaceholderField from './PlaceholderField.vue'
import AiToggle from './AiToggle.vue'
import { editorKey } from './context'

type Action = Extract<WorkflowNode, { type: 'action' }>

const GUARDRAILS = ['draft', 'stopOnReply', 'facts', 'consent'] as const

const props = defineProps<{ node: Action }>()
const emit = defineEmits<{ update: [params: Action['params'], key?: string] }>()

const { t } = useI18n()
const editor = inject(editorKey)!

const params = computed(() => props.node.params as Record<string, unknown> & { kind: ActionKind })
const message = computed(() => params.value.kind === 'message')
// A message's subject and text are written in the full-screen mail editor.
const fields = computed(() => fieldsOf(params.value.kind, params.value).filter((f) => !(message.value && (f.type === 'text' || f.type === 'textarea'))))
const placeholders = computed(() => ACTIONS[params.value.kind].placeholders)
const channels = computed(() =>
  (['mail', 'whatsapp'] as const).map((value) => ({ value, label: t(`workflowEditor.channels.${value}`), disabled: !editor.channels.includes(value) && params.value.channel !== value })),
)
const choices = computed(() => ({ 'set_status.stage': editor.stages.map((s) => ({ value: s.key, label: s.name })) }) as Record<string, { value: string; label: string }[]>)

const label = (name: string) => t(`workflowEditor.fields.${params.value.kind}.${name}`)
const error = (name: string) => editor.fieldError(props.node.id, name)
const set = (name: string, value: unknown, typed = false) =>
  emit('update', { ...params.value, [name]: value } as Action['params'], typed ? `${props.node.id}:${name}` : undefined)

function setActive(active: boolean) {
  const { off: _, ...rest } = params.value
  emit('update', (active ? rest : { ...rest, off: true }) as Action['params'])
}

function setChannel(channel: string) {
  const { subject: _, ...rest } = params.value
  emit('update', (channel === 'mail' ? { ...rest, channel, subject: '' } : { ...rest, channel }) as Action['params'])
}

const options = (name: string, values: readonly string[]) =>
  choices.value[`${params.value.kind}.${name}`] ?? values.map((value) => ({ value, label: t(`workflowEditor.fieldOptions.${params.value.kind}.${name}.${value}`) }))
</script>

<template>
  <div class="flex flex-col gap-4">
    <Field v-slot="{ id }" class="flex-row items-center justify-between max-sm:min-h-11">
      <Label :for="id">{{ $t('workflowEditor.stepActive') }}</Label>
      <Switch :id="id" :model-value="params.off !== true" @update:model-value="setActive" />
    </Field>
    <ChoiceGroup v-if="message" :model-value="String(params.channel)" :label="$t('workflowEditor.channel')" :options="channels" @update:model-value="setChannel" />
    <template v-for="field in fields" :key="field.name">
      <PlaceholderField
        v-if="field.type === 'text' || field.type === 'textarea'"
        :model-value="String(params[field.name] ?? '')"
        :label="label(field.name)"
        :placeholders="field.picker ? placeholders : []"
        :multiline="field.type === 'textarea'"
        :error="error(field.name)"
        @update:model-value="(v) => set(field.name, v, true)"
      />
      <FieldNumber v-else-if="field.type === 'number'" :model-value="Number(params[field.name] ?? 0)" :label="label(field.name)" :min="field.min" :max="field.max" :error="error(field.name)" @update:model-value="(v) => set(field.name, v, true)" />
      <FieldSelect v-else-if="field.type === 'select'" :model-value="String(params[field.name] ?? '')" :options="options(field.name, field.options ?? [])" :label="label(field.name)" :error="error(field.name)" @update:model-value="(v) => set(field.name, v)" />
      <AiToggle v-else-if="field.name === 'ai'" :model-value="params.ai === true" :label="label(field.name)" @update:model-value="(v) => set(field.name, v)" />
      <Field v-else v-slot="{ id }" class="flex-row items-center justify-between">
        <Label :for="id">{{ label(field.name) }}</Label>
        <Switch :id="id" :model-value="params[field.name] === true" @update:model-value="(v) => set(field.name, v)" />
      </Field>
    </template>
    <p v-if="params.kind === 'manual_send'" class="m-0 text-small text-muted-foreground">{{ $t('workflowEditor.manualSendHint', { channel: $t(`workflowEditor.fieldOptions.manual_send.channel.${params.channel}`) }) }}</p>
    <div v-if="message" class="flex flex-col gap-2 rounded-[var(--r-sm)] bg-sunk p-4">
      <p class="m-0 text-small font-semibold">{{ $t('workflowEditor.guardrailsFixed') }}</p>
      <p class="m-0 text-small text-muted-foreground">{{ GUARDRAILS.map((key) => $t(`workflowEditor.guardrail.${key}`)).join(', ') }}</p>
    </div>
  </div>
</template>
