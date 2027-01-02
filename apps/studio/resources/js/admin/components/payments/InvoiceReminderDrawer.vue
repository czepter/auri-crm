<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { Button } from '@/ui/button'
import { Input } from '@/ui/input'
import { Textarea } from '@/ui/textarea'
import { Field } from '@/ui/field'
import Chip from '@/ui/page/Chip.vue'
import {
  SlideOver,
  SlideOverBody,
  SlideOverClose,
  SlideOverContent,
  SlideOverDescription,
  SlideOverFooter,
  SlideOverHeader,
  SlideOverTitle,
} from '@/ui/slide-over'
import { formatEuros } from '@/lib/money'
import { clockTime, dayMonth, shortDate, todayIn } from '@/admin/lib/dates'

type RateOption = {
  id: string
  label: string
  remaining: number
  dueOn: string
  reminded: boolean
}

type PreviewState = {
  installmentId: string | null
  installmentLabel: string | null
  installmentRemaining: number
  amount: number
  openAmount: number
  dueOn: string | null
  overdueDays: number | null
  sentOn: string | null
  viewedOn: string | null
  recipientName: string | null
  recipientEmail: string | null
  blocker: string | null
  hasPendingStripePayment: boolean
  subject: string
  message: string
  sendToken: string
  firstReminderSentAt: string | null
  secondReminderSentAt: string | null
  secondReminderDraftStatus: 'pending' | 'discarded' | null
  lastRemindedAt: string | null
  legacyReminded: boolean
  reminderPausedAt: string | null
  reminderEscalatedAt: string | null
  nextReminderOn: string | null
  escalateOn: string | null
  portalVisible: boolean
  installments: RateOption[]
}

const props = defineProps<{
  invoice: App.Payments.Data.InvoiceRowData
}>()

const emit = defineEmits<{
  switchToPayment: []
  updated: []
}>()

const open = defineModel<boolean>('open', { default: false })
const { t } = useI18n()
const page = usePage()
const studioTimezone = computed(() => (page.props.studioTimezone as string | undefined) ?? undefined)

const loading = ref(false)
const sending = ref(false)
const toggling = ref(false)
const editing = ref(false)
const justSent = ref(false)
const mode = ref<'remind' | 'paid'>('remind')
const error = ref<string | null>(null)

const state = ref<PreviewState>(fromRow(props.invoice))
const subject = ref('')
const message = ref('')

function fromRow(row: App.Payments.Data.InvoiceRowData): PreviewState {
  const rate = row.openInstallments.find((item) => item.id === row.reminderInstallmentId) ?? row.openInstallments[0]
  return {
    installmentId: row.reminderInstallmentId,
    installmentLabel: null,
    installmentRemaining: rate?.remaining ?? row.openAmount,
    amount: row.amount,
    openAmount: row.openAmount,
    dueOn: row.dueOn,
    overdueDays: row.overdueDays,
    sentOn: row.sentOn,
    viewedOn: row.viewedOn,
    recipientName: row.mailRecipientName ?? row.contact,
    recipientEmail: row.mailRecipientEmail,
    blocker: row.mailBlocker,
    hasPendingStripePayment: row.hasPendingStripePayment,
    subject: '',
    message: '',
    sendToken: '',
    firstReminderSentAt: row.firstReminderSentAt,
    secondReminderSentAt: row.secondReminderSentAt,
    secondReminderDraftStatus: row.secondReminderDraftPending ? 'pending' : null,
    lastRemindedAt: row.lastRemindedAt,
    legacyReminded: row.legacyReminded,
    reminderPausedAt: row.reminderPausedAt,
    reminderEscalatedAt: row.reminderEscalatedAt,
    nextReminderOn: row.nextReminderOn,
    escalateOn: row.escalateOn,
    portalVisible: false,
    installments: [],
  }
}

function xsrfToken(): string {
  const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)
  return match ? decodeURIComponent(match[1]) : ''
}

