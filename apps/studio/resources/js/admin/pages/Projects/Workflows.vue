<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import ProjectShell from '@/admin/components/crm/ProjectShell.vue'
import Empty from '@/ui/page/Empty.vue'
import Chip from '@/ui/page/Chip.vue'
import RailItem from '@/ui/page/RailItem.vue'
import RailSection from '@/ui/page/RailSection.vue'
import { ChoiceGroup } from '@/ui/choice-group'
import { studioTime } from '@/admin/lib/dates'
import { logKind, logMatches, logReason, logResult, waitName } from '@/admin/lib/workflowLog'

type Entry = {
  id: string
  at: string
  result: string
  source: 'workflow' | 'reminder'
  workflow: string | null
  step: string | null
  takenOver: boolean
  kind: string | null
  wait: Record<string, unknown> | null
  channel: string | null
  reason: string | null
  reasonCode: string | null
  version: number | null
  draftId: string | null
}

const props = defineProps<{
  header: App.Crm.Screens.CaseHeaderData
  entries: Entry[]
  planned: { workflow: string; step: string | null; wait: Record<string, unknown> | null; takenOver: boolean; at: string | null; event: string | null }[]
  workflowsOn: boolean
  paused: boolean
}>()

const { t, te } = useI18n()

const FILTERS = ['sent', 'draft', 'skipped', 'stopped', 'failed'] as const
const filter = ref('')
const filters = computed(() => [{ value: '', label: t('workflowLog.all') }, ...FILTERS.map((value) => ({ value, label: t(`workflowLog.result.${value}`) }))])
const shown = computed(() => props.entries.filter((entry) => logMatches(filter.value, entry.result, entry.kind)))

const kind = (entry: Entry) => (entry.wait ? null : logKind(t, te, entry.kind))
const tag = (entry: Entry) => (entry.channel && te(`drafts.channel.${entry.channel}`) ? t(`drafts.channel.${entry.channel}`) : kind(entry))
const step = (entry: Entry) => (entry.wait ? waitName(t, entry.wait) : entry.step)
const reason = (entry: Entry) => logReason(t, entry.reason, entry.reasonCode, entry.wait)

const origin = (item: { workflow: string | null; step: string | null; source?: string }) =>
  [item.workflow, item.step].filter(Boolean).join(' · ')

const page = usePage()
const at = (iso: string) => studioTime(iso, page.props.studioTimezone)
const when = (step: { at: string | null; event: string | null }) => (step.at ? at(step.at) : t(step.event ? 'workflowLog.waitsForEvent' : 'workflowLog.waitsForInvoice'))
</script>

<template>
  <AdminLayout :active="header.isBooked ? 'projekte' : 'anfragen'">
    <ProjectShell :header="header" active="workflows">
      <div class="@container">
      <div class="grid items-start gap-8" :class="{ '@[900px]:grid-cols-[minmax(0,1fr)_320px]': planned.length }">
        <section class="min-w-0">
          <div v-if="paused" class="mb-4 rounded-[7px] bg-due-bg py-2 pr-2 pl-3 text-small text-due">
            <b class="font-semibold">{{ $t('workflowLog.pausedTitle') }}</b> {{ $t('workflowLog.pausedText') }}
          </div>

          <template v-if="entries.length">
            <ChoiceGroup v-model="filter" class="mb-4" :options="filters" />

            <ul class="m-0 list-none p-0">
              <li v-for="entry in shown" :key="entry.id" class="grid grid-cols-[136px_minmax(0,1fr)_auto] items-baseline gap-4 border-b border-rule py-2">
                <span class="text-small tabular-nums text-ink-2">{{ at(entry.at) }}</span>
                <div class="min-w-0">
                  <b class="block font-semibold">{{ [logResult(t, entry.result, entry.kind), origin({ ...entry, step: step(entry) })].filter(Boolean).join(': ') }}</b>
                  <span class="text-small text-ink-2">
                    {{ [tag(entry) !== kind(entry) && kind(entry), reason(entry), entry.version && $t('workflowLog.version', { version: entry.version }), entry.takenOver && $t('workflowLog.takenOver')].filter(Boolean).join(' · ') }}
                  </span>
                  <Link v-if="entry.draftId" class="ml-2 text-small text-ring no-underline hover:underline" :href="`/posteingang/entwuerfe?entwurf=${entry.draftId}`">{{ $t('workflowLog.review') }}</Link>
                </div>
                <Chip v-if="tag(entry)">{{ tag(entry) }}</Chip>
              </li>
            </ul>

            <Empty v-if="!shown.length" :text="$t(`workflowLog.none.${filter}`)">
              <button type="button" class="cursor-pointer border-0 bg-transparent p-0 text-body text-ring hover:underline" @click="filter = ''">{{ $t('workflowLog.clearFilter') }}</button>
            </Empty>
          </template>

          <Empty v-else-if="workflowsOn" :text="$t('workflowLog.newTitle')">
            <p v-if="planned[0]" class="m-0 w-full text-body text-ink-2">
              {{ $t('workflowLog.nextStep', { workflow: planned[0].workflow, date: when(planned[0]) }) }}
            </p>
            <Link class="text-ring no-underline hover:underline" href="/workflows">{{ $t('drafts.viewWorkflows') }}</Link>
          </Empty>

          <Empty v-else :text="$t('workflowLog.offTitle')">
            <p class="m-0 w-full text-body text-ink-2">{{ $t('workflowLog.offText') }}</p>
            <Link class="text-ring no-underline hover:underline" href="/workflows">{{ $t('drafts.viewWorkflows') }}</Link>
          </Empty>
        </section>

        <aside v-if="planned.length">
          <RailSection :title="$t('workflowLog.plannedTitle')">
            <RailItem v-for="(step, index) in planned" :key="index" :title="origin({ ...step, step: step.step ?? (step.wait ? waitName(t, step.wait) : null) })" :meta="[when(step), step.takenOver && $t('workflowLog.takenOver')].filter(Boolean).join(' · ')" />
          </RailSection>
        </aside>
      </div>
      </div>
    </ProjectShell>
  </AdminLayout>
</template>
