<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import Empty from '@/ui/page/Empty.vue'
import { Button } from '@/ui/button'
import { ChoiceGroup } from '@/ui/choice-group'
import { relativeAgo } from '@/admin/lib/workflowList'

const props = defineProps<{
  workflow: { id: string; name: string }
  timezone: string
  runs: { id: string; case: { id: string; name: string } | null; status: 'running' | 'waiting' | 'done' | 'stopped' | 'failed'; at: string; version: number; retryable: boolean }[]
}>()

const { t } = useI18n()
const STATUSES = ['running', 'waiting', 'done', 'stopped', 'failed'] as const
const filter = ref('')
const filters = computed(() => [{ value: '', label: t('automations.runsAll') }, ...STATUSES.map((value) => ({ value, label: t(`automations.runStatus.${value}`) }))])
const shown = computed(() => props.runs.filter((run) => !filter.value || run.status === filter.value))

const retry = (runId: string) => router.post(`/workflows/${props.workflow.id}/laeufe/${runId}/wiederholen`, {}, { preserveScroll: true })

const absoluteTime = (at: string) => new Date(at).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short', timeZone: props.timezone })
</script>

<template>
  <AdminLayout active="workflows">
    <FormShell :kicker="$t('automations.title')" kicker-href="/workflows" :title="$t('automations.runsTitle', { name: workflow.name })" wide>
      <ChoiceGroup v-if="runs.length" v-model="filter" class="mb-4" :options="filters" />
      <ul v-if="shown.length" class="m-0 list-none overflow-hidden p-0 surface-card">
        <li v-for="run in shown" :key="run.id" class="flex flex-wrap items-center gap-x-4 border-b border-rule px-4 py-1 last:border-b-0">
          <Link v-if="run.case" :href="`/auftraege/${run.case.id}/automationen`" class="min-h-11 min-w-0 flex-[1_1_16rem] content-center truncate text-body text-foreground no-underline hover:underline">{{ run.case.name }}</Link>
          <span v-else class="flex-[1_1_16rem]" />
          <span class="text-small" :class="run.status === 'failed' ? 'text-destructive' : 'text-ink-2'">{{ $t(`automations.runStatus.${run.status}`) }}</span>
          <span class="text-small text-ink-2" :title="absoluteTime(run.at)">{{ relativeAgo(run.at) ?? $t('automations.lastRun.justNow') }}</span>
          <span class="text-small text-faint">{{ $t('automations.runVersion', { n: run.version }) }}</span>
          <Button v-if="run.retryable" class="max-sm:h-11" variant="secondary" type="button" @click="retry(run.id)">{{ $t('automations.retryRun') }}</Button>
        </li>
      </ul>
      <Empty v-else-if="!runs.length" :text="$t('automations.noRuns')" />
      <Empty v-else :text="$t(`automations.runNone.${filter}`)">
        <button type="button" class="cursor-pointer border-0 bg-transparent p-0 text-body text-ring hover:underline" @click="filter = ''">{{ $t('workflowLog.clearFilter') }}</button>
      </Empty>
    </FormShell>
  </AdminLayout>
</template>
