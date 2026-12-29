<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { Alert, AlertDescription, AlertTitle } from '@/ui/alert'
import { Button } from '@/ui/button'
import Chip from '@/ui/page/Chip.vue'
import { formatEuros } from '@/lib/money'
import { shortDate } from '@/admin/lib/dates'
import { xsrfHeader } from '@/admin/lib/multipartUpload'

export type BookingPreview = {
  quoteId: string
  quoteNumber: string | null
  quoteGross: number
  quoteOpenGross: number
  acceptedAt: string | null
  primaryDate: string | null
  alreadyBookedConflicts: App.Crm.Data.DateConflictData[]
  competingInquiries: { id: string; name: string; date: string | null; hasEmail: boolean }[]
  deposit: {
    selectable: boolean
    source: 'stages' | 'studio_percentage' | 'none'
    percentage: number | null
    amount: number | null
    restAmount: number | null
    installments: { label: string; amount: number }[]
    alreadyBilled: boolean
    missingInvoiceData: string[]
    reason: string | null
  }
  confirmation: {
    selectable: boolean
    recipientName: string | null
    recipientEmail: string | null
    blocker: string | null
  }
  contractRequired: boolean
}

type BookingResult = {
  caseId: string
  projectHref: string
  booked: boolean
  contractRequired: boolean
  contractHref: string
  steps: {
    calendar: { status: string; alreadyDone: boolean; date: string | null }
    deposit: {
      status: string
      alreadyDone: boolean
      reason: string | null
      message: string | null
      missingFields: string[]
      invoiceId: string | null
      invoiceNumber: string | null
      amount: number | null
      installments: { label: string | null; amount: number; dueOn: string }[]
    }
    confirmation: {
      status: string
      alreadyDone: boolean
      reason: string | null
      message: string | null
      retryable: boolean
    }
    declineDrafts: {
      status: string
      alreadyDone: boolean
      reason: string | null
      created: number
      existing: number
      drafts: { id: string; caseId: string; caseName: string; href: string }[]
    }
  }
}

const props = defineProps<{
  leadId: string
  leadName: string
  canBook: boolean
  booking: BookingPreview
}>()

const { t } = useI18n()

const createDeposit = ref(props.booking.deposit.selectable)
const sendConfirmation = ref(props.booking.confirmation.selectable)
const createDeclineDrafts = ref(props.booking.competingInquiries.length > 0)
const submitting = ref(false)
const requestError = ref<string | null>(null)
const result = ref<BookingResult | null>(null)

watch(
  () => props.leadId,
  () => {
    createDeposit.value = props.booking.deposit.selectable
    sendConfirmation.value = props.booking.confirmation.selectable
    createDeclineDrafts.value = props.booking.competingInquiries.length > 0
    submitting.value = false
    requestError.value = null
    result.value = null
  },
)

const formattedDate = computed(() => (props.booking.primaryDate ? shortDate(props.booking.primaryDate) : null))

const hasRetryableFailure = computed(() => {
  if (!result.value) return false
  return result.value.steps.confirmation.status === 'failed' && result.value.steps.confirmation.retryable
})

const depositHint = computed(() => {
  const { reason } = props.booking.deposit
  if (reason === 'no_deposit_rule') return t('bookingFlow.stepDepositNoRule')
  if (reason === 'missing_invoice_data') return t('bookingFlow.stepDepositMissingData')
  if (reason === 'already_billed') return t('bookingFlow.stepDepositAlreadyBilled')
  return null
})

function conflictLine(conflict: App.Crm.Data.DateConflictData): string {
  if (conflict.source === 'closure') {
    return t('lead.dateConflictClosure', { label: conflict.label ?? '' })
  }
  if (conflict.source === 'absence') {
    return t('lead.dateConflictAbsence', { label: conflict.label ?? '' })
  }
  return [conflict.projectName, conflict.venue].filter(Boolean).join(', ')
}

