<script setup lang="ts">
import { nextTick, reactive } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import { toast } from 'vue-sonner'
import { useI18n } from 'vue-i18n'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import ProjectShell from '@/admin/components/crm/ProjectShell.vue'
import FormFieldsEditor from '@/admin/components/templates/FormFieldsEditor.vue'
import { perKey, toPayload, toRow } from '@/admin/lib/formFields'
import { uploadHandlers } from '@/admin/lib/upload'
import GroupPhotoField from '@/portal/components/GroupPhotoField.vue'
import Card from '@/ui/page/Card.vue'
import { Button } from '@/ui/button'
import { copyText } from '@/ui/copy-button'
import { DropArea } from '@/ui/drop-area'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { Label } from '@/ui/label'
import { Switch } from '@/ui/switch'
import { Textarea } from '@/ui/textarea'
import Chip from '@/ui/page/Chip.vue'
import Empty from '@/ui/page/Empty.vue'
import DocumentViews from '@/admin/components/DocumentViews.vue'
import { formatOpened } from '@/admin/lib/caseDocuments'

type FormViewsSummary = {
  viewedAt: string | null
  lastViewedAt: string | null
  viewCount: number
  views: App.Documents.Data.DocumentViewData[]
}

const props = defineProps<{
  header: App.Crm.Screens.CaseHeaderData
  formInstances: App.Crm.Data.FormInstanceData[]
  viewsByForm?: Record<string, FormViewsSummary>
  formTemplates: { value: string; label: string }[]
  fieldTypes: { value: string; label: string }[]
}>()

const { t } = useI18n()

// One "seed from" action per template button, plus the blank one — E-02's
// store() only ever needs the template's public_id (or none at all), so
// there is nothing else to collect before creating.
const createForm = useForm({ template: '' })

function createFrom(template: string) {
  createForm
    .transform(() => ({ template: template || null }))
    .post(`/auftraege/${props.header.id}/frageboegen`, { preserveScroll: true })
}

function share(id: string, shared: boolean) {
  router.post(`/frageboegen/${id}/freigeben`, { shared }, { preserveScroll: true })
}

async function copyLink(url: string) {
  if (await copyText(url)) toast.success(t('quotes.copied'))
  else toast.error(t('quotes.copyLinkFailed'))
}

function close(id: string, closed: boolean) {
  router.post(`/frageboegen/${id}/abschliessen`, { closed }, { preserveScroll: true })
}

type Mode = 'answers' | 'questions' | undefined

const mode = reactive<Record<string, Mode>>({})

async function setMode(instanceId: string, next: Mode) {
  const previous = mode[instanceId]
  mode[instanceId] = next
  await nextTick()

  // Focus elsewhere means the user moved on while the save was running.
  if (document.activeElement !== document.body) return

  const target = next
    ? `#edit-${instanceId} :is(input, textarea), input#edit-${instanceId}`
    : `#${previous}-${instanceId}`
  document.querySelector<HTMLElement>(target)?.focus()
}

// One edit form per instance, keyed by its id — the same reason Quotes.vue
// keeps several drafts independent rather than sharing one form's state.
const editForm = perKey((instanceId) => {
  const instance = props.formInstances.find((i) => i.id === instanceId)!

  return useForm({
    name: instance.name,
    fields: instance.fields.map(toRow),
    revision: instance.revision,
  })
})

// Reseeded on every open: new fields carry their ids by now, and somebody else may have saved.
function openQuestions(instance: App.Crm.Data.FormInstanceData) {
  const form = editForm(instance.id)
  Object.assign(form, { name: instance.name, fields: instance.fields.map(toRow), revision: instance.revision })
  form.defaults()
  form.clearErrors()
  setMode(instance.id, 'questions')
}

function save(instanceId: string) {
  editForm(instanceId)
    .transform((data) => ({
      name: data.name,
      fields: data.fields.map(toPayload),
      revision: data.revision,
    }))
    .patch(`/frageboegen/${instanceId}`, {
      preserveScroll: true,
      onSuccess: () => setMode(instanceId, undefined),
    })
}

// Eine Gruppenfotos-Antwort ist JSON. Das Studio liest sie hier als Liste;
// gebaut wird sie im Portal.
function shotPlan(field: App.Crm.Data.FormInstanceFieldData): { name: string; members: string[] }[] {
  if (field.type !== 'group_photos' || !field.currentAnswer) return []

  try {
    const groups = JSON.parse(field.currentAnswer).groups
    return Array.isArray(groups) ? groups : []
  } catch {
    return []
  }
}

