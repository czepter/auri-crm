<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { Alert, AlertTitle } from '@/ui/alert'
import { Button } from '@/ui/button'
import Chip from '@/ui/page/Chip.vue'
import { formatEuros } from '@/lib/money'
import { shortDate } from '@/admin/lib/dates'
import { xsrfHeader } from '@/admin/lib/multipartUpload'

export type BookingResult = {
  caseId: string
  projectHref: string
  booked: boolean
  contractRequired: boolean
  contractHref: string
  options: {
    quote_id: string
    create_deposit: boolean
    send_confirmation: boolean
    create_decline_drafts: boolean
  }
  steps: {
    calendar: { status: string; alreadyDone: boolean; date: string | null }
    deposit: {
      status: string
      alreadyDone: boolean
      reason: string | null
      message: string | null
      retryable: boolean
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
      message: string | null
      retryable: boolean
      created: number
      existing: number
      drafts: { id: string; caseId: string; caseName: string; href: string }[]
    }
  }
}

const props = withDefaults(
  defineProps<{
    result: BookingResult
    canBook: boolean
    showProjectLink?: boolean
  }>(),
  {
    showProjectLink: true,
  },
)

const { t } = useI18n()

const current = ref<BookingResult>(props.result)
const retrying = ref(false)
const requestError = ref<string | null>(null)

watch(
  () => props.result,
  (next) => {
    current.value = next
    requestError.value = null
  },
)

const formattedDate = computed(() =>
  current.value.steps.calendar.date ? shortDate(current.value.steps.calendar.date) : null,
)

const hasRetryableFailure = computed(() => {
  const { deposit, confirmation, declineDrafts } = current.value.steps
  return (
    (deposit.status === 'failed' && deposit.retryable) ||
    (confirmation.status === 'failed' && confirmation.retryable) ||
    (declineDrafts.status === 'failed' && declineDrafts.retryable)
  )
})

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

async function retry() {
  if (retrying.value || !props.canBook) return
  retrying.value = true
  requestError.value = null

  try {
    const response = await fetch(`/anfragen/${current.value.caseId}/buchen`, {
      method: 'POST',
      headers: {
        ...xsrfHeader(),
        Accept: 'application/json',
        'Content-Type': 'application/json',
      },
      body: JSON.stringify(current.value.options),
    })

    if (!response.ok) {
      requestError.value = t('bookingFlow.networkError')
      return
    }

    current.value = (await response.json()) as BookingResult

    if (!props.showProjectLink && !hasRetryableFailure.value) {
      router.reload()
    }
  } catch {
    requestError.value = t('bookingFlow.networkError')
  } finally {
    retrying.value = false
  }
}
</script>

<template>
  <section
    data-slot="booking-result-panel"
    :class="showProjectLink ? '' : 'rounded-[var(--r-lg)] border border-border bg-background p-6'"
    :aria-label="$t('bookingFlow.title')"
  >
    <h2 v-if="!showProjectLink" class="m-0 pb-4 border-b border-rule text-title font-semibold text-foreground">
      {{ $t('bookingFlow.title') }}
    </h2>

    <Alert v-if="requestError" variant="danger" role="alert" class="mt-4">
      <AlertTitle>{{ requestError }}</AlertTitle>
    </Alert>

    <div class="mt-4 flex flex-col gap-2">
      <div
        data-result-step="calendar"
        :data-status="current.steps.calendar.status"
        class="flex items-center justify-between gap-4 border-b border-rule py-2"
      >
        <div>
          <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepCalendar') }}</div>
          <div class="text-small text-muted-foreground">
            {{ formattedDate ? $t('bookingFlow.stepCalendarDate', { date: formattedDate }) : $t('bookingFlow.stepCalendarNoDate') }}
          </div>
        </div>
        <Chip :tone="statusTone(current.steps.calendar.status)">
          {{ statusLabel(current.steps.calendar.status) }}
        </Chip>
      </div>

      <div
        data-result-step="deposit"
        :data-status="current.steps.deposit.status"
        class="flex items-center justify-between gap-4 border-b border-rule py-2"
      >
        <div>
          <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepDeposit') }}</div>
          <div v-if="current.steps.deposit.invoiceNumber" class="text-small text-muted-foreground">
            {{ current.steps.deposit.invoiceNumber }}
            <template v-if="current.steps.deposit.amount !== null">
              · {{ formatEuros(current.steps.deposit.amount) }}
            </template>
          </div>
          <div
            v-else-if="current.steps.deposit.message"
            class="text-small"
            :class="current.steps.deposit.status === 'failed' ? 'text-destructive' : 'text-muted-foreground'"
          >
            {{ current.steps.deposit.message }}
          </div>
        </div>
        <Chip :tone="statusTone(current.steps.deposit.status)">
          {{ statusLabel(current.steps.deposit.status) }}
        </Chip>
      </div>

      <div
        data-result-step="confirmation"
        :data-status="current.steps.confirmation.status"
        class="flex items-center justify-between gap-4 border-b border-rule py-2"
      >
        <div>
          <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepConfirmation') }}</div>
          <div
            v-if="current.steps.confirmation.message"
            class="text-small"
            :class="current.steps.confirmation.status === 'failed' ? 'text-destructive' : 'text-muted-foreground'"
          >
            {{ current.steps.confirmation.message }}
          </div>
        </div>
        <Chip :tone="statusTone(current.steps.confirmation.status)">
          {{ statusLabel(current.steps.confirmation.status) }}
        </Chip>
      </div>

      <div
        data-result-step="declineDrafts"
        :data-status="current.steps.declineDrafts.status"
        class="flex items-center justify-between gap-4 py-2"
      >
        <div>
          <div class="text-body font-semibold text-foreground">{{ $t('bookingFlow.stepDeclineDrafts') }}</div>
          <div v-if="current.steps.declineDrafts.drafts.length > 0" class="text-small text-muted-foreground">
            {{ current.steps.declineDrafts.drafts.map((d) => d.caseName).join(', ') }}
          </div>
          <div
            v-else-if="current.steps.declineDrafts.message"
            class="text-small"
            :class="current.steps.declineDrafts.status === 'failed' ? 'text-destructive' : 'text-muted-foreground'"
          >
            {{ current.steps.declineDrafts.message }}
          </div>
        </div>
        <Chip :tone="statusTone(current.steps.declineDrafts.status)">
          {{ statusLabel(current.steps.declineDrafts.status) }}
        </Chip>
      </div>
    </div>

    <div class="mt-4 flex flex-wrap items-center gap-2">
      <Button
        v-if="hasRetryableFailure && canBook"
        data-action="retry"
        variant="default"
        type="button"
        :disabled="retrying"
        @click="retry"
      >
        {{ retrying ? $t('bookingFlow.submitting') : $t('bookingFlow.retry') }}
      </Button>

      <Button
        v-if="showProjectLink"
        :as="Link"
        :variant="hasRetryableFailure ? 'secondary' : 'default'"
        :href="current.projectHref"
      >
        {{ $t('bookingFlow.openProject') }}
      </Button>

      <Button
        v-if="current.steps.declineDrafts.drafts.length > 0"
        :as="Link"
        variant="secondary"
        href="/posteingang/entwuerfe"
      >
        {{ $t('bookingFlow.openDrafts') }}
      </Button>

      <Button
        v-if="current.contractRequired"
        :as="Link"
        variant="secondary"
        :href="current.contractHref"
      >
        {{ $t('bookingFlow.openContract') }}
      </Button>
    </div>
  </section>
</template>
