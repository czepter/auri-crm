<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { Alert, AlertDescription, AlertTitle } from '@/ui/alert'
import { Button } from '@/ui/button'
import { Field } from '@/ui/field'
import { Input } from '@/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { Textarea } from '@/ui/textarea'
import {
  classifyDateConflicts,
  hasUnresolvedMergeField,
  isDeclineTemplate,
  splitInquiryTemplates,
} from '@/admin/lib/inquiryReply'

const props = defineProps<{
  lead: {
    id: string
    projectId: string
    name: string
    typeLabel: string
    sourceLabel: string | null
    inquiryText: string | null
    outcomeLabel: string | null
    waitingDays: number
  }
  primaryDate: string | null
  primaryVenue: string | null
  primaryContact: {
    id: string
    name: string
    email: string | null
    phone: string | null
  } | null
  conflicts: App.Crm.Data.DateConflictData[]
  week: { date: string; what: string; projectId: string }[]
  mailTemplates: App.Documents.Data.MailTemplateData[]
  replyToken: string
  partialReply?: { token: string; subject: string; body: string } | null
  replyBlocker: string | null
  replyPartialPending?: boolean
  latestMessageId: string | null
  canManageMessages: boolean
  canManageQuotes: boolean
  canManageShoots: boolean
}>()

const emit = defineEmits<{
  editInquiry: []
}>()

const { t } = useI18n()

const dateCheck = computed(() => classifyDateConflicts(props.primaryDate, props.conflicts))
const templateGroups = computed(() => splitInquiryTemplates(props.mailTemplates))

function initialTemplate(): App.Documents.Data.MailTemplateData | null {
  if (dateCheck.value.state === 'booked') {
    const decline = props.mailTemplates.find((item) => isDeclineTemplate(item))
    if (decline) return decline
  }

  return templateGroups.value.primary[0] ?? props.mailTemplates[0] ?? null
}

const activeTemplateId = ref<string | null>(null)
const extraTemplateId = ref<string>('')
const lastAction = ref<'reply' | 'create_quote' | 'decline'>('reply')
const inFlight = ref(false)
const online = ref(typeof navigator === 'undefined' ? true : navigator.onLine)

const form = useForm({
  subject: '',
  body: '',
})

function applyTemplate(template: App.Documents.Data.MailTemplateData) {
  activeTemplateId.value = template.id
  form.subject = template.subject ?? props.lead.name
  form.body = template.body
  form.clearErrors()
}

function selectExtraTemplate(id: unknown) {
  const value = String(id ?? '')
  extraTemplateId.value = value
  const found = props.mailTemplates.find((item) => item.id === value)
  if (found) applyTemplate(found)
}

watch(
  () => props.lead.id,
  () => {
    extraTemplateId.value = ''
    inFlight.value = false
    if (props.partialReply) {
      activeTemplateId.value = null
      form.subject = props.partialReply.subject
      form.body = props.partialReply.body
      form.clearErrors()
      return
    }
    const picked = initialTemplate()
    if (picked) {
      applyTemplate(picked)
    } else {
      activeTemplateId.value = null
      form.subject = props.lead.name
      form.body = ''
      form.clearErrors()
    }
  },
  { immediate: true },
)

const activeTemplate = computed(
  () => props.mailTemplates.find((item) => item.id === activeTemplateId.value) ?? null,
)
const isDeclineMail = computed(() => isDeclineTemplate(activeTemplate.value))

const sendDisabled = computed(
  () =>
    inFlight.value ||
    form.processing ||
    !online.value ||
    props.replyBlocker !== null ||
    props.lead.outcomeLabel !== null,
)

const formErrors = computed(() => form.errors as Record<string, string | undefined>)
const deliveryError = computed(() => formErrors.value.mail || formErrors.value.recipient || null)
const staleError = computed(() => formErrors.value.reply || null)
const isPartialError = computed(() => Boolean(props.replyPartialPending || formErrors.value.reply_partial))
const partialReplyModified = computed(() =>
  Boolean(
    props.partialReply &&
      (form.subject !== props.partialReply.subject || form.body !== props.partialReply.body),
  ),
)

function restorePartialReply() {
  if (!props.partialReply) return
  activeTemplateId.value = null
  form.subject = props.partialReply.subject
  form.body = props.partialReply.body
  form.clearErrors()
}

function syncOnline() {
  online.value = navigator.onLine
}

onMounted(() => {
  window.addEventListener('online', syncOnline)
  window.addEventListener('offline', syncOnline)
})

onUnmounted(() => {
  window.removeEventListener('online', syncOnline)
  window.removeEventListener('offline', syncOnline)
})

