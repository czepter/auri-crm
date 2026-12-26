<script setup lang="ts">
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'
import { useI18n } from 'vue-i18n'
import { Link, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import Empty from '@/ui/page/Empty.vue'
import { Button } from '@/ui/button'
import { Input } from '@/ui/input'
import { Field } from '@/ui/field'
import { Dialog, DialogBody, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'
import { Textarea } from '@/ui/textarea'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import Chip from '@/ui/page/Chip.vue'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { EllipsisVertical, TriangleAlert } from 'lucide-vue-next'
import TemplateUpdate, { type TemplateUpdateData } from '@/admin/components/workflow/TemplateUpdate.vue'
import WorkflowSwitch from '@/admin/components/workflow/WorkflowSwitch.vue'
import { isActive, relativeAgo, sortWorkflows, type LastRun, type Stopped, type WorkflowMode } from '@/admin/lib/workflowList'

const props = defineProps<{
  notSent: { id: string; case: { id: string; name: string } | null; rule: string | null; date: string }[]
  timezone: string
  workflows: { id: string; name: string; mode: WorkflowMode; stopped: Stopped | null; resettable: boolean; update: TemplateUpdateData | null; revision: string | null; draftVersion: number | null; nextVersion: number; lastRun: LastRun | null }[]
  workflowsPaused: boolean
  careMails: { basis: 'opt_out' | 'opt_in'; notice: string | null; defaultNotice: string }
  canManageWorkflows: boolean
  autoSend: boolean
}>()

const i18n = useI18n()

const newOpen = ref(false)
const newForm = useForm({ name: '' })
const createWorkflow = () => newForm.post('/workflows')
const pause = (paused: boolean) => router.patch('/workflows/pause', { paused }, { preserveScroll: true })
const careMails = useForm({ basis: props.careMails.basis, notice: props.careMails.notice ?? props.careMails.defaultNotice })
const saveCareMails = () => careMails.patch('/workflows/pflege-mails', { preserveScroll: true })
const duplicate = (id: string) => router.post(`/workflows/${id}/duplizieren`, {}, { preserveScroll: true })
// Each workflow's base moves only with a successful action (a full reload), so a conflict cannot be clicked past.
const bases = ref<Record<string, string | null>>(Object.fromEntries(props.workflows.map((w) => [w.id, w.revision])))
const baseOf = (workflow: { id: string; revision: string | null }) => (workflow.id in bases.value ? bases.value[workflow.id]! : workflow.revision)
const conflict = () => toast.error(i18n.t('workflowEditor.conflict'))
const resetting = ref<{ id: string; revision: string | null; draftVersion: number | null; nextVersion: number } | null>(null)
const resetOpen = ref(false)
const askReset = (workflow: { id: string; revision: string | null; draftVersion: number | null; nextVersion: number }) => {
  resetting.value = workflow
  resetOpen.value = true
}
const reset = () =>
  resetting.value &&
  router.post(`/workflows/${resetting.value.id}/zuruecksetzen`, { expected_revision: baseOf(resetting.value) }, {
    preserveScroll: true,
    preserveState: 'errors',
    onError: (errors) => (errors.revision ? conflict() : toast.error(Object.values(errors)[0] ?? '')),
  })
const deleting = ref<{ id: string; name: string } | null>(null)
const deleteOpen = ref(false)
const destroy = () => deleting.value && router.delete(`/workflows/${deleting.value.id}`, { preserveScroll: true })

const sorted = computed(() => sortWorkflows(props.workflows))
const resumeWorkflow = (id: string) => router.post(`/workflows/${id}/fortsetzen`, {}, { preserveScroll: true })
const statusText = (mode: WorkflowMode, stopped: Stopped | null) => {
  if (stopped) return i18n.t('automations.status.errorStop')

  const status = i18n.t(isActive(mode) ? 'automations.status.active' : 'automations.status.paused')

  return props.workflowsPaused ? i18n.t('automations.status.global', { status }) : status
}
const absoluteTime = (at: string) => new Date(at).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short', timeZone: props.timezone })
const agoText = (at: string) => relativeAgo(at) ?? i18n.t('automations.lastRun.justNow')
</script>

<template>
  <AdminLayout active="workflows">
    <FormShell
      :title="$t('automations.title')" wide
    >
      <template #head>
        <div class="ml-auto flex items-center gap-2">
          <Button v-if="canManageWorkflows" class="max-sm:h-11" type="button" @click="newOpen = true">
            <svg viewBox="0 0 24 24"><path d="M12 5v14M5 12h14" /></svg>
            {{ $t('automations.newWorkflow') }}
          </Button>
        </div>
      </template>

      <div class="min-w-0">
        <p v-if="timezone === 'UTC'" class="m-0 mb-8 text-body">
          {{ $t('automations.utcHint') }}
          <Link class="text-foreground max-sm:inline-flex max-sm:min-h-11 max-sm:items-center underline underline-offset-2" href="/einstellungen/allgemein">{{ $t('automations.changeTimezone') }}</Link>
        </p>
        <section v-if="canManageWorkflows" class="mb-8">
          <div class="mb-2 flex items-center justify-between gap-4">
            <h2 class="m-0 text-small font-semibold text-foreground">{{ $t('automations.workflows') }}</h2>
            <Button v-if="!workflowsPaused" class="max-sm:h-11" variant="secondary" type="button" @click="pause(true)">{{ $t('automations.pauseAll') }}</Button>
          </div>
          <div v-if="workflowsPaused" role="status" class="mb-4 flex flex-wrap items-center justify-between gap-4 rounded-[var(--r-sm)] bg-due-bg px-4 py-2 text-body text-due">
            <span>{{ $t('automations.pausedBanner') }}</span>
            <Button class="max-sm:h-11" variant="secondary" type="button" @click="pause(false)">{{ $t('automations.resume') }}</Button>
          </div>
          <Empty v-if="!workflows.length" :text="$t('automations.noWorkflows')" />
          <ul v-else class="m-0 list-none overflow-hidden p-0 surface-card">
            <li v-for="workflow in sorted" :key="workflow.id" class="grid grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-x-4 border-b border-rule px-4 py-2 last:border-b-0 sm:grid-cols-[auto_minmax(0,1fr)_12rem_20rem_auto]">
              <WorkflowSwitch :workflow-id="workflow.id" :name="workflow.name" :mode="workflow.mode" :auto-send="autoSend" :globally-paused="workflowsPaused" />
              <div class="flex min-w-0 flex-col items-start">
                <Link :href="`/workflows/${workflow.id}`" class="min-h-11 max-w-full content-center truncate text-body text-foreground no-underline hover:underline">{{ workflow.name }}</Link>
                <Chip v-if="workflow.draftVersion !== null" tone="info">{{ $t('workflowEditor.draftChip', { n: workflow.draftVersion }) }}</Chip>
                <TemplateUpdate v-if="workflow.update" :workflow-id="workflow.id" :name="workflow.name" :update="workflow.update" :base="baseOf(workflow)" @conflict="conflict" />
              </div>
              <div class="flex flex-wrap items-center gap-x-2 text-small text-ink-2 max-sm:col-span-2 max-sm:col-start-2 sm:contents">
                <span class="flex flex-col items-start">
                  <span :class="{ 'text-destructive': workflow.stopped }">{{ statusText(workflow.mode, workflow.stopped) }}</span>
                  <span v-if="workflow.stopped">{{ $t('automations.stoppedFailures', { n: workflow.stopped.failures }) }}</span>
                  <Button v-if="workflow.stopped && canManageWorkflows" class="max-sm:h-11" variant="secondary" type="button" @click="resumeWorkflow(workflow.id)">{{ $t('automations.resume') }}</Button>
                </span>
                <span class="sm:hidden" aria-hidden="true">·</span>
                <span v-if="!workflow.lastRun" class="text-faint">{{ $t('automations.lastRun.never') }}</span>
                <span v-else class="flex flex-wrap items-center gap-x-2" :class="{ 'text-destructive': workflow.lastRun.failed }">
                  <span :title="absoluteTime(workflow.lastRun.at)">{{ agoText(workflow.lastRun.at) }}</span>
                  <span aria-hidden="true">·</span>
                  <span v-if="workflow.lastRun.failed" class="inline-flex items-center gap-1"><TriangleAlert class="size-4" aria-hidden="true" />{{ $t('automations.runStatus.failed') }}</span>
                  <span v-else>{{ $t(`automations.runStatus.${workflow.lastRun.status}`) }}</span>
                  <Link v-if="workflow.lastRun.failed && workflow.lastRun.case" :href="`/auftraege/${workflow.lastRun.case}/automationen`" class="inline-flex min-h-11 items-center text-foreground underline underline-offset-2">{{ $t('automations.lastRun.view') }}</Link>
                </span>
              </div>
              <DropdownMenu>
                <DropdownMenuTrigger as-child>
                  <Button class="max-sm:col-start-3 max-sm:row-start-1 max-sm:size-11" variant="ghost" size="icon" type="button" :aria-label="$t('automations.workflowActions', { name: workflow.name })">
                    <EllipsisVertical />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                  <DropdownMenuItem as-child class="max-sm:min-h-11"><Link :href="`/workflows/${workflow.id}/laeufe`">{{ $t('automations.viewRuns') }}</Link></DropdownMenuItem>
                  <DropdownMenuItem class="max-sm:min-h-11" @select="duplicate(workflow.id)">{{ $t('automations.duplicate') }}</DropdownMenuItem>
                  <DropdownMenuItem v-if="workflow.resettable" class="max-sm:min-h-11" @select="askReset(workflow)">{{ $t('automations.reset') }}</DropdownMenuItem>
                  <DropdownMenuItem class="max-sm:min-h-11" @select="(deleting = workflow), (deleteOpen = true)">{{ $t('common.delete') }}</DropdownMenuItem>
                </DropdownMenuContent>
              </DropdownMenu>
            </li>
          </ul>
          <AlertDialog v-model:open="resetOpen">
            <AlertDialogContent>
              <AlertDialogHeader>
                <AlertDialogTitle>{{ $t('workflowEditor.resetTitle') }}</AlertDialogTitle>
                <AlertDialogDescription v-if="resetting">{{ resetting.draftVersion === null ? $t('workflowEditor.resetBodyNew', { n: resetting.nextVersion }) : $t('workflowEditor.resetBody', { n: resetting.draftVersion }) }}</AlertDialogDescription>
              </AlertDialogHeader>
              <AlertDialogFooter>
                <AlertDialogAction class="max-sm:h-11" tone="destructive" @click="reset">{{ $t('workflowEditor.resetConfirm') }}</AlertDialogAction>
                <AlertDialogCancel class="max-sm:h-11">{{ $t('common.cancel') }}</AlertDialogCancel>
              </AlertDialogFooter>
            </AlertDialogContent>
          </AlertDialog>
          <Dialog v-model:open="newOpen">
            <DialogContent>
              <DialogHeader>
                <DialogTitle>{{ $t('automations.newWorkflow') }}</DialogTitle>
              </DialogHeader>
              <DialogBody>
                <form id="new-workflow-form" @submit.prevent="createWorkflow">
                  <Field v-slot="{ id }" :label="$t('automations.workflowName')" :error="newForm.errors.name">
                    <Input :id="id" v-model="newForm.name" class="max-sm:h-11" type="text" maxlength="120" required />
                  </Field>
                </form>
              </DialogBody>
              <DialogFooter>
                <Button class="max-sm:h-11" type="submit" form="new-workflow-form" :disabled="newForm.processing">{{ $t('automations.createWorkflow') }}</Button>
                <Button class="max-sm:h-11" variant="secondary" type="button" @click="newOpen = false">{{ $t('common.cancel') }}</Button>
              </DialogFooter>
            </DialogContent>
          </Dialog>
          <AlertDialog v-model:open="deleteOpen">
            <AlertDialogContent>
              <AlertDialogHeader>
                <AlertDialogTitle>{{ $t('automations.deleteTitle', { name: deleting?.name }) }}</AlertDialogTitle>
              </AlertDialogHeader>
              <AlertDialogFooter>
                <AlertDialogAction class="max-sm:h-11" tone="destructive" @click="destroy">{{ $t('common.delete') }}</AlertDialogAction>
                <AlertDialogCancel class="max-sm:h-11">{{ $t('common.cancel') }}</AlertDialogCancel>
              </AlertDialogFooter>
            </AlertDialogContent>
          </AlertDialog>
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
                <SelectTrigger id="care-mail-basis" class="w-full max-sm:h-11"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem class="max-sm:min-h-11" v-for="basis in ['opt_out', 'opt_in']" :key="basis" :value="basis">{{ $t(`automations.careMailBasis.${basis}`) }}</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div class="flex flex-col gap-2">
              <label class="text-small font-semibold" for="care-mail-notice">{{ $t('automations.careMailNotice') }}</label>
              <Textarea id="care-mail-notice" v-model="careMails.notice" rows="4" />
            </div>
            <Button class="self-start max-sm:h-11" variant="secondary" type="submit" :disabled="careMails.processing || !careMails.isDirty">{{ $t('common.save') }}</Button>
          </form>
        </section>
      </div>
    </FormShell>
  </AdminLayout>
</template>
