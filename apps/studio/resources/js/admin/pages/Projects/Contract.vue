<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import ProjectShell from '@/admin/components/crm/ProjectShell.vue'
import ContractWizard from '@/admin/components/templates/ContractWizard.vue'
import DocumentEditor from '@/admin/components/templates/DocumentEditor.vue'
import DocumentPreviewPane from '@/admin/components/templates/DocumentPreviewPane.vue'
import Section from '@/ui/page/Section.vue'
import { Button } from '@/ui/button'
import { DatePicker } from '@/ui/date-picker'
import { Label } from '@/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { NONE, fromOption, toOption } from '@/lib/select'
import { dayWithWeekday } from '@/admin/lib/dates'
import { htmlToBlocks } from '@/admin/documents/blocks/importHtml'
import { serialize } from '@/admin/documents/blocks/serialize'
import type { EditorDocument, PaletteEntry } from '@/admin/documents/blocks/types'
import DocumentLayout from '@/admin/components/document/DocumentLayout.vue'
import DocumentTimeline from '@/admin/components/document/DocumentTimeline.vue'
import DocumentViews from '@/admin/components/DocumentViews.vue'
import { contractStand } from '@/admin/lib/documentState'

const props = defineProps<{
  header: App.Crm.Screens.CaseHeaderData
  templates: { value: string; label: string }[]
  contract: App.Contracts.Data.ContractData | null
  versions: App.Contracts.Data.ContractData[]
  views?: App.Documents.Data.DocumentViewData[]
  timeline: App.Documents.Data.TimelineEntryData[]
  contacts: { value: string; label: string }[]
  palette: PaletteEntry[]
  mergeFields: { path: string; sample: string }[]
  clauses: { key: string; group: string; title: string; text: string; on: boolean }[]
}>()

const { t } = useI18n()

const generate = useForm({ template: props.templates[0]?.value ?? '' })

const samples = computed(() =>
  Object.fromEntries(props.mergeFields.map((field) => [field.path, field.sample])),
)

const doc = ref<EditorDocument>(blocksOf(props.contract))

function blocksOf(contract: App.Contracts.Data.ContractData | null): EditorDocument {
  if (contract === null) return { blocks: [] }

  return (contract.blocks as EditorDocument | null) ?? htmlToBlocks(contract.body, samples.value)
}

// Saving against a sent Fassung answers with a new one — a different id, a
// different wording of record. The editor follows that row rather than
// keeping the document it was opened with.
watch(() => props.contract?.id, () => (doc.value = blocksOf(props.contract)))

// The preview reckons against this project by default; the sample values are
// the fallback for judging a placeholder that has nothing behind it yet.
const previewProject = ref<string | null>(props.header.id)

const signed = computed(() => props.versions.find((version) => version.state === 'valid' && version.signers.some((s) => s.signedAt)))

const unsigned = computed(() => props.contract?.signers.filter((entry) => !entry.signedAt) ?? [])

const status = computed<'draft' | 'sent' | 'signed'>(() => {
  if (props.contract?.state === 'draft') return 'draft'

  return props.contract?.signers.length && !unsigned.value.length ? 'signed' : 'sent'
})

const stand = computed(() => contractStand({ status: status.value, signers: props.contract?.signers ?? [], signDeadlineOn: props.contract?.signDeadlineOn ?? null }, t))

const editing = ref(false)
// The editor's save is the one dark button while it is open.
const lead = computed(() => (editing.value ? 'outline' : 'default'))
const saving = ref(false)

function save() {
  saving.value = true
  router.patch(
    `/vertraege/${props.contract!.id}`,
    { body: serialize(doc.value, 'print'), blocks: doc.value },
    { preserveScroll: true, onFinish: () => (saving.value = false) },
  )
}

function setDeadline(value: string) {
  router.patch(
    `/vertraege/${props.contract!.id}/frist`,
    { sign_deadline_on: value === '' ? null : value },
    { preserveScroll: true }
  )
}

function send() {
  if (props.contract!.signers.length) {
    router.visit(`/vertraege/${props.contract!.id}/senden`)
    return
  }

  router.post(`/vertraege/${props.contract!.id}/versenden`, {}, { preserveScroll: true })
}

function addSigner(contact: string) {
  router.post(`/vertraege/${props.contract!.id}/unterzeichner`, { contact }, { preserveScroll: true })
}