function submit(action: 'reply' | 'create_quote' | 'decline') {
  if (sendDisabled.value || !props.canManageMessages) return

  form.clearErrors()

  if (!form.subject.trim()) {
    form.setError('subject', t('lead.replySubjectRequired'))
    return
  }

  if (!form.body.trim()) {
    form.setError('body', t('lead.replyBodyRequired'))
    return
  }

  if (hasUnresolvedMergeField(form.subject)) {
    form.setError('subject', t('lead.replyUnresolvedSubject'))
    return
  }

  if (hasUnresolvedMergeField(form.body)) {
    form.setError('body', t('lead.replyUnresolvedBody'))
    return
  }

  lastAction.value = action
  inFlight.value = true

  form
    .transform((data) => {
      const sendToken =
        props.partialReply &&
        data.subject === props.partialReply.subject &&
        data.body === props.partialReply.body
          ? props.partialReply.token
          : props.replyToken

      return {
        subject: data.subject,
        body: data.body,
        send_token: sendToken,
        expected_latest_message_id: props.latestMessageId,
        ...(action !== 'reply' ? { then: action } : {}),
      }
    })
    .post(`/anfragen/${props.lead.id}/antworten`, {
      preserveScroll: true,
      onFinish: () => {
        inFlight.value = false
      },
    })
}

function reloadState() {
  router.reload()
}

function conflictLine(conflict: App.Crm.Data.DateConflictData): string {
  if (conflict.source === 'closure') {
    return t('lead.dateConflictClosure', { label: conflict.label ?? '' })
  }
  if (conflict.source === 'absence') {
    return t('lead.dateConflictAbsence', { label: conflict.label ?? '' })
  }
  return [conflict.projectName, conflict.venue].filter(Boolean).join(', ')
}

const summaryLine = computed(() => [props.lead.typeLabel, props.primaryVenue].filter(Boolean).join(', '))
</script>

