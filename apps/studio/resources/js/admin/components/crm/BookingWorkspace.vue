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
import BookingResultPanel from './BookingResultPanel.vue'
import type { BookingResult } from './BookingResultPanel.vue'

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

const props = withDefaults(
  defineProps<{
    leadId: string
    leadName: string
    canBook: boolean
    canManageSettings?: boolean
    booking: BookingPreview
  }>(),
  {
    canManageSettings: false,
  },
)

const { t } = useI18n()

const mailableCompetitors = computed(() => props.booking.competingInquiries.filter((row) => row.hasEmail))
const canCreateDeclineDrafts = computed(() => mailableCompetitors.value.length > 0)

const createDeposit = ref(props.booking.deposit.selectable)
const sendConfirmation = ref(props.booking.confirmation.selectable)
const createDeclineDrafts = ref(canCreateDeclineDrafts.value)
const submitting = ref(false)
const requestError = ref<string | null>(null)
const result = ref<BookingResult | null>(null)

watch(
  () => props.leadId,
  () => {
    createDeposit.value = props.booking.deposit.selectable
    sendConfirmation.value = props.booking.confirmation.selectable
    createDeclineDrafts.value = canCreateDeclineDrafts.value
    submitting.value = false
    requestError.value = null
    result.value = null
  },
)

const formattedDate = computed(() => (props.booking.primaryDate ? shortDate(props.booking.primaryDate) : null))

const depositHint = computed(() => {
  const { reason } = props.booking.deposit
  if (reason === 'no_deposit_rule') return t('bookingFlow.stepDepositNoRule')
  if (reason === 'missing_invoice_data') return t('bookingFlow.stepDepositMissingData')
  if (reason === 'already_billed') return t('bookingFlow.stepDepositAlreadyBilled')
  if (reason === 'recipient_erased') return t('bookingFlow.stepDepositRecipientErased')
  if (reason === 'no_primary_contact') return t('bookingFlow.stepDepositNoPrimaryContact')
  return null
})

const depositSettingsLink = computed(() => {
  if (!props.canManageSettings) return null
  if (props.booking.deposit.reason === 'missing_invoice_data') {
    return { href: '/einstellungen/allgemein', label: t('bookingFlow.stepDepositProfileSettingsLink') }
  }
  if (props.booking.deposit.reason === 'no_deposit_rule') {
    return { href: '/einstellungen/zahlung', label: t('bookingFlow.stepDepositSettingsLink') }
  }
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
        quote_id: props.booking.quoteId,
        create_deposit: props.booking.deposit.selectable && createDeposit.value,
        send_confirmation: props.booking.confirmation.selectable && sendConfirmation.value,
        create_decline_drafts: canCreateDeclineDrafts.value && createDeclineDrafts.value,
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

    <BookingResultPanel
      v-if="result"
      :result="result"
      :can-book="canBook"
      :show-project-link="true"
    />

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
                v-if="depositSettingsLink"
                :href="depositSettingsLink.href"
                class="text-ring underline underline-offset-2"
              >
                {{ depositSettingsLink.label }}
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
          class="flex items-start gap-4 border-b border-rule pb-4"
          :class="canCreateDeclineDrafts ? 'cursor-pointer' : 'opacity-70'"
        >
          <input
            v-model="createDeclineDrafts"
            data-option="create_decline_drafts"
            type="checkbox"
            class="mt-1 size-4 flex-none"
            :disabled="!canCreateDeclineDrafts || !canBook || submitting"
          />
          <div class="min-w-0 flex-1">
            <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepDeclineDrafts') }}</div>
            <div class="text-small text-muted-foreground">
              {{ (canCreateDeclineDrafts ? mailableCompetitors : booking.competingInquiries).map((row) => row.name).join(', ') }}
            </div>
            <div v-if="!canCreateDeclineDrafts" class="mt-1 text-small text-due">
              {{ $t('bookingFlow.stepDeclineDraftsNoEmail') }}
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
