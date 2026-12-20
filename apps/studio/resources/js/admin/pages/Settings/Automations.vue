<script setup lang="ts">
/*
 * Alle Regeln nach Projektverlauf gruppiert: der Auslöser im Klartext unter dem Namen, wer
 * sie hört, die Bedingung und der letzte Lauf. Bearbeitet wird eine Regel
 * auf ihrer eigenen Seite — hier steht nur, was man vergleicht.
 */
import { computed } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import Empty from '@/ui/page/Empty.vue'
import SettingsNav from '@/admin/components/settings/SettingsNav.vue'
import { Button } from '@/ui/button'
import { Switch } from '@/ui/switch'
import { Textarea } from '@/ui/textarea'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import Chip from '@/ui/page/Chip.vue'
import { timezoneLabel } from '@/admin/lib/timezones'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { EllipsisVertical } from 'lucide-vue-next'
import TemplateUpdate, { type TemplateUpdateData } from '@/admin/components/workflow/TemplateUpdate.vue'

const props = defineProps<{
  rules?: App.Automation.Data.AutomationRuleData[]
  notSent: { id: string; case: { id: string; name: string } | null; rule: string | null; date: string }[]
  timezone: string
  workflows: { id: string; name: string; mode: 'off' | 'draft' | 'automatic' | 'paused'; resettable: boolean; update: TemplateUpdateData | null }[]
  workflowsPaused: boolean
  careMails: { basis: 'opt_out' | 'opt_in'; notice: string | null; defaultNotice: string }
  canManageWorkflows: boolean
  autoSend: boolean
}>()

const groups = computed(() => {
  const byGroup = new Map<string, App.Automation.Data.AutomationRuleData[]>()
  for (const rule of [...(props.rules ?? [])].sort((a, b) => a.order - b.order)) byGroup.set(rule.group, [...(byGroup.get(rule.group) ?? []), rule])

  return [...byGroup]
})

const paused = (rule: App.Automation.Data.AutomationRuleData) => !rule.isActive || (rule.recipient === 'client' && !rule.previewed)
const modeLabel = (rule: App.Automation.Data.AutomationRuleData) => {
  if (rule.lastRunFailed) return 'automations.error'
  if (props.workflowsPaused || paused(rule)) return 'automations.modes.paused'

  return rule.recipient === 'client' ? 'automations.modes.draft' : 'automations.modes.automatic'
}
const create = () => router.post('/einstellungen/automationen')
const createWorkflow = () => router.post('/einstellungen/workflows')
const pause = (paused: boolean) => router.patch('/einstellungen/workflows/pause', { paused }, { preserveScroll: true })
const careMails = useForm({ basis: props.careMails.basis, notice: props.careMails.notice ?? props.careMails.defaultNotice })
const saveCareMails = () => careMails.patch('/einstellungen/workflows/pflege-mails', { preserveScroll: true })
const setMode = (id: string, mode: string) => router.patch(`/einstellungen/workflows/${id}`, { mode }, { preserveScroll: true })
const duplicate = (id: string) => router.post(`/einstellungen/workflows/${id}/duplizieren`, {}, { preserveScroll: true })
const reset = (id: string) => router.post(`/einstellungen/workflows/${id}/zuruecksetzen`, {}, { preserveScroll: true })
</script>