<template>
  <div class="@container">
    <div class="grid grid-cols-1 items-start gap-6 @[780px]:grid-cols-[minmax(260px,360px)_minmax(0,1fr)]">
    <section class="flex min-w-0 flex-col gap-6" :aria-label="$t('lead.inquiryDetails')">
      <div
        data-slot="date-check"
        :data-state="dateCheck.state"
        :role="dateCheck.state === 'booked' ? 'alert' : undefined"
        :class="[
          'rounded-[var(--r-lg)] border p-6',
          dateCheck.state === 'booked'
            ? 'border-destructive/40 bg-late-bg'
            : dateCheck.state === 'inquiry'
              ? 'border-due/40 bg-due-bg'
              : 'border-border bg-background',
        ]"
      >
        <p
          v-if="dateCheck.state === 'open'"
          class="m-0 text-title font-semibold text-foreground"
        >
          {{ $t('lead.dateOpen') }}
        </p>

        <template v-else-if="dateCheck.state === 'booked'">
          <p class="m-0 text-title font-semibold text-destructive">
            {{ $t('lead.dateBooked', { date: dateCheck.formattedDate }) }}
          </p>
          <ul class="mt-2 mb-0 flex list-none flex-col gap-1 p-0 text-small text-foreground">
            <li v-for="(conflict, idx) in dateCheck.blocking" :key="`b-${idx}`">
              <Link
                v-if="conflict.projectId"
                :href="conflict.booked ? `/auftraege/${conflict.projectId}` : `/anfragen/${conflict.projectId}`"
                class="font-semibold text-foreground underline underline-offset-2"
              >
                {{ conflictLine(conflict) }}
              </Link>
              <span v-else>{{ conflictLine(conflict) }}</span>
            </li>
            <li v-for="(conflict, idx) in dateCheck.competing" :key="`c-${idx}`" class="text-muted-foreground">
              {{ $t('lead.competingInquiry', { name: conflictLine(conflict) }) }}
            </li>
          </ul>
        </template>

        <template v-else-if="dateCheck.state === 'inquiry'">
          <p class="m-0 text-title font-semibold text-foreground">
            {{ $t('lead.dateFree', { date: dateCheck.formattedDate }) }}
          </p>
          <ul class="mt-2 mb-0 flex list-none flex-col gap-1 p-0 text-small text-muted-foreground">
            <li v-for="(conflict, idx) in dateCheck.competing" :key="`i-${idx}`">
              <Link
                v-if="conflict.projectId"
                :href="`/anfragen/${conflict.projectId}`"
                class="text-foreground underline underline-offset-2"
              >
                {{ $t('lead.competingInquiry', { name: conflictLine(conflict) }) }}
              </Link>
              <span v-else>{{ $t('lead.competingInquiry', { name: conflictLine(conflict) }) }}</span>
            </li>
          </ul>
        </template>

        <template v-else>
          <p class="m-0 text-title font-semibold text-foreground">
            {{ $t('lead.dateFree', { date: dateCheck.formattedDate }) }}
          </p>
          <p v-if="week.length" class="mt-2 mb-0 text-small text-muted-foreground">
            {{ $t('lead.weekCount', week.length) }}
          </p>
        </template>
      </div>

      <div>
        <div class="mb-2 flex items-center justify-between gap-2">
          <h2 class="m-0 text-body font-semibold text-foreground">
            {{ $t('lead.theirMessage') }}
          </h2>
          <Button
            v-if="canManageShoots && lead.inquiryText"
            variant="ghost"
            size="sm"
            type="button"
            @click="emit('editInquiry')"
          >
            {{ $t('lead.edit') }}
          </Button>
        </div>

        <div class="rounded-[var(--r-lg)] bg-accent-bg p-6">
          <p v-if="lead.inquiryText" class="m-0 whitespace-pre-line text-body text-foreground">
            {{ lead.inquiryText }}
          </p>
          <div v-else class="flex items-center justify-between gap-4">
            <p class="m-0 text-body text-muted-foreground">{{ $t('lead.noText') }}</p>
            <Button v-if="canManageShoots" variant="secondary" size="sm" type="button" @click="emit('editInquiry')">
              {{ $t('lead.edit') }}
            </Button>
          </div>
        </div>
      </div>

      <div>
        <h2 class="mt-0 mb-2 text-body font-semibold text-foreground">
          {{ $t('lead.keyFacts') }}
        </h2>
        <p v-if="summaryLine" class="m-0 text-body text-foreground">
          {{ summaryLine }}
        </p>
        <p class="mt-1 mb-0 flex flex-wrap items-center gap-x-2 gap-y-1 text-small text-muted-foreground">
          <span v-if="lead.sourceLabel">{{ lead.sourceLabel }}</span>
          <a
            v-if="primaryContact?.email"
            :href="`mailto:${primaryContact.email}`"
            class="text-ring no-underline hover:underline"
          >
            {{ primaryContact.email }}
          </a>
          <a
            v-if="primaryContact?.phone"
            :href="`tel:${primaryContact.phone.replace(/ /g, '')}`"
            class="text-ring no-underline hover:underline"
          >
            {{ primaryContact.phone }}
          </a>
        </p>
      </div>
    </section>

    <section
      v-if="!lead.outcomeLabel"
      class="min-w-0 rounded-[var(--r-lg)] border border-border bg-background p-6"
      :aria-label="$t('lead.yourReply')"
    >
      <h2 class="mt-0 mb-4 text-body font-semibold text-foreground">
        {{ $t('lead.yourReply') }}
      </h2>

      <Alert v-if="!canManageMessages" variant="neutral">
        <AlertTitle>{{ $t('lead.replyNoPermissionTitle') }}</AlertTitle>
        <AlertDescription>{{ $t('lead.replyNoPermissionBody') }}</AlertDescription>
      </Alert>

      <template v-else>
        <div
          v-if="templateGroups.primary.length || templateGroups.others.length"
          class="mb-4 flex flex-wrap items-center gap-2"
        >
          <div
            data-slot="template-picker"
            role="group"
            :aria-label="$t('lead.replyTemplates')"
            class="flex flex-wrap items-center gap-2"
          >
            <Button
              v-for="template in templateGroups.primary"
              :key="template.id"
              :variant="activeTemplateId === template.id ? 'default' : 'secondary'"
              size="sm"
              type="button"
              :aria-pressed="activeTemplateId === template.id"
              :disabled="inFlight || form.processing"
              @click="applyTemplate(template)"
            >
              {{ template.name }}
            </Button>
          </div>

          <Select
            v-if="templateGroups.others.length"
            :model-value="extraTemplateId"
            @update:model-value="selectExtraTemplate"
          >
            <SelectTrigger
              class="w-auto min-w-[160px]"
              :aria-label="$t('lead.moreTemplates')"
            >
              <SelectValue :placeholder="$t('lead.moreTemplates')" />
            </SelectTrigger>
            <SelectContent>
              <SelectItem
                v-for="template in templateGroups.others"
                :key="template.id"
                :value="template.id"
              >
                {{ template.name }}
              </SelectItem>
            </SelectContent>
          </Select>
        </div>

        <Alert v-if="replyBlocker" variant="warning" class="mb-4">
          <AlertTitle>{{ $t('lead.replyBlockedTitle') }}</AlertTitle>
          <AlertDescription>{{ replyBlocker }}</AlertDescription>
        </Alert>

        <Alert v-if="!online" variant="neutral" class="mb-4">
          <AlertTitle>{{ $t('lead.replyOfflineTitle') }}</AlertTitle>
          <AlertDescription>{{ $t('lead.replyOfflineBody') }}</AlertDescription>
        </Alert>

        <Alert v-if="inFlight || form.processing" variant="neutral" role="status" class="mb-4">
          <AlertTitle>{{ $t('lead.replySending') }}</AlertTitle>
        </Alert>

        <Alert v-if="deliveryError" variant="danger" role="alert" class="mb-4">
          <AlertTitle>{{ $t('lead.replyFailedTitle') }}</AlertTitle>
          <AlertDescription>{{ deliveryError }}</AlertDescription>
          <div class="mt-2">
            <Button
              variant="default"
              size="sm"
              type="button"
              :disabled="sendDisabled"
              @click="submit(lastAction)"
            >
              {{ $t('lead.replyRetry') }}
            </Button>
          </div>
        </Alert>

        <Alert v-if="props.partialReply && !staleError && !deliveryError" variant="warning" class="mb-4">
          <AlertTitle>{{ $t('lead.replyPartialTitle') }}</AlertTitle>
          <AlertDescription>{{ $t('lead.replyPartialOpenBody') }}</AlertDescription>
          <div v-if="partialReplyModified" class="mt-2">
            <Button variant="secondary" size="sm" type="button" @click="restorePartialReply">
              {{ $t('lead.replyRestoreOriginal') }}
            </Button>
          </div>
        </Alert>

        <Alert v-if="staleError" variant="danger" role="alert" class="mb-4">
          <AlertTitle>{{ isPartialError ? $t('lead.replyPartialTitle') : $t('lead.replyStaleTitle') }}</AlertTitle>
          <AlertDescription>{{ staleError }}</AlertDescription>
          <div v-if="isPartialError && props.partialReply && partialReplyModified" class="mt-2">
            <Button variant="secondary" size="sm" type="button" @click="restorePartialReply">
              {{ $t('lead.replyRestoreOriginal') }}
            </Button>
          </div>
          <div v-else-if="!isPartialError" class="mt-2">
            <Button variant="secondary" size="sm" type="button" @click="reloadState">
              {{ $t('lead.replyReload') }}
            </Button>
          </div>
        </Alert>

        <form class="flex flex-col gap-4" @submit.prevent="submit(isDeclineMail ? 'decline' : 'reply')">
          <Field v-slot="{ id }" :label="$t('lead.replySubject')" :error="form.errors.subject">
            <Input
              :id="id"
              v-model="form.subject"
              name="subject"
              type="text"
              autocomplete="off"
              :disabled="inFlight || form.processing"
            />
          </Field>

          <Field v-slot="{ id }" :label="$t('lead.replyBody')" :error="form.errors.body">
            <Textarea
              :id="id"
              v-model="form.body"
              name="body"
              rows="9"
              class="min-h-[240px]"
              :disabled="inFlight || form.processing"
            />
          </Field>

          <Alert v-if="isDeclineMail" data-slot="decline-notice" variant="warning" role="note">
            <AlertTitle>{{ $t('lead.declineClosesTitle') }}</AlertTitle>
            <AlertDescription>{{ $t('lead.declineClosesBody') }}</AlertDescription>
          </Alert>

          <div class="flex flex-wrap items-center gap-2 max-[640px]:flex-col max-[640px]:items-stretch">
            <template v-if="isDeclineMail">
              <Button
                variant="default"
                tone="destructive"
                type="button"
                :disabled="sendDisabled"
                @click="submit('decline')"
              >
                {{ $t('lead.sendAndDecline') }}
              </Button>
              <Button
                variant="secondary"
                type="button"
                :disabled="sendDisabled"
                @click="submit('reply')"
              >
                {{ $t('lead.sendOnly') }}
              </Button>
            </template>

            <template v-else>
              <Button
                variant="default"
                type="submit"
                :disabled="sendDisabled"
              >
                {{ $t('lead.sendReply') }}
              </Button>
              <Button
                v-if="canManageQuotes"
                variant="secondary"
                type="button"
                :disabled="sendDisabled"
                @click="submit('create_quote')"
              >
                {{ $t('lead.sendAndCreateQuote') }}
              </Button>
            </template>
          </div>
        </form>
      </template>
    </section>
    </div>
  </div>
</template>
