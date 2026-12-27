<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Link, usePage } from '@inertiajs/vue3'
import { X } from 'lucide-vue-next'
import type { WorkflowGraph } from '@/lib/workflow/graph'
import { nodeById } from '@/lib/workflow/edit'
import { blockTitle, branchAnswer, resultText, summary } from '@/lib/workflow/summary'
import { Button } from '@/ui/button'
import { studioTime } from '@/admin/lib/dates'
import FieldSelect from './FieldSelect.vue'

export interface TestRunResult {
  case: { id: string; label: string }
  steps: { nodeId: string; at: string; result: string | null; reason: string | null; until: string | null; calendar?: string | null; facts?: string[]; anchor?: string | null }[]
  missing: string[]
  unsupported: string[]
}

const props = defineProps<{ result: TestRunResult; graph: WorkflowGraph; cases: { id: string; label: string }[] }>()
defineEmits<{ close: []; case: [id: string] }>()

const { t } = useI18n()

const page = usePage()
const when = (iso: string) => studioTime(iso, page.props.studioTimezone)

const anchors = (keys: string[]) => keys.map((key) => t(`workflowEditor.anchors.${key}`)).join(', ')

const reason = (step: TestRunResult['steps'][number]) => {
  const what = step.facts?.length ? step.facts.join(', ') : step.anchor ? t(`workflowEditor.anchors.${step.anchor}`) : ''
  return step.reason && what ? `${step.reason}: ${what}` : step.reason ?? ''
}
const missing = computed(() => props.result.missing.filter((key) => key !== 'campaign_date'))
const noCampaign = computed(() => props.result.missing.includes('campaign_date'))

const rows = computed(() =>
  props.result.steps.map((step, index) => {
    const node = nodeById(props.graph, step.nodeId)
    const answer = node ? branchAnswer(t, node, props.result.steps[index + 1]?.nodeId) : ''
    return {
      ...step,
      title: node ? blockTitle(t, node) : step.nodeId,
      text: node ? summary(t, node, props.graph) : '',
      outcome: step.result === 'checked'
        ? (step.calendar ?? '')
        : [answer, step.result ? resultText(t, node, step.result) : '', reason(step)].filter(Boolean).join(' · '),
    }
  }),
)
</script>

<template>
  <aside class="flex flex-col gap-4 overflow-auto p-4" :aria-label="$t('workflowEditor.testRun')">
    <div class="flex items-center justify-between gap-2">
      <h2 class="m-0 min-w-0 truncate text-body font-semibold">{{ $t('workflowEditor.run.title', { label: result.case.label }) }}</h2>
      <Button variant="ghost" size="icon" type="button" :aria-label="$t('common.close')" @click="$emit('close')"><X /></Button>
    </div>
    <FieldSelect
      :model-value="result.case.id"
      :options="cases.map((c) => ({ value: c.id, label: c.label }))"
      :label="$t('workflowEditor.run.case')"
      @update:model-value="(id) => $emit('case', id)"
    />
    <p v-if="missing.length" class="m-0 text-small">{{ $t('workflowEditor.run.missing', { anchors: anchors(missing) }) }}</p>
    <p v-if="noCampaign" class="m-0 text-small">{{ $t('workflowEditor.run.noCampaign') }} <Link href="/aktionen" class="underline">{{ $t('workflowEditor.run.campaigns') }}</Link></p>
    <p v-if="result.unsupported.length" class="m-0 text-small">{{ $t('workflowEditor.run.unsupported', { anchors: anchors(result.unsupported) }) }}</p>
    <ol class="m-0 flex list-none flex-col gap-4 p-0">
      <li v-for="row in rows" :key="row.nodeId" class="flex flex-col">
        <span class="text-small font-semibold">{{ row.title }}</span>
        <span v-if="row.text" class="truncate text-small text-muted-foreground">{{ row.text }}</span>
        <span class="text-small text-muted-foreground">{{ when(row.at) }}</span>
        <span v-if="row.outcome" class="text-small">{{ row.outcome }}</span>
        <span v-if="row.until" class="text-small text-muted-foreground">{{ $t('workflowEditor.run.until', { date: when(row.until) }) }}</span>
      </li>
    </ol>
  </aside>
</template>
