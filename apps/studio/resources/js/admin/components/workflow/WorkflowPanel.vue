<script setup lang="ts">
import { computed, inject, onMounted, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { X } from 'lucide-vue-next'
import type { WorkflowNode } from '@/lib/workflow/graph'
import type { Condition } from '@/lib/workflow/registry'
import { blockTitle } from '@/lib/workflow/summary'
import { Button } from '@/ui/button'
import Chip from '@/ui/page/Chip.vue'
import ActionForm from './ActionForm.vue'
import ConditionRows from './ConditionRows.vue'
import FieldNumber from './FieldNumber.vue'
import FieldSelect from './FieldSelect.vue'
import PlaceholderText from './PlaceholderText.vue'
import TriggerForm from './TriggerForm.vue'
import WaitForm from './WaitForm.vue'
import { editorKey } from './context'

type BranchParams = Extract<WorkflowNode, { type: 'branch' }>['params']
type CalendarParams = Extract<WorkflowNode, { type: 'calendar' }>['params']

const props = defineProps<{ node: WorkflowNode }>()

const { t } = useI18n()
const editor = inject(editorKey)!

const root = useTemplateRef<HTMLElement>('root')

onMounted(() => root.value?.focus())

const update = (params: WorkflowNode['params'], key?: string) => editor.update(props.node.id, params, key)

// Errors that no field of the form shows.
const loose = computed(() => editor.errorsOf(props.node.id).filter((e) => !/^params\.[^.]+$/.test(e.field ?? '')))

const mail = computed(() => (props.node.type === 'action' && props.node.params.kind === 'message' ? props.node.params : null))
const matches = (['all', 'any'] as const).map((value) => ({ value, label: t(`workflowEditor.conditionForm.${value}`) }))
</script>

<template>
  <aside ref="root" tabindex="-1" class="flex flex-col gap-4 overflow-auto p-4 outline-none" :aria-label="$t('workflowEditor.panel')" @keydown.esc="editor.closePanel()">
    <div class="flex items-center justify-between gap-2">
      <Chip>{{ blockTitle(t, node) }}</Chip>
      <Button variant="ghost" size="icon" type="button" :aria-label="$t('common.close')" @click="editor.closePanel()"><X /></Button>
    </div>

    <div v-if="mail" class="flex flex-col gap-4">
      <div v-if="mail.channel === 'mail'" class="flex flex-col gap-2">
        <p class="m-0 text-small font-semibold">{{ $t('workflowEditor.fields.message.subject') }}</p>
        <p class="m-0 break-words text-body"><PlaceholderText :text="mail.subject ?? ''" /></p>
        <p v-if="editor.fieldError(node.id, 'subject')" class="m-0 text-small text-destructive">{{ editor.fieldError(node.id, 'subject') }}</p>
      </div>
      <div class="flex flex-col gap-2">
        <p class="m-0 text-small font-semibold">{{ $t('workflowEditor.fields.message.body') }}</p>
        <p class="m-0 line-clamp-3 whitespace-pre-line break-words text-small text-muted-foreground"><PlaceholderText :text="mail.body" /></p>
        <p v-if="editor.fieldError(node.id, 'body')" class="m-0 text-small text-destructive">{{ editor.fieldError(node.id, 'body') }}</p>
      </div>
      <Button variant="outline" class="self-start" type="button" @click="editor.openMail(node.id)">{{ $t('workflowEditor.mail.edit') }}</Button>
    </div>

    <fieldset :disabled="editor.locked.value" class="m-0 flex min-w-0 flex-col gap-4 border-0 p-0">
      <TriggerForm v-if="node.type === 'trigger'" :node="node" @update="update" />
      <ActionForm v-else-if="node.type === 'action'" :node="node" @update="update" />
      <WaitForm v-else-if="node.type === 'wait'" :node="node" @update="update" />
      <div v-else-if="node.type === 'branch'" class="flex flex-col gap-4">
        <FieldSelect v-if="node.params.rules.length > 1" :model-value="node.params.match" :options="matches" :aria-label="$t('workflowEditor.conditionForm.match')" @update:model-value="(match) => update({ ...node.params, match } as BranchParams)" />
        <ConditionRows :model-value="node.params.rules" :min="1" :add-label="$t('workflowEditor.conditionForm.add')" :project-types="editor.projectTypes" @update:model-value="(rules: Condition[]) => update({ ...node.params, rules } as BranchParams)" />
      </div>
      <FieldNumber v-else-if="node.type === 'calendar'" :model-value="node.params.short_notice_days ?? editor.shortNoticeDays" :label="$t('workflowEditor.calendarDays')" :min="1" :max="365" :error="editor.fieldError(node.id, 'short_notice_days')" @update:model-value="(short_notice_days) => update({ ...node.params, short_notice_days } as CalendarParams)" />
    </fieldset>

    <ul v-if="loose.length" class="m-0 list-none p-0">
      <li v-for="error in loose" :key="error.code + (error.field ?? '')" class="text-small text-destructive">{{ error.message }}</li>
    </ul>

    <div class="flex flex-wrap items-center gap-2">
      <Button type="button" @click="editor.closePanel()">{{ $t('workflowEditor.done') }}</Button>
    </div>
  </aside>
</template>