<template>
  <AdminLayout active="einstellungen">
    <FormShell
      :kicker="$t('settings.kicker')" :title="$t('automations.title')" wide
    >
      <template #head>
        <div class="ml-auto flex items-center gap-2">
          <Button v-if="canManageWorkflows" type="button" @click="createWorkflow">
            <svg viewBox="0 0 24 24"><path d="M12 5v14M5 12h14" /></svg>
            {{ $t('automations.newWorkflow') }}
          </Button>
          <Button v-if="rules" variant="secondary" type="button" @click="create">
            {{ $t('automations.add') }}
          </Button>
        </div>
      </template>

      <template #nav><SettingsNav active="automations" /></template>

      <div class="min-w-0">
        <p v-if="timezone === 'UTC'" class="m-0 mb-8 text-body">
          {{ $t('automations.utcHint') }}
          <Link class="text-foreground underline underline-offset-2" href="/einstellungen/allgemein">{{ $t('automations.changeTimezone') }}</Link>
        </p>
        <section v-if="canManageWorkflows" class="mb-8">
          <h2 class="m-0 mb-2 text-small font-semibold text-foreground">{{ $t('automations.workflows') }}</h2>
          <div class="overflow-hidden surface-card">
            <div class="flex items-center gap-4 border-b border-rule px-4 py-1 last:border-b-0">
              <Switch id="sw-workflows-paused" :model-value="workflowsPaused" @update:model-value="(v) => pause(Boolean(v))" />
              <label class="min-h-11 flex-1 content-center text-body" for="sw-workflows-paused">{{ $t('automations.pauseAll') }}</label>
            </div>
            <div v-for="workflow in workflows" :key="workflow.id" class="flex items-center gap-4 border-b border-rule px-4 py-1 last:border-b-0">
              <Link :href="`/einstellungen/workflows/${workflow.id}`" class="min-h-11 min-w-0 flex-1 content-center truncate text-body text-foreground no-underline hover:underline">{{ workflow.name }}</Link>
              <TemplateUpdate v-if="workflow.update" :workflow-id="workflow.id" :name="workflow.name" :update="workflow.update" />
              <Select :model-value="workflow.mode" @update:model-value="(v) => setMode(workflow.id, String(v))">
                <SelectTrigger class="w-48" :aria-label="workflow.name"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem v-for="mode in ['off', 'draft', 'automatic', 'paused']" :key="mode" :value="mode" :disabled="mode === 'automatic' && !autoSend">
                    {{ $t(`automations.modes.${mode}`) }}
                    <template #hint>
                      <span v-if="mode === 'automatic' && !autoSend" class="text-small text-faint">{{ $t('automations.autoLocked') }}</span>
                      <span v-else-if="mode !== 'automatic'" class="text-small text-faint">{{ $t(`automations.modeHints.${mode}`) }}</span>
                    </template>
                  </SelectItem>
                </SelectContent>
              </Select>
              <DropdownMenu>
                <DropdownMenuTrigger as-child>
                  <Button variant="ghost" size="icon" type="button" :aria-label="$t('automations.workflowActions', { name: workflow.name })">
                    <EllipsisVertical />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                  <DropdownMenuItem @select="duplicate(workflow.id)">{{ $t('automations.duplicate') }}</DropdownMenuItem>
                  <DropdownMenuItem v-if="workflow.resettable" @select="reset(workflow.id)">{{ $t('automations.reset') }}</DropdownMenuItem>
                </DropdownMenuContent>
              </DropdownMenu>
            </div>
          </div>
        </section>

        <section v-if="notSent.length" class="mb-8">
          <h2 class="m-0 mb-2 text-small font-semibold text-foreground">{{ $t('automations.notSent') }}</h2>
          <div class="overflow-hidden surface-card">
            <div v-for="item in notSent" :key="item.id" class="flex items-center gap-4 border-b border-rule px-4 py-1 last:border-b-0">
              <Link v-if="item.case" :href="`/auftraege/${item.case.id}`" class="min-h-11 min-w-0 flex-1 content-center truncate text-body text-foreground no-underline hover:underline">{{ item.case.name }}</Link>
              <span v-else class="flex-1" />
              <span class="text-small text-ink-2">{{ item.rule }}</span>
              <span class="text-small text-faint">{{ item.date }}</span>
            </div>
          </div>
        </section>

        <section v-if="canManageWorkflows" class="mb-8">
          <h2 class="m-0 mb-2 text-small font-semibold text-foreground">{{ $t('automations.careMails') }}</h2>
          <form class="flex flex-col gap-4 surface-card p-4" @submit.prevent="saveCareMails">
            <div class="flex flex-col gap-2">
              <label class="text-small font-semibold" for="care-mail-basis">{{ $t('automations.careMailBasisLabel') }}</label>
              <Select v-model="careMails.basis">
                <SelectTrigger id="care-mail-basis" class="w-full"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem v-for="basis in ['opt_out', 'opt_in']" :key="basis" :value="basis">{{ $t(`automations.careMailBasis.${basis}`) }}</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div class="flex flex-col gap-2">
              <label class="text-small font-semibold" for="care-mail-notice">{{ $t('automations.careMailNotice') }}</label>
              <Textarea id="care-mail-notice" v-model="careMails.notice" rows="4" />
            </div>
            <Button class="self-start" variant="secondary" type="submit" :disabled="careMails.processing || !careMails.isDirty">{{ $t('common.save') }}</Button>
          </form>
        </section>

        <Empty v-if="rules && !rules.length">
          <Button variant="secondary" type="button" @click="create">{{ $t('automations.add') }}</Button>
        </Empty>

        <template v-else-if="rules">
          <section v-for="[group, list] in groups" :key="group" class="mb-6 last:mb-0">
            <h2 class="m-0 mb-2 text-small  font-semibold text-foreground">{{ group }}</h2>
            <div class="overflow-hidden surface-card">
              <div
                v-for="rule in list"
                :key="rule.id"
                class="relative flex flex-wrap items-center gap-x-4 border-b border-rule px-4 py-1 last:border-b-0 hover:bg-sunk"
              >
                <Link class="min-h-11 min-w-0 flex-[1_1_16rem] content-center text-foreground no-underline after:absolute after:inset-0" :href="`/einstellungen/automationen/${rule.id}`">
                  <span class="block truncate text-body font-semibold">{{ rule.name }}</span>
                  <span class="block truncate text-small text-ink-2">{{ rule.triggerLabel }}</span>
                </Link>

                <div class="flex max-w-full min-w-0 flex-wrap items-center gap-x-4 text-small text-ink-2">
                  <span>{{ rule.recipientLabel }}</span>
                  <span v-if="rule.conditionLabel">{{ rule.conditionLabel }}</span>
                  <span v-if="rule.lastRunLabel" class="flex items-center gap-2" :class="rule.lastRunFailed ? 'text-destructive' : 'text-faint'">
                    <span v-if="rule.lastRunFailed" class="size-1.5 flex-none rounded-full bg-destructive" />
                    {{ rule.lastRunLabel }}
                  </span>
                  <Link v-if="rule.drafts > 0" class="relative z-10 inline-flex min-h-11 items-center text-foreground underline underline-offset-2" href="/posteingang">{{ $t('automations.draftsOpen', rule.drafts) }}</Link>
                  <Chip
                    :tone="rule.lastRunFailed ? 'danger' : workflowsPaused || paused(rule) ? 'neutral' : 'success'"
                  >{{ $t(modeLabel(rule)) }}</Chip>
                </div>
              </div>
            </div>
          </section>

          <Link class="mt-4 inline-flex min-h-11 items-center text-small text-faint underline underline-offset-2" href="/einstellungen/allgemein">{{ $t('automations.timezone', { zone: timezoneLabel(timezone) }) }}</Link>
        </template>
      </div>
    </FormShell>
  </AdminLayout>
</template>