async function loadPreview(installmentId?: string) {
  loading.value = true
  error.value = null
  editing.value = false
  justSent.value = false
  mode.value = 'remind'
  if (!installmentId) {
    state.value = fromRow(props.invoice)
  }

  try {
    const query = installmentId ? `?installment_id=${encodeURIComponent(installmentId)}` : ''
    const response = await fetch(`/rechnungen/${props.invoice.id}/erinnerung${query}`, {
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
    })
    if (!response.ok) {
      error.value = t('invoiceReminder.loadError')
      return
    }
    const data = (await response.json()) as PreviewState
    state.value = {
      ...data,
      secondReminderDraftStatus: data.secondReminderDraftStatus ?? null,
      installmentRemaining: data.installmentRemaining ?? data.openAmount,
      lastRemindedAt: data.lastRemindedAt ?? data.firstReminderSentAt,
      legacyReminded: Boolean(data.legacyReminded),
      installments: data.installments ?? [],
    }
    subject.value = data.subject
    message.value = data.message
  } catch {
    error.value = t('invoiceReminder.loadError')
  } finally {
    loading.value = false
  }
}

watch(open, (isOpen) => {
  if (isOpen) {
    loadPreview()
  }
}, { immediate: true })

watch(mode, (value) => {
  if (value === 'paid') {
    open.value = false
    emit('switchToPayment')
  }
})

const reminded = computed(() => state.value.firstReminderSentAt !== null || state.value.legacyReminded)
const isLegacyOnly = computed(() => state.value.legacyReminded && state.value.firstReminderSentAt === null)
const paused = computed(() => state.value.reminderPausedAt !== null)

const summaryLine = computed(() => {
  if (state.value.viewedOn) return t('invoiceReminder.viewedNotReminded', { date: dayMonth(state.value.viewedOn) })
  if (state.value.sentOn) return t('invoiceReminder.sentNotReminded', { date: dayMonth(state.value.sentOn) })
  return t('invoiceReminder.notReminded')
})

const displayAmount = computed(() => state.value.installmentRemaining || state.value.openAmount || state.value.amount)

const title = computed(() => {
  const amount = formatEuros(displayAmount.value)
  return state.value.recipientName
    ? t('invoiceReminder.title', { amount, recipient: state.value.recipientName })
    : amount
})

const subtitle = computed(() => {
  const date = state.value.dueOn ? shortDate(state.value.dueOn) : ''
  if (state.value.installmentLabel && date) {
    return t('invoiceReminder.subtitle', { label: state.value.installmentLabel, number: props.invoice.number, date })
  }
  return date
    ? t('invoiceReminder.subtitleSimple', { number: props.invoice.number, date })
    : props.invoice.number
})

const sentSubtitle = computed(() => {
  const amount = formatEuros(displayAmount.value)
  return state.value.recipientName
    ? t('invoiceReminder.sentSub', { amount, recipient: state.value.recipientName, number: props.invoice.number })
    : t('invoiceReminder.sentSubNoRecipient', { amount, number: props.invoice.number })
})

const sentTimeLine = computed(() => {
  const at = state.value.firstReminderSentAt ?? state.value.lastRemindedAt
  if (!at) return ''
  const day = at.slice(0, 10)
  const today = todayIn(studioTimezone.value)
  return day === today
    ? t('invoiceReminder.sentAtToday', { time: clockTime(at, studioTimezone.value) })
    : `${shortDate(at, studioTimezone.value)}, ${clockTime(at, studioTimezone.value)} Uhr`
})

async function sendReminder() {
  if (sending.value || state.value.blocker || !state.value.recipientEmail) return

  sending.value = true
  error.value = null

  try {
    const response = await fetch(`/rechnungen/${props.invoice.id}/erinnern`, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': xsrfToken(),
      },
      credentials: 'same-origin',
      body: JSON.stringify({
        subject: subject.value,
        message: message.value,
        installment_id: state.value.installmentId,
        send_token: state.value.sendToken || undefined,
      }),
    })

    const data = await response.json()

    if (!response.ok) {
      const firstError = data?.errors ? Object.values<string[]>(data.errors).flat()[0] : data?.message
      error.value = firstError ?? t('invoiceReminder.loadError')
      return
    }

    state.value = {
      ...state.value,
      installmentId: data.installmentId ?? state.value.installmentId,
      recipientEmail: data.recipientEmail ?? state.value.recipientEmail,
      firstReminderSentAt: data.firstReminderSentAt,
      secondReminderSentAt: data.secondReminderSentAt,
      reminderPausedAt: data.reminderPausedAt,
      reminderEscalatedAt: data.reminderEscalatedAt,
      nextReminderOn: data.nextReminderOn,
      escalateOn: data.escalateOn,
    }
    justSent.value = true
    emit('updated')
    router.reload({ only: ['invoices', 'invoice'] })
  } catch {
    error.value = t('invoiceReminder.loadError')
  } finally {
    sending.value = false
  }
}

