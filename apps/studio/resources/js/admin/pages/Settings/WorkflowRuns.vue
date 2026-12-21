<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import Empty from '@/ui/page/Empty.vue'
import { relativeAgo } from '@/admin/lib/workflowList'

const props = defineProps<{
  workflow: { id: string; name: string }
  timezone: string
  runs: { id: string; case: { id: string; name: string } | null; status: 'running' | 'waiting' | 'done' | 'stopped' | 'failed'; at: string; version: number }[]
}>()

const absoluteTime = (at: string) => new Date(at).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short', timeZone: props.timezone })
</script>

<template>
  <AdminLayout active="workflows">
    <FormShell :kicker="$t('automations.title')" kicker-href="/workflows" :title="$t('automations.runsTitle', { name: workflow.name })" wide>
      <ul v-if="runs.length" class="m-0 list-none overflow-hidden p-0 surface-card">
        <li v-for="run in runs" :key="run.id" class="flex flex-wrap items-center gap-x-4 border-b border-rule px-4 py-1 last:border-b-0">
          <Link v-if="run.case" :href="`/auftraege/${run.case.id}/automationen`" class="min-h-11 min-w-0 flex-[1_1_16rem] content-center truncate text-body text-foreground no-underline hover:underline">{{ run.case.name }}</Link>
          <span v-else class="flex-[1_1_16rem]" />
          <span class="text-small" :class="run.status === 'failed' ? 'text-destructive' : 'text-ink-2'">{{ $t(`automations.runStatus.${run.status}`) }}</span>
          <span class="text-small text-ink-2" :title="absoluteTime(run.at)">{{ relativeAgo(run.at) ?? $t('automations.lastRun.justNow') }}</span>
          <span class="text-small text-faint">{{ $t('automations.runVersion', { n: run.version }) }}</span>
        </li>
      </ul>
      <Empty v-else :text="$t('automations.noRuns')" />
    </FormShell>
  </AdminLayout>
</template>