function uploadTo(instanceId: string, fieldId: string, file: File) {
  const form = answerForm(instanceId)
  form.clearErrors()
  const show = (message: string) => form.setError(`answers.${fieldId}` as never, message)

  router.post(
    `/frageboegen-felder/${fieldId}/datei`,
    { file, revision: fileRevisions[fieldId] ?? loadedRevision[instanceId] },
    {
      ...uploadHandlers(t, show),
      preserveScroll: true,
      preserveState: true,
      onSuccess: () => {
        const updated = props.formInstances.find((i) => i.id === instanceId)
        if (updated) fileRevisions[fieldId] = updated.revision
      },
      onError: (errors) => {
        const message = errors[`answers.${fieldId}`] ?? errors.file ?? errors.revision ?? Object.values(errors)[0] ?? t('common.uploadFailed')
        show(message)
      },
    },
  )
}

function removeFile(instanceId: string, fieldId: string, fileId: string) {
  const form = answerForm(instanceId)
  form.clearErrors()
  const show = (message: string) => form.setError(`answers.${fieldId}` as never, message)

  router.delete(`/fragebogen-dateien/${fileId}`, {
    ...uploadHandlers(t, show),
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => {
      const updated = props.formInstances.find((i) => i.id === instanceId)
      if (updated) fileRevisions[fieldId] = updated.revision
    },
    onError: (errors) => {
      show(errors.revision ?? Object.values(errors)[0] ?? t('common.deleteFailed'))
    },
    onNetworkError: () => {
      show(t('common.deleteFailed'))
      return false
    },
  })
}

function accept(field: App.Crm.Data.FormInstanceFieldData): string {
  return (field.fileFormats ?? []).map((f) => `.${f}`).join(',')
}

function isAnswered(field: App.Crm.Data.FormInstanceFieldData): boolean {
  if (field.type === 'file') return field.files.length > 0
  if (field.type === 'group_photos') return shotPlan(field).length > 0

  return Boolean(field.currentAnswer?.trim())
}

const answerForm = perKey(() => useForm({ answers: {} as Record<string, string> }))

const loaded: Record<string, Record<string, string>> = {}
const loadedRevision: Record<string, string> = {}
const fileRevisions = reactive<Record<string, string>>({})

// Reloaded on every open: the client may have answered in the portal meanwhile.
function openAnswers(instance: App.Crm.Data.FormInstanceData) {
  loaded[instance.id] = Object.fromEntries(
    instance.fields
      .filter((field) => field.type !== 'section' && field.type !== 'file')
      .map((field) => [field.id, field.currentAnswer ?? '']),
  )
  loadedRevision[instance.id] = instance.revision
  for (const field of instance.fields) {
    if (field.type === 'file') fileRevisions[field.id] = instance.revision
  }

  const form = answerForm(instance.id)
  form.answers = { ...loaded[instance.id] }
  form.clearErrors()
  setMode(instance.id, 'answers')
}

function answerError(instanceId: string, fieldId: string): string | undefined {
  return (answerForm(instanceId).errors as Record<string, string | undefined>)[`answers.${fieldId}`]
}

function saveAnswers(instanceId: string) {
  const form = answerForm(instanceId)
  const changed = Object.fromEntries(
    Object.entries(form.answers).filter(([fieldId, value]) => value !== loaded[instanceId][fieldId]),
  )

  form.clearErrors()

  if (!Object.keys(changed).length) {
    setMode(instanceId, undefined)
    return
  }

  // Returning false suppresses Inertia's error modal for this request only.
  const failed = () => {
    form.setError('answers', t('common.savingError'))
    return false
  }

  form
    .transform(() => ({ answers: changed, revision: loadedRevision[instanceId] }))
    .patch(`/frageboegen/${instanceId}/antworten`, {
      preserveScroll: true,
      onSuccess: () => setMode(instanceId, undefined),
      onHttpException: failed,
      onNetworkError: failed,
    })
}

function cancel(instanceId: string) {
  setMode(instanceId, undefined)
}

function isSaving(instanceId: string): boolean {
  if (mode[instanceId] === 'answers') return answerForm(instanceId).processing

  return mode[instanceId] === 'questions' && editForm(instanceId).processing
}