async function toggleAutomation() {
  if (toggling.value || !state.value.installmentId) return

  toggling.value = true
  error.value = null

  try {
    const response = await fetch(`/raten/${state.value.installmentId}/erinnerung-automatik`, {
      method: 'PATCH',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': xsrfToken(),
      },
      credentials: 'same-origin',
      body: JSON.stringify({ paused: !paused.value }),
    })

    if (!response.ok) {
      error.value = t('invoiceReminder.loadError')
      return
    }

    const data = await response.json()
    state.value = {
      ...state.value,
      reminderPausedAt: data.reminderPausedAt,
      nextReminderOn: data.nextReminderOn,
      escalateOn: data.escalateOn,
    }
    emit('updated')
    router.reload({ only: ['invoices', 'invoice'] })
  } catch {
    error.value = t('invoiceReminder.loadError')
  } finally {
    toggling.value = false
  }
}
</script>

<template>
  <SlideOver v-model:open="open">
    <SlideOverContent width="md">
      <template v-if="!reminded">
        <SlideOverHeader>
          <div class="flex items-center gap-2">
            <Chip :tone="state.overdueDays !== null ? 'danger' : 'warn'">
              {{ state.overdueDays !== null ? $t('invoicesOverview.overdueDays', {}, state.overdueDays) : $t('invoicesOverview.open') }}
            </Chip>
          </div>
          <SlideOverTitle>{{ title }}</SlideOverTitle>
          <SlideOverDescription>{{ subtitle }}</SlideOverDescription>
        </SlideOverHeader>

        <SlideOverBody>
          <div v-if="state.installments.length > 1" class="flex flex-wrap gap-2">
            <Button
              v-for="item in state.installments"
              :key="item.id"
              type="button"
              :variant="item.id === state.installmentId ? 'default' : 'outline'"
              @click="loadPreview(item.id)"
            >
              {{ item.label }} · {{ formatEuros(item.remaining) }}
            </Button>
          </div>

          <div class="rounded-[var(--r)] bg-sunk p-4 text-small text-ink-2">
            <div class="font-semibold text-foreground">{{ $t('invoiceReminder.noPayment') }}</div>
            <div>{{ summaryLine }}</div>
          </div>

          <div class="flex flex-col gap-2 max-[640px]:hidden">
            <h3 class="m-0 text-small font-semibold text-ink-2">{{ $t('invoiceReminder.whatNext') }}</h3>
            <label class="flex cursor-pointer items-start gap-4 rounded-[var(--r)] border border-border p-4" :class="mode === 'remind' && 'border-foreground bg-sunk'">
              <input v-model="mode" type="radio" value="remind" class="mt-1">
              <span class="flex flex-col gap-1">
                <span class="text-body font-semibold text-foreground">{{ $t('invoiceReminder.optionRemind') }}</span>
                <span class="text-small text-ink-2">
                  {{ state.portalVisible ? $t('invoiceReminder.optionRemindPortal') : $t('invoiceReminder.optionRemindMail', { email: state.recipientEmail ?? '' }) }}
                </span>
              </span>
            </label>
            <label class="flex cursor-pointer items-start gap-4 rounded-[var(--r)] border border-border p-4" :class="mode === 'paid' && 'border-foreground bg-sunk'">
              <input v-model="mode" type="radio" value="paid" class="mt-1">
              <span class="flex flex-col gap-1">
                <span class="text-body font-semibold text-foreground">{{ $t('invoiceReminder.optionPaid') }}</span>
                <span class="text-small text-ink-2">{{ $t('invoiceReminder.optionPaidHint') }}</span>
              </span>
            </label>
          </div>

          <div v-if="state.blocker" role="alert" class="rounded-[var(--r)] border border-destructive/30 bg-destructive/10 p-4 text-small text-destructive">
            {{ state.blocker }}
          </div>

          <div v-else class="flex flex-col gap-2">
            <h3 class="m-0 text-small font-semibold text-ink-2">{{ $t('invoiceReminder.yourMessage') }}</h3>

            <template v-if="!editing">
              <div class="flex flex-col gap-2 rounded-[var(--r)] border border-border bg-background p-4 text-small">
                <div class="text-ink-2">{{ $t('invoiceReminder.to', { email: state.recipientEmail ?? '' }) }}</div>
                <div class="font-semibold text-foreground">{{ $t('invoiceReminder.subjectLine', { subject }) }}</div>
                <div class="whitespace-pre-line text-foreground">{{ message }}</div>
              </div>
              <div>
                <Button variant="ghost" type="button" @click="editing = true">{{ $t('invoiceReminder.editText') }}</Button>
              </div>
            </template>

            <template v-else>
              <div class="flex flex-col gap-4">
                <Field v-slot="{ id }" :label="$t('invoiceReminder.subject')">
                  <Input :id="id" v-model="subject" type="text" />
                </Field>
                <Field v-slot="{ id }" :label="$t('invoiceReminder.message')">
                  <Textarea :id="id" v-model="message" rows="6" />
                </Field>
                <div>
                  <Button variant="ghost" type="button" @click="editing = false">{{ $t('invoiceReminder.hideEdit') }}</Button>
                </div>
              </div>
            </template>
          </div>

          <p v-if="error" role="alert" class="m-0 text-small text-destructive">{{ error }}</p>
        </SlideOverBody>

        <SlideOverFooter>
          <Button
            type="button"
            variant="ghost"
            class="hidden max-[640px]:inline-flex"
            @click="mode = 'paid'"
          >
            {{ $t('invoiceReminder.alreadyPaid') }}
          </Button>
          <Button
            type="button"
            :disabled="loading || sending || !!state.blocker || !state.recipientEmail"
            :state="sending ? 'loading' : 'idle'"
            @click="sendReminder"
          >
            {{ $t('invoiceReminder.send') }}
          </Button>
        </SlideOverFooter>
      </template>

      <template v-else>
        <SlideOverHeader>
          <div class="flex items-center gap-2">
            <Chip tone="success">{{ isLegacyOnly ? $t('invoiceReminder.legacyChip') : $t('invoiceReminder.sentChip') }}</Chip>
          </div>
          <SlideOverTitle>{{ justSent ? $t('invoiceReminder.sentTitle') : $t('invoiceReminder.statusTitle') }}</SlideOverTitle>
          <SlideOverDescription>{{ sentSubtitle }}</SlideOverDescription>
        </SlideOverHeader>

        <SlideOverBody>
          <div v-if="state.installments.length > 1" class="flex flex-wrap gap-2">
            <Button
              v-for="item in state.installments"
              :key="item.id"
              type="button"
              :variant="item.id === state.installmentId ? 'default' : 'outline'"
              @click="loadPreview(item.id)"
            >
              {{ item.label }} · {{ formatEuros(item.remaining) }}
            </Button>
          </div>

          <div role="status" class="rounded-[var(--r)] bg-ok-bg p-4 text-small">
            <div class="font-semibold text-foreground">{{ $t('invoiceReminder.sentTo', { email: state.recipientEmail ?? '' }) }}</div>
            <div class="text-ink-2">{{ sentTimeLine }}</div>
          </div>

          <div v-if="!isLegacyOnly" class="flex flex-col gap-2">
            <h3 class="m-0 text-small font-semibold text-ink-2">{{ $t('invoiceReminder.nextSteps') }}</h3>
            <ul class="m-0 flex list-none flex-col gap-4 p-0">
              <li v-if="state.dueOn" class="flex items-start gap-4">
                <span aria-hidden="true" class="mt-1 size-3 shrink-0 rounded-full border-2 border-ring bg-ring" />
                <div class="flex flex-col">
                  <span class="font-semibold text-foreground">{{ $t('invoiceReminder.stepDue') }}</span>
                  <span class="text-small text-ink-2">{{ shortDate(state.dueOn) }}</span>
                </div>
              </li>
              <li v-if="state.firstReminderSentAt" class="flex items-start gap-4">
                <span aria-hidden="true" class="mt-1 size-3 shrink-0 rounded-full border-2 border-ring bg-ring" />
                <div class="flex flex-col">
                  <span class="font-semibold text-foreground">{{ $t('invoiceReminder.stepFirst') }}</span>
                  <span class="text-small text-ink-2">{{ $t('invoiceReminder.stepFirstByYou', { date: shortDate(state.firstReminderSentAt, studioTimezone) }) }}</span>
                </div>
              </li>
              <li class="flex items-start gap-4">
                <span
                  aria-hidden="true"
                  class="mt-1 size-3 shrink-0 rounded-full border-2"
                  :class="state.secondReminderSentAt ? 'border-ring bg-ring' : 'border-control bg-background'"
                />
                <div class="flex flex-col">
                  <span class="font-semibold text-foreground">{{ $t('invoiceReminder.stepSecond') }}</span>
                  <span class="text-small text-ink-2">
                    <template v-if="state.secondReminderSentAt">
                      {{ $t('invoiceReminder.stepSecondSent', { date: shortDate(state.secondReminderSentAt, studioTimezone) }) }}
                    </template>
                    <template v-else-if="state.secondReminderDraftStatus === 'pending'">
                      {{ $t('invoiceReminder.stepSecondDraft') }}
                    </template>
                    <template v-else-if="state.secondReminderDraftStatus === 'discarded'">
                      {{ $t('invoiceReminder.stepSecondDiscarded') }}
                    </template>
                    <template v-else-if="paused">
                      {{ $t('invoiceReminder.stepPaused') }}
                    </template>
                    <template v-else-if="state.nextReminderOn">
                      {{ $t('invoiceReminder.stepSecondAuto', { date: shortDate(state.nextReminderOn) }) }}
                    </template>
                  </span>
                </div>
              </li>
              <li class="flex items-start gap-4">
                <span
                  aria-hidden="true"
                  class="mt-1 size-3 shrink-0 rounded-full border-2"
                  :class="state.reminderEscalatedAt ? 'border-ring bg-ring' : 'border-control bg-background'"
                />
                <div class="flex flex-col">
                  <span class="font-semibold text-foreground">{{ $t('invoiceReminder.stepCall') }}</span>
                  <span class="text-small text-ink-2">
                    <template v-if="state.reminderEscalatedAt">
                      {{ $t('invoiceReminder.stepCallDate', { date: shortDate(state.reminderEscalatedAt, studioTimezone) }) }}
                    </template>
                    <template v-else-if="paused">
                      {{ $t('invoiceReminder.stepPaused') }}
                    </template>
                    <template v-else-if="state.escalateOn">
                      {{ $t('invoiceReminder.stepCallDate', { date: shortDate(state.escalateOn) }) }}
                    </template>
                  </span>
                </div>
              </li>
            </ul>
          </div>

          <p v-if="error" role="alert" class="m-0 text-small text-destructive">{{ error }}</p>
        </SlideOverBody>

        <SlideOverFooter>
          <Button
            v-if="!isLegacyOnly && state.installmentId && state.openAmount > 0 && !state.reminderEscalatedAt"
            variant="ghost"
            type="button"
            class="mr-auto max-[640px]:mr-0"
            :disabled="toggling"
            @click="toggleAutomation"
          >
            {{ paused ? $t('invoiceReminder.resumeRate') : $t('invoiceReminder.pauseRate') }}
          </Button>
          <SlideOverClose as-child>
            <Button type="button">{{ $t('invoiceReminder.done') }}</Button>
          </SlideOverClose>
        </SlideOverFooter>
      </template>
    </SlideOverContent>
  </SlideOver>
</template>