function statusTone(status: string): 'success' | 'neutral' | 'warn' | 'danger' {
  if (status === 'done') return 'success'
  if (status === 'failed') return 'danger'
  if (status === 'blocked') return 'warn'
  return 'neutral'
}

function statusLabel(status: string): string {
  if (status === 'done') return t('bookingFlow.statusDone')
  if (status === 'failed') return t('bookingFlow.statusFailed')
  if (status === 'blocked') return t('bookingFlow.statusBlocked')
  return t('bookingFlow.statusSkipped')
}

async function submit() {
  if (submitting.value || !props.canBook) return
  submitting.value = true
  requestError.value = null

  try {
    const response = await fetch(`/anfragen/${props.leadId}/buchen`, {
      method: 'POST',
      headers: {
        ...xsrfHeader(),
        Accept: 'application/json',
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({
        create_deposit: props.booking.deposit.selectable && createDeposit.value,
        send_confirmation: props.booking.confirmation.selectable && sendConfirmation.value,
        create_decline_drafts: props.booking.competingInquiries.length > 0 && createDeclineDrafts.value,
      }),
    })

    if (!response.ok) {
      requestError.value = t('bookingFlow.networkError')
      return
    }

    result.value = (await response.json()) as BookingResult
  } catch {
    requestError.value = t('bookingFlow.networkError')
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <section
    data-slot="booking-workspace"
    class="rounded-[var(--r-lg)] border border-border bg-background p-6"
    :aria-label="$t('bookingFlow.title')"
  >
    <header class="flex flex-wrap items-baseline justify-between gap-2 pb-4 border-b border-rule">
      <div>
        <h2 class="m-0 text-title font-semibold text-foreground">
          {{ $t('bookingFlow.title') }}
        </h2>
        <p class="mt-1 mb-0 text-small text-muted-foreground">
          {{
            booking.quoteNumber
              ? $t('bookingFlow.acceptedSummary', {
                  number: booking.quoteNumber,
                  amount: formatEuros(booking.quoteGross),
                })
              : $t('bookingFlow.acceptedSummaryNoNumber', {
                  amount: formatEuros(booking.quoteGross),
                })
          }}
        </p>
      </div>
      <Link
        :href="`/angebote/${booking.quoteId}`"
        class="text-small text-ring no-underline hover:underline"
      >
        {{ $t('project.view') }}
      </Link>
    </header>

    <Alert
      v-if="booking.alreadyBookedConflicts.length > 0"
      data-slot="booking-date-conflict"
      variant="danger"
      role="alert"
      class="mt-4"
    >
      <AlertTitle>{{ $t('bookingFlow.bookedDayTitle') }}</AlertTitle>
      <AlertDescription>
        <ul class="m-0 flex list-none flex-col gap-1 p-0">
          <li v-for="(conflict, index) in booking.alreadyBookedConflicts" :key="index">
            <Link
              v-if="conflict.projectId"
              :href="conflict.booked ? `/auftraege/${conflict.projectId}` : `/anfragen/${conflict.projectId}`"
              class="font-semibold text-foreground underline underline-offset-2"
            >
              {{ conflictLine(conflict) }}
            </Link>
            <span v-else>{{ conflictLine(conflict) }}</span>
          </li>
        </ul>
      </AlertDescription>
    </Alert>

    <Alert v-if="!canBook" data-slot="booking-admin-only" variant="neutral" class="mt-4">
      <AlertTitle>{{ $t('bookingFlow.adminOnly') }}</AlertTitle>
    </Alert>

    <Alert v-if="requestError" variant="danger" role="alert" class="mt-4">
      <AlertTitle>{{ requestError }}</AlertTitle>
    </Alert>

    <template v-if="result">
      <div class="mt-4 flex flex-col gap-2">
        <div
          data-result-step="calendar"
          :data-status="result.steps.calendar.status"
          class="flex items-center justify-between gap-4 border-b border-rule py-2"
        >
          <div>
            <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepCalendar') }}</div>
            <div class="text-small text-muted-foreground">
              {{ formattedDate ? $t('bookingFlow.stepCalendarDate', { date: formattedDate }) : $t('bookingFlow.stepCalendarNoDate') }}
            </div>
          </div>
          <Chip :tone="statusTone(result.steps.calendar.status)">
            {{ statusLabel(result.steps.calendar.status) }}
          </Chip>
        </div>

        <div
          data-result-step="deposit"
          :data-status="result.steps.deposit.status"
          class="flex items-center justify-between gap-4 border-b border-rule py-2"
        >
          <div>
            <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepDeposit') }}</div>
            <div v-if="result.steps.deposit.invoiceNumber" class="text-small text-muted-foreground">
              {{ result.steps.deposit.invoiceNumber }}
              <template v-if="result.steps.deposit.amount !== null">
                · {{ formatEuros(result.steps.deposit.amount) }}
              </template>
            </div>
            <div v-else-if="result.steps.deposit.message" class="text-small text-muted-foreground">
              {{ result.steps.deposit.message }}
            </div>
          </div>
          <Chip :tone="statusTone(result.steps.deposit.status)">
            {{ statusLabel(result.steps.deposit.status) }}
          </Chip>
        </div>

        <div
          data-result-step="confirmation"
          :data-status="result.steps.confirmation.status"
          class="flex items-center justify-between gap-4 border-b border-rule py-2"
        >
          <div>
            <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepConfirmation') }}</div>
            <div v-if="result.steps.confirmation.message" class="text-small text-destructive">
              {{ result.steps.confirmation.message }}
            </div>
          </div>
          <Chip :tone="statusTone(result.steps.confirmation.status)">
            {{ statusLabel(result.steps.confirmation.status) }}
          </Chip>
        </div>

        <div
          data-result-step="declineDrafts"
          :data-status="result.steps.declineDrafts.status"
          class="flex items-center justify-between gap-4 py-2"
        >
          <div>
            <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepDeclineDrafts') }}</div>
            <div v-if="result.steps.declineDrafts.drafts.length > 0" class="text-small text-muted-foreground">
              {{ result.steps.declineDrafts.drafts.map((d) => d.caseName).join(', ') }}
            </div>
          </div>
          <Chip :tone="statusTone(result.steps.declineDrafts.status)">
            {{ statusLabel(result.steps.declineDrafts.status) }}
          </Chip>
        </div>
      </div>

      <div class="mt-4 flex flex-wrap items-center gap-2">
        <Button
          v-if="hasRetryableFailure && canBook"
          data-action="retry"
          variant="default"
          type="button"
          :disabled="submitting"
          @click="submit"
        >
          {{ submitting ? $t('bookingFlow.submitting') : $t('bookingFlow.retry') }}
        </Button>

        <Button
          :as="Link"
          :variant="hasRetryableFailure ? 'secondary' : 'default'"
          :href="result.projectHref"
        >
          {{ $t('bookingFlow.openProject') }}
        </Button>

        <Button
          v-if="result.steps.declineDrafts.drafts.length > 0"
          :as="Link"
          variant="secondary"
          href="/posteingang/entwuerfe"
        >
          {{ $t('bookingFlow.openDrafts') }}
        </Button>

        <Button
          v-if="result.contractRequired"
          :as="Link"
          variant="secondary"
          :href="result.contractHref"
        >
          {{ $t('bookingFlow.openContract') }}
        </Button>
      </div>
    </template>

    <template v-else>
      <div class="mt-4 flex flex-col gap-4">
        <div
          data-step="calendar"
          class="flex items-start justify-between gap-4 border-b border-rule pb-4"
        >
          <div>
            <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepCalendar') }}</div>
            <div class="text-small text-muted-foreground">
              {{ formattedDate ? $t('bookingFlow.stepCalendarDate', { date: formattedDate }) : $t('bookingFlow.stepCalendarNoDate') }}
            </div>
          </div>
          <Chip tone="neutral">{{ $t('bookingFlow.stepCalendarMandatory') }}</Chip>
        </div>

        <label
          data-step="deposit"
          class="flex items-start gap-4 border-b border-rule pb-4"
          :class="booking.deposit.selectable ? 'cursor-pointer' : 'opacity-70'"
        >
          <input
            v-model="createDeposit"
            data-option="create_deposit"
            type="checkbox"
            class="mt-1 size-4 flex-none"
            :disabled="!booking.deposit.selectable || !canBook || submitting"
          />
          <div class="min-w-0 flex-1">
            <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepDeposit') }}</div>
            <div
              v-if="booking.deposit.selectable && booking.deposit.amount !== null"
              class="text-small text-muted-foreground tabular-nums"
            >
              {{
                $t('bookingFlow.stepDepositAmount', {
                  amount: formatEuros(booking.deposit.amount),
                  total: formatEuros(booking.quoteOpenGross),
                })
              }}
            </div>
            <div
              v-if="depositHint"
              data-slot="deposit-hint"
              class="mt-1 flex flex-wrap items-center gap-2 text-small text-due"
            >
              <span>{{ depositHint }}</span>
              <Link
                v-if="booking.deposit.reason === 'no_deposit_rule' || booking.deposit.reason === 'missing_invoice_data'"
                href="/einstellungen/zahlung"
                class="text-ring underline underline-offset-2"
              >
                {{ $t('bookingFlow.stepDepositSettingsLink') }}
              </Link>
            </div>
          </div>
        </label>

        <label
          data-step="confirmation"
          class="flex items-start gap-4 border-b border-rule pb-4"
          :class="booking.confirmation.selectable ? 'cursor-pointer' : 'opacity-70'"
        >
          <input
            v-model="sendConfirmation"
            data-option="send_confirmation"
            type="checkbox"
            class="mt-1 size-4 flex-none"
            :disabled="!booking.confirmation.selectable || !canBook || submitting"
          />
          <div class="min-w-0 flex-1">
            <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepConfirmation') }}</div>
            <div v-if="booking.confirmation.recipientEmail" class="text-small text-muted-foreground">
              {{ booking.confirmation.recipientName }} · {{ booking.confirmation.recipientEmail }}
            </div>
            <div v-else-if="booking.confirmation.blocker" class="text-small text-due">
              {{ booking.confirmation.blocker }}
            </div>
          </div>
        </label>

        <label
          v-if="booking.competingInquiries.length > 0"
          data-step="declineDrafts"
          class="flex cursor-pointer items-start gap-4 border-b border-rule pb-4"
        >
          <input
            v-model="createDeclineDrafts"
            data-option="create_decline_drafts"
            type="checkbox"
            class="mt-1 size-4 flex-none"
            :disabled="!canBook || submitting"
          />
          <div class="min-w-0 flex-1">
            <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepDeclineDrafts') }}</div>
            <div class="text-small text-muted-foreground">
              {{ booking.competingInquiries.map((row) => row.name).join(', ') }}
            </div>
            <div class="mt-1 text-small text-muted-foreground">
              {{ $t('bookingFlow.stepDeclineDraftsHint') }}
            </div>
          </div>
        </label>

        <p v-if="booking.contractRequired" class="m-0 text-small text-muted-foreground">
          {{ $t('bookingFlow.contractHint') }}
        </p>
      </div>

      <div class="mt-6 flex flex-wrap items-center gap-2">
        <Button
          v-if="canBook"
          data-action="book"
          variant="default"
          type="button"
          :disabled="submitting"
          @click="submit"
        >
          {{ submitting ? $t('bookingFlow.submitting') : $t('bookingFlow.submit') }}
        </Button>

        <Button
          :as="Link"
          data-action="later"
          variant="secondary"
          href="/anfragen"
        >
          {{ $t('bookingFlow.later') }}
        </Button>
      </div>
    </template>
  </section>
</template>