function summary(instance: App.Crm.Data.FormInstanceData): string {
  const questions = instance.fields.filter((field) => field.type !== 'section')
  const answered = questions.filter(isAnswered).length

  const progress = answered === questions.length && answered > 0
    ? t('formInstances.complete')
    : t('formInstances.progress', { answered, total: questions.length })

  const stats = props.viewsByForm?.[instance.id]
  if (!stats) return progress

  const opened = formatOpened(
    {
      status: instance.closedAt ? 'closed' : instance.sharedAt ? 'shared' : 'draft',
      viewedAt: stats.viewedAt,
      lastViewedAt: stats.lastViewedAt,
      viewCount: stats.viewCount,
    },
    t,
  )

  return opened ? `${progress}, ${opened}` : progress
}
</script>

<template>
  <AdminLayout :active="header.isBooked ? 'projekte' : 'anfragen'">
    <ProjectShell :header="header" active="forms">
      <div v-if="header.canManageForms" class="mb-4 flex flex-wrap justify-end gap-2">
        <Button v-if="formTemplates.length === 1" variant="outline" type="button" @click="createFrom(formTemplates[0].value)">
          {{ $t('formInstances.send') }}
        </Button>
        <DropdownMenu v-else-if="formTemplates.length">
          <DropdownMenuTrigger as-child>
            <Button variant="outline" type="button">{{ $t('formInstances.send') }}</Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="end">
            <DropdownMenuItem v-for="template in formTemplates" :key="template.value" @select="createFrom(template.value)">
              {{ template.label }}
            </DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>
        <Button variant="outline" type="button" @click="createFrom('')">
          {{ $t('formInstances.startBlank') }}
        </Button>
      </div>

      <div class="flex flex-col gap-2">
        <Card
          v-for="instance in formInstances"
          :key="instance.id"
          :editing="Boolean(mode[instance.id])"
          :title="instance.name"
          :summary="summary(instance)"
          :editable="Boolean(mode[instance.id])"
          :saving="isSaving(instance.id)"
          @cancel="cancel(instance.id)"
          @save="mode[instance.id] === 'answers' ? saveAnswers(instance.id) : save(instance.id)"
        >
          <template #action>
            <Chip :tone="instance.sharedAt ? 'success' : 'neutral'">
              {{ instance.sharedAt ? $t('formInstances.shared') : $t('formInstances.notShared') }}
            </Chip>
            <Chip v-if="instance.closedAt" tone="info">{{ $t('formInstances.closed') }}</Chip>
            <template v-if="header.canManageForms && !mode[instance.id]">
              <Button :id="`questions-${instance.id}`" variant="ghost" type="button" @click.stop="openQuestions(instance)">
                {{ $t('formInstances.editQuestions') }}
              </Button>
              <Button
                v-if="instance.fields.some((field) => field.type !== 'section')"
                :id="`answers-${instance.id}`"
                variant="outline"
                type="button"
                @click.stop="openAnswers(instance)"
              >
                {{ $t('formInstances.edit') }}
              </Button>
            </template>
          </template>

          <div class="grid grid-cols-2 gap-x-4 gap-y-4 max-[640px]:grid-cols-1">
            <details v-if="viewsByForm?.[instance.id]?.views.length" class="col-span-full border-b border-border pb-4">
              <summary class="cursor-pointer text-small text-ink-2">{{ $t('documentViews.title') }}</summary>
              <DocumentViews :views="viewsByForm[instance.id].views" />
            </details>
            <template v-for="field in instance.fields" :key="field.id">
              <div v-if="field.type === 'section'" class="col-span-full mt-2 border-b border-border pb-2">
                <h3 class="text-body  font-semibold">{{ field.label }}</h3>
                <p v-if="field.help" class="mt-1 text-small  text-faint">{{ field.help }}</p>
              </div>
              <div v-else class="flex min-w-0 flex-col gap-2" :class="field.type === 'group_photos' && 'col-span-full'">
                <span class="text-small font-semibold break-words">{{ field.label }}</span>

                <span v-if="!isAnswered(field)" class="text-body text-faint">{{ $t('formInstances.noAnswer') }}</span>

                <template v-else-if="field.type === 'file'">
                  <a
                    v-for="file in field.files"
                    :key="file.id"
                    class="text-body break-words underline underline-offset-2"
                    :href="`/fragebogen-dateien/${file.id}`"
                  >{{ file.name }}</a>
                </template>

                <ol v-else-if="field.type === 'group_photos'" class="flex flex-col gap-1">
                  <li v-for="(shot, index) in shotPlan(field)" :key="index" class="flex items-baseline gap-2 text-body ">
                    <span class="w-4 flex-none text-faint">{{ index + 1 }}</span>
                    <span class="grow">{{ shot.name }}</span>
                    <span class="flex-none text-small text-ink-2">{{ shot.members.join(', ') }}</span>
                  </li>
                </ol>

                <p v-else class="text-body break-words whitespace-pre-line">{{ field.currentAnswer }}</p>
              </div>
            </template>
          </div>

          <template v-if="mode[instance.id] === 'answers'" #edit>
            <p
              v-if="Object.keys(answerForm(instance.id).errors).length"
              role="alert"
              class="mb-4 text-small text-destructive break-words"
            >{{ Object.values(answerForm(instance.id).errors)[0] }}</p>
            <div :id="`edit-${instance.id}`" class="grid grid-cols-2 gap-x-4 gap-y-4 max-[640px]:grid-cols-1">
              <template v-for="field in instance.fields" :key="field.id">
                <div v-if="field.type === 'section'" class="col-span-full mt-2 border-b border-border pb-2">
                  <h3 class="text-body  font-semibold">{{ field.label }}</h3>
                  <p v-if="field.help" class="mt-1 text-small  text-faint">{{ field.help }}</p>
                </div>
                <Field v-else v-slot="{ id }" :label="field.label" :wide="field.type === 'group_photos'">
                  <template v-if="field.type === 'file'">
                    <div v-for="file in field.files" :key="file.id" class="flex items-center gap-2 text-body ">
                      <a class="underline underline-offset-2" :href="`/fragebogen-dateien/${file.id}`">{{ file.name }}</a>
                      <Button variant="ghost" class="text-small" type="button" @click="removeFile(instance.id, field.id, file.id)">
                        {{ $t('common.remove') }}
                      </Button>
                    </div>
                    <DropArea :id="id" :accept="accept(field)" @files="uploadTo(instance.id, field.id, $event[0])">
                      <span class="text-body">{{ $t('common.drop') }}</span>
                    </DropArea>
                  </template>

                  <GroupPhotoField
                    v-else-if="field.type === 'group_photos'"
                    v-model="answerForm(instance.id).answers[field.id]"
                    :suggestions="field.groupPhotos?.suggestions ?? []"
                    :minutes-per-group="field.groupPhotos?.minutesPerGroup ?? 2"
                  />

                  <Textarea v-else :id="id" v-model="answerForm(instance.id).answers[field.id]" rows="2" />

                  <p v-if="answerError(instance.id, field.id)" role="status" class="mt-2 text-small text-destructive break-words">
                    {{ answerError(instance.id, field.id) }}
                  </p>
                </Field>
              </template>
            </div>
          </template>

          <template v-else #edit>
            <p
              v-if="Object.keys(editForm(instance.id).errors).length"
              role="alert"
              class="mb-4 text-small text-destructive"
            >{{ Object.values(editForm(instance.id).errors)[0] }}</p>

            <Field :id="`edit-${instance.id}`" v-slot="{ id }" class="max-w-[280px]" :label="$t('formInstances.nameField')">
              <Input :id="id" v-model="editForm(instance.id).name" type="text" maxlength="255" />
            </Field>

            <div class="mt-4">
              <FormFieldsEditor v-model="editForm(instance.id).fields" :field-types="fieldTypes" />
            </div>

            <!-- P-03 (#222): sharing is what makes this fillable in the
                 portal. Un-sharing hides the screen and deletes nothing —
                 form_answers is append-only and stays that way. -->
            <div class="mt-4 flex items-center gap-2 pt-4 border-t border-rule">
              <Switch
                :id="`share-${instance.id}`"
                :model-value="Boolean(instance.sharedAt)"
                @update:model-value="share(instance.id, $event)"
              />
              <Label variant="inline" :for="`share-${instance.id}`">{{ $t('formInstances.share') }}</Label>
              <Button v-if="instance.shareUrl" class="ml-auto" type="button" variant="outline" @click="copyLink(instance.shareUrl)">
                {{ $t('quotes.copyLink') }}
              </Button>
            </div>
            <div class="mt-4 flex items-center gap-2">
              <Switch
                :id="`close-${instance.id}`"
                :model-value="Boolean(instance.closedAt)"
                @update:model-value="close(instance.id, $event)"
              />
              <Label variant="inline" :for="`close-${instance.id}`">{{ $t('formInstances.closed') }}</Label>
            </div>
          </template>
        </Card>
      </div>

      <Empty v-if="!formInstances.length && !header.canManageForms" :text="$t('formInstances.empty')" />
    </ProjectShell>
  </AdminLayout>
</template>