function pickSigners() {
  document.getElementById('contract-signers')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

function removeSigner(id: string) {
  router.delete(`/unterzeichner/${id}`, { preserveScroll: true })
}

function remind(id: string) {
  router.post(`/unterzeichner/${id}/erinnerung`, {}, { preserveScroll: true })
}

function remindAll(ids = unsigned.value.map((entry) => entry.id)) {
  const [id, ...rest] = ids

  router.post(`/unterzeichner/${id}/erinnerung`, {}, { preserveScroll: true, onSuccess: () => rest.length && remindAll(rest) })
}

function day(value: string | null): string {
  return dayWithWeekday(value, '') ?? ''
}

const versionLinks = computed(() => new Map(props.versions.map((version) => [version.id, version.downloadUrl])))
</script>

<template>
  <AdminLayout :active="header.isBooked ? 'projekte' : 'anfragen'">
    <ProjectShell :header="header" active="contract">
      <DocumentLayout v-if="contract" :stand="stand" :subject-title="$t('project.contractSigners')">
        <div class="flex min-w-0 flex-col gap-2">
          <div v-if="header.canManageContracts" class="flex items-center justify-end gap-2">
            <Button v-if="editing" variant="default" type="button" :disabled="saving" @click="save">
              {{ $t('project.contractSave') }}
            </Button>
            <Button variant="outline" type="button" @click="editing = !editing">
              {{ $t(editing ? 'project.contractEditDone' : 'project.contractEdit') }}
            </Button>
          </div>

          <section v-if="editing" class="flex min-w-0 flex-col">
            <div class="flex items-center gap-2 border-b border-border pb-2">
              <span class="mb-1 text-small  font-semibold text-faint">{{ $t('documentTemplates.body') }}</span>
              <span class="ml-auto text-small  text-faint">{{ $t('documentTemplates.bodyHint') }}</span>
            </div>
            <div class="mx-auto mt-6 w-full max-w-[794px] rounded-[2px] border border-border bg-white px-8 pb-8">
              <div class="-mx-8 mb-6 border-b border-dashed border-line-hover bg-sunk px-3 py-2 text-small  font-semibold text-faint">{{ $t('documentTemplates.letterhead') }}</div>
              <DocumentEditor :key="contract.id" v-model="doc" :palette="palette" :merge-fields="mergeFields" />
              <div class="-mx-8 -mb-8 mt-6 border-t border-dashed border-line-hover bg-sunk px-3 py-2 text-small  font-semibold text-faint">{{ $t('documentTemplates.footer') }}</div>
            </div>
          </section>

          <DocumentPreviewPane v-else type="contract" :doc="doc" :samples="samples" :project="previewProject">
            <Select
              :model-value="toOption(previewProject)"
              @update:model-value="(value) => (previewProject = fromOption(value) || null)"
            >
              <SelectTrigger><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem :value="header.id">{{ $t('project.contractProjectData') }}</SelectItem>
                <SelectItem :value="NONE">{{ $t('documentTemplates.previewSamples') }}</SelectItem>
              </SelectContent>
            </Select>
          </DocumentPreviewPane>
        </div>

        <template #status>
          <p v-if="signed && contract.state === 'draft'" class="m-0 mb-4 text-small  text-faint">
            {{ $t('project.contractHoldsUntilSent', { version: signed.version }) }}
          </p>

          <div v-if="header.canManageContracts" class="flex flex-wrap items-center gap-2">
            <template v-if="status === 'draft'">
              <Button v-if="!contract.signers.length" :variant="lead" type="button" @click="pickSigners">
                {{ $t('project.contractSignersPick') }}
              </Button>
              <Button :variant="contract.signers.length ? lead : 'outline'" type="button" :disabled="!contract.signers.length" @click="send">
                {{ $t('project.contractSend') }}
              </Button>
            </template>
            <Button v-else-if="status === 'sent' && !contract.signers.length" :variant="lead" type="button" @click="pickSigners">
              {{ $t('project.contractSignersPick') }}
            </Button>
            <Button v-else-if="status === 'sent' && unsigned.length > 1" variant="outline" type="button" @click="remindAll()">
              {{ $t('project.contractRemind') }}
            </Button>
            <Button v-else-if="status === 'signed' && contract.downloadUrl" as="a" :variant="lead" :href="contract.downloadUrl" download>
              {{ $t('project.contractDownload') }}
            </Button>
          </div>
        </template>

        <template #subject>
          <div id="contract-signers">
            <ul class="m-0 flex list-none flex-col gap-2 p-0">
              <li v-for="entry in contract.signers" :key="entry.id" class="flex items-center gap-2">
                <div class="flex min-w-0 flex-col gap-1">
                  <div class="flex items-baseline gap-2">
                    <span class="text-small font-semibold">{{ entry.name }}</span>
                    <span v-if="entry.role" class="text-small text-faint">{{ entry.role }}</span>
                  </div>
                  <span v-if="entry.signedAt" class="text-small text-ok">
                    {{ $t('project.contractSigned', { date: day(entry.signedAt) }) }}
                  </span>
                  <span v-else-if="entry.remindedAt" class="text-small text-ink-2">
                    {{ $t('project.contractReminded', { date: day(entry.remindedAt) }) }}
                  </span>
                  <span v-else class="text-small text-faint">{{ $t('project.contractSignerPending') }}</span>
                </div>

                <div v-if="header.canManageContracts && !entry.signedAt" class="ml-auto flex gap-2">
                  <Button variant="outline" type="button" @click="remind(entry.id)">
                    {{ $t('project.contractRemind') }}
                  </Button>
                  <Button variant="outline" type="button" @click="removeSigner(entry.id)">
                    {{ $t('common.remove') }}
                  </Button>
                </div>
              </li>
            </ul>

            <ul v-if="header.canManageContracts && contacts.length" class="mt-4 flex list-none flex-col gap-2 p-0">
              <li v-for="option in contacts" :key="option.value" class="flex items-center gap-2">
                <span class="min-w-0 text-small font-semibold">{{ option.label }}</span>
                <Button class="ml-auto" variant="outline" type="button" @click="addSigner(option.value)">
                  {{ $t('project.contractSignerAdd') }}
                </Button>
              </li>
            </ul>
          </div>

          <h3 class="mt-6 mb-0 text-small  font-semibold text-faint">{{ $t('project.contractDeadline') }}</h3>

          <DatePicker
            v-if="header.canManageContracts"
            class="mt-2"
            :model-value="contract.signDeadlineOn ?? ''"
            @update:model-value="setDeadline"
          />
          <p v-else class="mt-2 mb-0 text-small">{{ day(contract.signDeadlineOn) }}</p>
        </template>

        <template #history>
          <DocumentTimeline :entries="timeline">
            <template #default="{ entry }">
              <details v-if="entry.id === 'views' && views?.length" class="mt-2">
                <summary class="cursor-pointer text-small text-ink-2">{{ $t('documentViews.title') }}</summary>
                <DocumentViews :views="views" />
              </details>
              <a v-else-if="entry.id && versionLinks.get(entry.id)" class="text-small text-ink-2 underline" :href="versionLinks.get(entry.id)!" download>
                {{ $t('project.contractDownload') }}
              </a>
            </template>
          </DocumentTimeline>
        </template>
      </DocumentLayout>

      <Section v-else :title="$t('project.contract')">
        <p
          v-if="!header.canManageContracts || !templates.length"
          class="text-small  text-faint"
        >{{ $t('project.contractNone') }}</p>

        <div v-if="header.canManageContracts && templates.length" class="mb-6">
          <ContractWizard :project-id="header.id" :templates="templates" :clauses="clauses" />
        </div>

        <form v-if="header.canManageContracts && templates.length" @submit.prevent="generate.post(`/auftraege/${header.id}/vertraege`, { preserveScroll: true })">
          <div class="mb-6 flex min-w-0 max-w-[280px] flex-col gap-2">
            <Label for="template">{{ $t('project.contractTemplate') }}</Label>
            <Select :model-value="generate.template" @update:model-value="(value) => (generate.template = String(value))">
              <SelectTrigger id="template">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem v-for="option in templates" :key="option.value" :value="option.value">
                  {{ option.label }}
                </SelectItem>
              </SelectContent>
            </Select>
          </div>
          <Button class="ml-auto" type="submit" :disabled="generate.processing">
            {{ $t('project.contractGenerate') }}
          </Button>
        </form>
        <Button class="ml-auto" v-else-if="header.canManageContracts" :as="Link" href="/dokumentvorlagen/neu">
          {{ $t('project.contractTemplateCreate') }}
        </Button>
      </Section>
    </ProjectShell>
  </AdminLayout>
</template>
