<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { toast } from 'vue-sonner'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import Page from '@/ui/page/Page.vue'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import {
  SlideOver,
  SlideOverBody,
  SlideOverContent,
  SlideOverHeader,
  SlideOverTitle,
} from '@/ui/slide-over'
import InvoiceReminderDrawer from '@/admin/components/payments/InvoiceReminderDrawer.vue'
import InstallmentPaidDialog from '@/admin/components/payments/InstallmentPaidDialog.vue'
import InquiryReplyWorkspace from '@/admin/components/crm/InquiryReplyWorkspace.vue'
import BookingWorkspace from '@/admin/components/crm/BookingWorkspace.vue'
import type { BookingPreview } from '@/admin/components/crm/BookingWorkspace.vue'
import { completeTask } from '@/admin/lib/undoable'
import { formatEurosRounded } from '@/lib/money'
import { dayMonth, dayWithWeekday, longDate } from '@/admin/lib/dates'

export type StartOfDayKpis = {
  open: number
  overdue: number
  pendingQuotes: number
  receivedThisMonth: number
  creditedThisMonth?: number
  receivedCount: number
  receivedMonth: string
}

export type DayShoot = {
  id: string
  projectId: string
  time: string | null
  title: string
  venue: string | null
  mapsUrl: string | null
  people: string | null
  importantNote: string | null
  paymentSummary:
    | { status: 'paid'; amount: number }
    | { status: 'partial'; paid: number; open: number }
    | { status: 'open'; amount: number }
    | null
  phone: string | null
  shotListHref: string
  projectHref: string
}

export type DayNextShoot = {
  date: string
  time: string | null
  title: string
  venue: string | null
  href: string
}

export type DayWorkItem = {
  key: string
  title: string
  subtitle: string | null
  href: string
  actionLabel: string
  assetCount?: number | null
}

export type TodoItem =
  | {
      kind: 'overdue_invoice'
      key: string
      highlighted: boolean
      title: string
      overdueDays: number
      amount: number
      reminderState: 'unsent' | 'unreminded' | 'first_sent' | 'second_sent' | 'escalated' | 'legacy'
      detail: string
      invoice: App.Payments.Data.InvoiceRowData
      canCallTask: boolean
      hasCallTask: boolean
      callTaskHref: string | null
      href: string
    }
  | {
      kind: 'inquiry'
      key: string
      highlighted: boolean
      caseId: string
      title: string
      waitingDays: number
      hasConflict: boolean
      detail: string
      canReply: boolean
      href: string
    }
  | {
      kind: 'accepted_quote'
      key: string
      highlighted: boolean
      caseId: string
      title: string
      amount: number
      detail: string
      canBook: boolean
      href: string
    }
  | {
      kind: 'expiring_quote'
      key: string
      highlighted: boolean
      quoteId: string
      title: string
      validUntil: string
      amount: number
      nudges: number
      detail: string
      canFollowUp: boolean
      href: string
    }
  | {
      kind: 'task'
      key: string
      highlighted: boolean
      title: string
      detail: string
      task: App.Crm.Data.TaskRowData
      canComplete: boolean
      href: string
    }

export type SinceYesterdayItem = {
  key: string
  kind: 'payment' | 'form' | 'favorites' | 'selection' | 'document_view' | 'gallery_view' | 'activity'
  title: string
  subtitle: string
  href: string
  count: number | null
}

export type WeekDayGroup = {
  date: string
  items: {
    key: string
    title: string
    time: string | null
    href: string
  }[]
}

export type EmptyPipelineData = {
  lastInquiryAt: string | null
  daysSinceLastInquiry: number | null
  dormantContacts: {
    count: number
    yearLabel: string | null
    href: string
  } | null
  freeSaturdays: {
    date: string
    href: string | null
  }[]
}

type ReplyPreviewPayload = {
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
  partialReply: { token: string; subject: string; body: string } | null
  replyBlocker: string | null
  latestMessageId: string | null
  canManageMessages: boolean
  canManageQuotes: boolean
  canManageShoots: boolean
}

type BookingPreviewPayload = {
  leadId: string
  leadName: string
  canBook: boolean
  canManageSettings: boolean
  booking: BookingPreview
}

const props = defineProps<{
  today: string
  hour: number
  firstName: string
  state: 'full' | 'no_shoot' | 'pipeline_empty'
  kpis: StartOfDayKpis | null
  day: {
    todayShoots: DayShoot[]
    nextShoot: DayNextShoot | null
    laterWork: DayWorkItem[]
  }
  todoItems: TodoItem[]
  sinceYesterday: SinceYesterdayItem[]
  thisWeek: WeekDayGroup[]
  emptyPipeline: EmptyPipelineData | null
}>()

const { t } = useI18n()
const page = usePage()
const can = computed(() => (page.props.auth as { can?: string[] } | undefined)?.can ?? [])

const dateHeading = computed(() => longDate(`${props.today}T12:00:00`))
const primaryShoot = computed(() => props.day.todayShoots[0] ?? null)
const extraShoots = computed(() => props.day.todayShoots.slice(1))

const greeting = computed(() => {
  const key = props.hour < 12 ? 'dashboard.greetingMorning' : props.hour < 18 ? 'dashboard.greetingDay' : 'dashboard.greetingEvening'
  return t(key, { name: props.firstName })
})

const desktopHeadline = computed(() => {
  if (primaryShoot.value) {
    const tail = primaryShoot.value.time
      ? t('dashboard.headlineShootAt', { time: primaryShoot.value.time })
      : t('dashboard.headlineShootToday')
    return `${greeting.value} ${tail}`
  }

  if (props.todoItems.length === 0) {
    return `${greeting.value} ${t('dashboard.headlineNothingDue')}`
  }

  return `${greeting.value} ${t('dashboard.headlineNoShoot')}`
})

const mobileHeadline = computed(() => {
  if (primaryShoot.value) {
    return primaryShoot.value.time
      ? t('dashboard.headlineMobileShootAt', { time: primaryShoot.value.time })
      : t('dashboard.headlineMobileShootToday')
  }

  return props.todoItems.length === 0
    ? t('dashboard.headlineMobileNothingDue')
    : t('dashboard.headlineMobileNoShoot')
})

const primaryTodo = computed(() => props.todoItems.find((item) => item.highlighted) ?? null)
const secondaryTodos = computed(() => props.todoItems.filter((item) => !item.highlighted))

const CREATE = computed(() => [
  { label: 'create.lead', href: '/anfragen/neu', perm: 'manage_leads' },
  { label: 'create.shoot', href: '/shootings/neu', perm: 'manage_shoots' },
  { label: 'create.quote', href: '/angebote/neu', perm: 'manage_quotes' },
  { label: 'create.questionnaire', href: '/frageboegen/neu', perm: 'manage_form_templates' },
  { label: 'create.gallery', href: '/galerien/neu', perm: 'manage_shoots' },
].filter((item) => can.value.includes(item.perm)))

function formatNextShootDate(shoot: DayNextShoot): string {
  const time = shoot.time ?? t('dashboard.allDay')
  return `${formatWeekDate(shoot.date)}, ${time}`
}

function formatPaymentSummary(summary: NonNullable<DayShoot['paymentSummary']>): string {
  if (summary.status === 'paid') {
    return t('dashboard.paidYes', { amount: formatEurosRounded(summary.amount) })
  }
  if (summary.status === 'partial') {
    return t('dashboard.paidPartial', {
      paid: formatEurosRounded(summary.paid),
      total: formatEurosRounded(summary.paid + summary.open),
    })
  }
  return t('dashboard.paidOpen', { amount: formatEurosRounded(summary.amount) })
}

function formatWeekDate(iso: string): string {
  const formatted = dayWithWeekday(`${iso}T12:00:00`) ?? iso
  return formatted.replace(/\.20\d\d$/, '.')
}

function xsrfToken(): string {
  const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)
  return match ? decodeURIComponent(match[1]) : ''
}

// 816 Slide-over (Invoice reminder + payment dialog)
const activeReminderInvoice = ref<App.Payments.Data.InvoiceRowData | null>(null)
const reminderOpen = ref(false)
const activePaymentInvoice = ref<App.Payments.Data.InvoiceRowData | null>(null)
const paymentOpen = ref(false)

function openReminder(invoice: App.Payments.Data.InvoiceRowData) {
  activeReminderInvoice.value = invoice
  reminderOpen.value = true
}

function editReplyInquiry() {
  if (!replyCaseHref.value) return
  replyOpen.value = false
  router.visit(`${replyCaseHref.value}?bearbeiten=1`)
}

function switchToPayment() {
  if (!activeReminderInvoice.value) return
  activePaymentInvoice.value = activeReminderInvoice.value
  paymentOpen.value = true
}

// "Am Telefon klären" idempotent call task creation
const callTaskInFlight = ref<Record<string, boolean>>({})
const callTaskCreatedHref = ref<Record<string, string>>({})

async function createCallTask(invoiceId: string) {
  if (callTaskInFlight.value[invoiceId] || callTaskCreatedHref.value[invoiceId]) return
  callTaskInFlight.value = { ...callTaskInFlight.value, [invoiceId]: true }

  try {
    const response = await fetch(`/rechnungen/${invoiceId}/telefon-aufgabe`, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': xsrfToken(),
      },
      credentials: 'same-origin',
    })

    if (!response.ok) {
      toast.error(t('dashboard.callTaskFailed'))
      return
    }

    const data = (await response.json()) as { taskId: string; created: boolean; href: string }
    callTaskCreatedHref.value = { ...callTaskCreatedHref.value, [invoiceId]: data.href }
    toast.success(t('dashboard.callTaskCreated'))
  } catch {
    toast.error(t('dashboard.callTaskFailed'))
  } finally {
    callTaskInFlight.value = { ...callTaskInFlight.value, [invoiceId]: false }
  }
}

// 814 Slide-over (Inquiry reply)
const replyOpen = ref(false)
const replyLoading = ref(false)
const replyError = ref<string | null>(null)
const replyPayload = ref<ReplyPreviewPayload | null>(null)
const replyCaseHref = ref<string | null>(null)

async function openReplyDrawer(caseId: string, href: string) {
  replyOpen.value = true
  replyLoading.value = true
  replyError.value = null
  replyPayload.value = null
  replyCaseHref.value = href

  try {
    const response = await fetch(`/anfragen/${caseId}/antwort-vorschau`, {
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
    })
    if (!response.ok) {
      replyError.value = t('dashboard.drawerLoadError')
      return
    }
    replyPayload.value = (await response.json()) as ReplyPreviewPayload
  } catch {
    replyError.value = t('dashboard.drawerLoadError')
  } finally {
    replyLoading.value = false
  }
}

// 815 Slide-over (Accepted quote booking)
const bookingOpen = ref(false)
const bookingLoading = ref(false)
const bookingError = ref<string | null>(null)
const bookingPayload = ref<BookingPreviewPayload | null>(null)
const bookingCaseHref = ref<string | null>(null)

async function openBookingDrawer(caseId: string, href: string) {
  bookingOpen.value = true
  bookingLoading.value = true
  bookingError.value = null
  bookingPayload.value = null
  bookingCaseHref.value = href

  try {
    const response = await fetch(`/anfragen/${caseId}/buchung-vorschau`, {
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
    })
    if (!response.ok) {
      bookingError.value = t('dashboard.drawerLoadError')
      return
    }
    bookingPayload.value = (await response.json()) as BookingPreviewPayload
  } catch {
    bookingError.value = t('dashboard.drawerLoadError')
  } finally {
    bookingLoading.value = false
  }
}

function handleBookingOpenChange(isOpen: boolean) {
  bookingOpen.value = isOpen
  if (!isOpen) {
    router.reload()
  }
}

function complete(task: App.Crm.Data.TaskRowData) {
  completeTask(task, { done: t('common.done'), undo: t('common.undo') })
}
</script>

<template>
  <AdminLayout active="uebersicht">
    <Page data-tokens wide>
      <div class="flex min-w-0 flex-1 flex-col px-8 py-6 max-[640px]:px-4 max-[640px]:py-4">
        <header class="flex flex-wrap items-start justify-between gap-4">
          <div class="min-w-0 flex-1">
            <p class="m-0 text-small text-ink-2">{{ dateHeading }}</p>
            <h1 class="mt-1 mb-0 text-title font-semibold text-foreground max-[640px]:hidden">
              {{ desktopHeadline }}
            </h1>
            <h1 class="mt-1 mb-0 hidden text-title font-semibold text-foreground max-[640px]:block">
              {{ mobileHeadline }}
            </h1>
          </div>

          <DropdownMenu v-if="CREATE.length">
            <DropdownMenuTrigger as-child>
              <Button type="button" variant="default" class="shrink-0">
                <svg class="size-4 fill-none stroke-current stroke-2 [stroke-linecap:round]" viewBox="0 0 24 24" aria-hidden="true">
                  <path d="M12 5v14M5 12h14" />
                </svg>
                {{ $t('dashboard.create') }}
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
              <DropdownMenuItem v-for="action in CREATE" :key="action.href" as-child>
                <Link :href="action.href">{{ $t(action.label) }}</Link>
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
        </header>

        <section
          v-if="kpis"
          data-slot="kpi-strip"
          :aria-label="$t('dashboard.figures')"
          class="mt-4 mb-6 grid grid-cols-4 rounded-[var(--r-lg)] border border-border bg-background max-[768px]:grid-cols-2"
        >
          <Link href="/rechnungen?filter=open" class="block px-6 py-4 text-foreground no-underline hover:bg-sunk max-[640px]:px-4 max-[640px]:py-3">
            <span class="block text-small text-ink-2">{{ $t('dashboard.kpiOpen') }}</span>
            <span class="mt-1 block text-title font-semibold tabular-nums">{{ formatEurosRounded(kpis.open) }}</span>
          </Link>
          <Link
            href="/rechnungen?filter=open"
            class="block border-l border-border px-6 py-4 text-foreground no-underline hover:bg-sunk max-[640px]:px-4 max-[640px]:py-3"
          >
            <span class="block text-small text-ink-2">{{ $t('dashboard.kpiOverdue') }}</span>
            <span
              class="mt-1 block text-title font-semibold tabular-nums"
              :class="kpis.overdue > 0 ? 'text-destructive' : 'text-foreground'"
            >
              {{ formatEurosRounded(kpis.overdue) }}
            </span>
          </Link>
          <Link
            href="/angebote"
            class="block border-l border-border px-6 py-4 text-foreground no-underline hover:bg-sunk max-[768px]:border-t max-[768px]:border-l-0 max-[640px]:px-4 max-[640px]:py-3"
          >
            <span class="block text-small text-ink-2">{{ $t('dashboard.kpiPendingQuotes') }}</span>
            <span class="mt-1 block text-title font-semibold tabular-nums">{{ formatEurosRounded(kpis.pendingQuotes) }}</span>
          </Link>
          <Link
            href="/rechnungen?filter=paid"
            class="block border-l border-border px-6 py-4 text-foreground no-underline hover:bg-sunk max-[768px]:border-t max-[640px]:px-4 max-[640px]:py-3"
          >
            <span class="block text-small text-ink-2">{{ $t('dashboard.kpiReceivedIn', { month: kpis.receivedMonth }) }}</span>
            <span class="mt-1 block text-title font-semibold tabular-nums">{{ formatEurosRounded(kpis.receivedThisMonth) }}</span>
            <span v-if="(kpis.creditedThisMonth ?? 0) > 0" class="mt-1 block text-small text-ink-2 tabular-nums">
              {{ $t('dashboard.kpiCreditedSub', { amount: formatEurosRounded(kpis.creditedThisMonth!) }) }}
            </span>
          </Link>
        </section>

        <div class="grid grid-cols-1 items-start gap-8 lg:grid-cols-[280px_minmax(0,1fr)] 2xl:grid-cols-[336px_minmax(0,1fr)_240px]" :class="!kpis && 'mt-6'">
          <!-- Left column: Dein Tag -->
          <section :aria-label="$t('dashboard.yourDay')" class="min-w-0">
            <h2 class="mt-0 mb-4 text-body font-semibold text-foreground">{{ $t('dashboard.yourDay') }}</h2>

            <div v-if="primaryShoot" data-slot="day-card" class="rounded-[var(--r-lg)] bg-accent-bg p-6">
              <p class="m-0 text-title font-semibold tabular-nums text-foreground">
                {{ primaryShoot.time ?? $t('dashboard.allDay') }}
              </p>
              <h3 class="mt-2 mb-1 text-body font-semibold text-foreground">
                <Link :href="primaryShoot.projectHref" class="text-foreground no-underline hover:underline">
                  {{ primaryShoot.title }}
                </Link>
              </h3>
              <p v-if="primaryShoot.venue" class="m-0 text-small text-ink-2">{{ primaryShoot.venue }}</p>

              <ul
                v-if="primaryShoot.people || primaryShoot.importantNote || primaryShoot.paymentSummary"
                class="my-4 list-none border-t border-border p-0"
              >
                <li v-if="primaryShoot.people" class="flex justify-between gap-4 border-b border-border py-2 text-small">
                  <span class="text-ink-2">{{ $t('dashboard.people') }}</span>
                  <span class="text-right font-semibold text-foreground">{{ primaryShoot.people }}</span>
                </li>
                <li v-if="primaryShoot.importantNote" class="flex justify-between gap-4 border-b border-border py-2 text-small">
                  <span class="text-ink-2">{{ $t('dashboard.important') }}</span>
                  <span class="text-right font-semibold text-foreground">{{ primaryShoot.importantNote }}</span>
                </li>
                <li v-if="primaryShoot.paymentSummary" class="flex justify-between gap-4 border-b border-border py-2 text-small">
                  <span class="text-ink-2">{{ $t('dashboard.paid') }}</span>
                  <span class="text-right font-semibold tabular-nums text-foreground">
                    {{ formatPaymentSummary(primaryShoot.paymentSummary) }}
                  </span>
                </li>
              </ul>

              <div class="mt-4 flex flex-wrap gap-2">
                <Button
                  v-if="primaryShoot.mapsUrl"
                  as="a"
                  variant="default"
                  :href="primaryShoot.mapsUrl"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="max-[640px]:min-h-11 max-[640px]:flex-1"
                >
                  {{ $t('dashboard.route') }}
                </Button>
                <Button
                  v-if="primaryShoot.phone"
                  as="a"
                  variant="outline"
                  :href="`tel:${primaryShoot.phone.replace(/\s+/g, '')}`"
                  class="max-[640px]:min-h-11 max-[640px]:flex-1"
                >
                  {{ $t('dashboard.call') }}
                </Button>
                <Button
                  :as="Link"
                  variant="outline"
                  :href="primaryShoot.shotListHref"
                  class="max-[640px]:min-h-11 max-[640px]:flex-1"
                >
                  {{ $t('dashboard.shotList') }}
                </Button>
              </div>
            </div>

            <div v-else data-slot="day-card" class="rounded-[var(--r-lg)] bg-accent-bg p-6">
              <h3 class="m-0 text-title font-semibold text-foreground">{{ $t('dashboard.noShootToday') }}</h3>

              <ul v-if="day.nextShoot" class="my-4 list-none border-t border-border p-0">
                <li class="flex justify-between gap-4 border-b border-border py-2 text-small">
                  <span class="text-ink-2">{{ $t('dashboard.nextAppointment') }}</span>
                  <span class="text-right font-semibold tabular-nums text-foreground">
                    {{ formatNextShootDate(day.nextShoot) }}
                  </span>
                </li>
                <li class="flex justify-end border-b border-border py-2 text-small">
                  <Link :href="day.nextShoot.href" class="text-right font-semibold text-foreground no-underline hover:underline">
                    {{ day.nextShoot.title }}
                  </Link>
                </li>
              </ul>

              <div class="mt-4 flex flex-wrap gap-2">
                <Button :as="Link" variant="outline" href="/kalender" class="max-[640px]:min-h-11">
                  {{ $t('dashboard.openCalendar') }}
                </Button>
              </div>
            </div>

            <ul v-if="extraShoots.length" class="mt-2 mb-0 list-none p-0">
              <li
                v-for="shoot in extraShoots"
                :key="shoot.id"
                class="flex items-center justify-between gap-4 border-b border-border py-4"
              >
                <div class="min-w-0 flex-1">
                  <div class="text-small font-semibold tabular-nums text-ink-2">{{ shoot.time ?? $t('dashboard.allDay') }}</div>
                  <Link :href="shoot.projectHref" class="block truncate text-body font-semibold text-foreground no-underline hover:underline">
                    {{ shoot.title }}
                  </Link>
                  <div v-if="shoot.venue" class="truncate text-small text-ink-2">{{ shoot.venue }}</div>
                </div>
                <Button :as="Link" variant="outline" :href="shoot.shotListHref" class="shrink-0">
                  {{ $t('dashboard.openItem') }}
                </Button>
              </li>
            </ul>

            <ul v-if="day.laterWork.length" class="mt-2 mb-0 list-none p-0">
              <li
                v-for="work in day.laterWork"
                :key="work.key"
                class="flex items-center justify-between gap-4 border-b border-border py-4"
              >
                <div class="min-w-0 flex-1">
                  <Link :href="work.href" class="block truncate text-body font-semibold text-foreground no-underline hover:underline">
                    {{ work.title }}
                  </Link>
                  <span v-if="work.subtitle" class="block truncate text-small text-ink-2">{{ work.subtitle }}</span>
                </div>
                <Button :as="Link" variant="outline" :href="work.href" class="shrink-0">
                  {{ work.actionLabel }}
                </Button>
              </li>
            </ul>
          </section>

          <!-- Center column: Heute erledigen / Pipeline leer -->
          <section class="min-w-0 lg:row-span-2 2xl:row-span-1" :aria-label="todoItems.length ? $t('dashboard.todayTodo') : $t('dashboard.pipelineEmptyTitle')">
            <template v-if="primaryTodo">
              <h2 class="mt-0 mb-4 text-body font-semibold text-foreground">{{ $t('dashboard.todayTodo') }}</h2>

              <div data-slot="todo-primary" class="mb-2 rounded-[var(--r-lg)] border-2 border-foreground p-6">
                <template v-if="primaryTodo.kind === 'overdue_invoice'">
                  <p class="m-0 text-small font-semibold text-destructive">
                    {{ $t('dashboard.overdueBanner', primaryTodo.overdueDays) }}
                  </p>
                  <h3 class="mt-1 mb-2 text-title font-semibold text-foreground">{{ primaryTodo.title }}</h3>
                  <p class="m-0 text-small text-ink-2">{{ primaryTodo.detail }}</p>
                  <div class="mt-4 flex flex-wrap gap-2">
                    <Button
                      v-if="primaryTodo.reminderState === 'unsent'"
                      :as="Link"
                      variant="default"
                      :href="`/rechnungen/${primaryTodo.invoice.id}/versenden`"
                      class="max-[640px]:min-h-11 max-[640px]:w-full"
                    >
                      {{ $t('invoicesOverview.send') }}
                    </Button>
                    <Button
                      v-else
                      type="button"
                      variant="default"
                      class="max-[640px]:min-h-11 max-[640px]:w-full"
                      @click="openReminder(primaryTodo.invoice)"
                    >
                      {{ $t('dashboard.viewReminder') }}
                    </Button>
                    <Button
                      v-if="primaryTodo.hasCallTask || callTaskCreatedHref[primaryTodo.invoice.id]"
                      :as="Link"
                      variant="outline"
                      :href="callTaskCreatedHref[primaryTodo.invoice.id] ?? primaryTodo.callTaskHref ?? '/aufgaben'"
                      class="max-[640px]:min-h-11 max-[640px]:w-full"
                    >
                      {{ $t('dashboard.callTaskOpen') }}
                    </Button>
                    <Button
                      v-else-if="primaryTodo.canCallTask"
                      type="button"
                      variant="outline"
                      :disabled="Boolean(callTaskInFlight[primaryTodo.invoice.id])"
                      class="max-[640px]:min-h-11 max-[640px]:w-full"
                      @click="createCallTask(primaryTodo.invoice.id)"
                    >
                      {{ $t('dashboard.clarifyByPhone') }}
                    </Button>
                  </div>
                </template>

                <template v-else-if="primaryTodo.kind === 'inquiry'">
                  <h3 class="mt-0 mb-2 text-title font-semibold text-foreground">{{ primaryTodo.title }}</h3>
                  <p v-if="primaryTodo.detail" class="m-0 text-small text-ink-2">{{ primaryTodo.detail }}</p>
                  <div class="mt-4 flex flex-wrap gap-2">
                    <Button
                      v-if="primaryTodo.canReply"
                      type="button"
                      variant="default"
                      class="max-[640px]:min-h-11 max-[640px]:w-full"
                      @click="openReplyDrawer(primaryTodo.caseId, primaryTodo.href)"
                    >
                      {{ $t('dashboard.reply') }}
                    </Button>
                    <Button v-else :as="Link" variant="outline" :href="primaryTodo.href">
                      {{ $t('dashboard.viewItem') }}
                    </Button>
                  </div>
                </template>

                <template v-else-if="primaryTodo.kind === 'accepted_quote'">
                  <h3 class="mt-0 mb-2 text-title font-semibold text-foreground">{{ primaryTodo.title }}</h3>
                  <p v-if="primaryTodo.detail" class="m-0 text-small text-ink-2">{{ primaryTodo.detail }}</p>
                  <div class="mt-4 flex flex-wrap gap-2">
                    <Button
                      v-if="primaryTodo.canBook"
                      type="button"
                      variant="default"
                      class="max-[640px]:min-h-11 max-[640px]:w-full"
                      @click="openBookingDrawer(primaryTodo.caseId, primaryTodo.href)"
                    >
                      {{ $t('dashboard.book') }}
                    </Button>
                    <Button v-else :as="Link" variant="outline" :href="primaryTodo.href">
                      {{ $t('dashboard.openItem') }}
                    </Button>
                  </div>
                </template>

                <template v-else-if="primaryTodo.kind === 'expiring_quote'">
                  <h3 class="mt-0 mb-2 text-title font-semibold text-foreground">{{ primaryTodo.title }}</h3>
                  <p v-if="primaryTodo.detail" class="m-0 text-small text-ink-2">{{ primaryTodo.detail }}</p>
                  <div class="mt-4 flex flex-wrap gap-2">
                    <Button :as="Link" variant="default" :href="primaryTodo.href" class="max-[640px]:min-h-11 max-[640px]:w-full">
                      {{ primaryTodo.canFollowUp ? $t('dashboard.followUp') : $t('dashboard.viewItem') }}
                    </Button>
                  </div>
                </template>

                <template v-else>
                  <div class="flex items-start gap-4">
                    <Checkbox
                      v-if="primaryTodo.canComplete"
                      :model-value="false"
                      class="mt-1"
                      :aria-label="$t('dashboard.markTaskDone', { title: primaryTodo.title })"
                      @update:model-value="complete(primaryTodo.task)"
                    />
                    <div class="min-w-0 flex-1">
                      <h3 class="mt-0 mb-1 text-title font-semibold text-foreground">{{ primaryTodo.title }}</h3>
                      <p v-if="primaryTodo.detail" class="m-0 text-small text-ink-2">{{ primaryTodo.detail }}</p>
                    </div>
                  </div>
                  <div class="mt-4 flex flex-wrap gap-2">
                    <Button :as="Link" variant="default" :href="primaryTodo.href" class="max-[640px]:min-h-11 max-[640px]:w-full">
                      {{ $t('dashboard.openItem') }}
                    </Button>
                  </div>
                </template>
              </div>

              <div
                v-for="item in secondaryTodos"
                :key="item.key"
                data-slot="todo-row"
                class="flex items-center justify-between gap-4 border-b border-border py-4"
              >
                <div class="flex min-w-0 flex-1 items-center gap-4">
                  <Checkbox
                    v-if="item.kind === 'task' && item.canComplete"
                    :model-value="false"
                    :aria-label="$t('dashboard.markTaskDone', { title: item.title })"
                    @update:model-value="complete(item.task)"
                  />
                  <div class="min-w-0 flex-1">
                    <div class="truncate text-body font-semibold text-foreground">{{ item.title }}</div>
                    <div v-if="item.detail" class="truncate text-small text-ink-2">{{ item.detail }}</div>
                  </div>
                </div>

                <div class="flex shrink-0 items-center gap-2">
                  <template v-if="item.kind === 'overdue_invoice'">
                    <Button
                      v-if="item.reminderState === 'unsent'"
                      :as="Link"
                      variant="outline"
                      :href="`/rechnungen/${item.invoice.id}/versenden`"
                    >
                      {{ $t('invoicesOverview.send') }}
                    </Button>
                    <Button v-else type="button" variant="outline" @click="openReminder(item.invoice)">
                      {{ $t('dashboard.viewReminder') }}
                    </Button>
                  </template>
                  <template v-else-if="item.kind === 'inquiry'">
                    <Button v-if="item.canReply" type="button" variant="outline" @click="openReplyDrawer(item.caseId, item.href)">
                      {{ $t('dashboard.reply') }}
                    </Button>
                    <Button v-else :as="Link" variant="outline" :href="item.href">
                      {{ $t('dashboard.viewItem') }}
                    </Button>
                  </template>
                  <template v-else-if="item.kind === 'accepted_quote'">
                    <Button v-if="item.canBook" type="button" variant="outline" @click="openBookingDrawer(item.caseId, item.href)">
                      {{ $t('dashboard.book') }}
                    </Button>
                    <Button v-else :as="Link" variant="outline" :href="item.href">
                      {{ $t('dashboard.openItem') }}
                    </Button>
                  </template>
                  <template v-else-if="item.kind === 'expiring_quote'">
                    <Button :as="Link" variant="outline" :href="item.href">
                      {{ item.canFollowUp ? $t('dashboard.followUp') : $t('dashboard.viewItem') }}
                    </Button>
                  </template>
                  <template v-else>
                    <Button :as="Link" variant="outline" :href="item.href">
                      {{ $t('dashboard.openItem') }}
                    </Button>
                  </template>
                </div>
              </div>
            </template>

            <template v-if="emptyPipeline">
              <h2 class="mb-4 text-body font-semibold text-foreground" :class="primaryTodo ? 'mt-8' : 'mt-0'">
                {{ $t('dashboard.pipelineEmptyTitle') }}
              </h2>

              <div data-slot="pipeline-empty-card" class="mb-2 rounded-[var(--r-lg)] border-2 border-foreground p-6">
                <h3 class="m-0 text-title font-semibold text-foreground">
                  {{
                    emptyPipeline.daysSinceLastInquiry === null
                      ? $t('dashboard.noInquiryYet')
                      : $t('dashboard.lastInquiryDays', emptyPipeline.daysSinceLastInquiry)
                  }}
                </h3>
              </div>

              <div
                v-if="emptyPipeline.dormantContacts && emptyPipeline.dormantContacts.count > 0"
                class="flex items-center justify-between gap-4 border-b border-border py-4"
              >
                <div class="min-w-0 flex-1">
                  <div class="text-body font-semibold text-foreground">
                    {{
                      emptyPipeline.dormantContacts.yearLabel
                        ? $t('dashboard.dormantClientsYear', { year: emptyPipeline.dormantContacts.yearLabel, count: emptyPipeline.dormantContacts.count }, emptyPipeline.dormantContacts.count)
                        : $t('dashboard.dormantClients', emptyPipeline.dormantContacts.count)
                    }}
                  </div>
                  <div class="text-small text-ink-2">{{ $t('dashboard.noContactOneYear') }}</div>
                </div>
                <Button :as="Link" variant="outline" :href="emptyPipeline.dormantContacts.href" class="shrink-0">
                  {{ $t('dashboard.viewItem') }}
                </Button>
              </div>

              <template v-if="emptyPipeline.freeSaturdays.length">
                <h2 class="mt-8 mb-2 text-body font-semibold text-foreground">{{ $t('dashboard.nextFreeSaturdays') }}</h2>
                <div
                  v-for="sat in emptyPipeline.freeSaturdays"
                  :key="sat.date"
                  class="flex items-center justify-between gap-4 border-b border-border py-4"
                >
                  <span class="text-body font-semibold tabular-nums text-foreground">{{ dayMonth(`${sat.date}T12:00:00`) }}</span>
                  <Button v-if="sat.href" :as="Link" variant="outline" :href="sat.href" class="shrink-0">
                    {{ $t('dashboard.scheduleDate') }}
                  </Button>
                </div>
              </template>
            </template>
          </section>

          <!-- Right column: Neu seit gestern & Diese Woche -->
          <div class="flex min-w-0 flex-col gap-8 lg:col-start-1 2xl:col-start-3 2xl:row-start-1">
            <section :aria-label="$t('dashboard.sinceYesterday')">
              <h2 class="mt-0 mb-4 text-body font-semibold text-foreground">{{ $t('dashboard.sinceYesterday') }}</h2>
              <ul v-if="sinceYesterday.length" class="m-0 list-none p-0">
                <li
                  v-for="item in sinceYesterday"
                  :key="item.key"
                  class="border-b border-border py-2"
                >
                  <Link :href="item.href" class="block text-foreground no-underline hover:underline">
                    <span class="block text-body font-semibold">{{ item.title }}</span>
                    <span class="block text-small text-ink-2">{{ item.subtitle }}</span>
                  </Link>
                </li>
              </ul>
              <p v-else class="m-0 text-small text-ink-2">{{ $t('dashboard.nothingNew') }}</p>
            </section>

            <section :aria-label="$t('dashboard.thisWeek')">
              <h2 class="mt-0 mb-4 text-body font-semibold text-foreground">{{ $t('dashboard.thisWeek') }}</h2>
              <ul v-if="thisWeek.length" class="m-0 list-none p-0">
                <li
                  v-for="group in thisWeek"
                  :key="group.date"
                  class="border-b border-border py-2"
                >
                  <div class="text-body font-semibold tabular-nums text-foreground">{{ formatWeekDate(group.date) }}</div>
                  <div v-for="entry in group.items" :key="entry.key" class="mt-1">
                    <Link :href="entry.href" class="block text-small text-ink-2 no-underline hover:text-foreground hover:underline">
                      <span v-if="entry.time" class="mr-2 tabular-nums">{{ entry.time }}</span>{{ entry.title }}
                    </Link>
                  </div>
                </li>
              </ul>
              <p v-else class="m-0 text-small text-ink-2">{{ $t('dashboard.thisWeekEmpty') }}</p>
            </section>
          </div>
        </div>
      </div>
    </Page>

    <!-- 816: Invoice reminder Slide-over + payment recording dialog -->
    <InvoiceReminderDrawer
      v-if="activeReminderInvoice"
      v-model:open="reminderOpen"
      :invoice="activeReminderInvoice"
      @switch-to-payment="switchToPayment"
      @updated="router.reload()"
    />
    <InstallmentPaidDialog
      v-if="activePaymentInvoice && activePaymentInvoice.openInstallments.length"
      v-model:open="paymentOpen"
      bare
      :invoice-id="activePaymentInvoice.id"
      :installment-id="activePaymentInvoice.openInstallments[0].id"
      :subject="activePaymentInvoice.number"
      :recipient="activePaymentInvoice.mailRecipientName ?? activePaymentInvoice.contact"
      :recipient-email="activePaymentInvoice.mailRecipientEmail"
      :mail-blocker="activePaymentInvoice.mailBlocker"
      :imported="activePaymentInvoice.imported"
      :remaining="activePaymentInvoice.openAmount"
    />

    <!-- 814: Inquiry reply Slide-over -->
    <SlideOver v-model:open="replyOpen">
      <SlideOverContent width="lg">
        <SlideOverHeader>
          <SlideOverTitle>{{ replyPayload?.lead.name ?? $t('dashboard.replyDrawerTitle') }}</SlideOverTitle>
          <Link v-if="replyCaseHref" :href="replyCaseHref" class="text-small text-ring no-underline hover:underline">
            {{ $t('dashboard.openFullRecord') }}
          </Link>
        </SlideOverHeader>
        <SlideOverBody>
          <p v-if="replyError" role="alert" class="m-0 text-small text-destructive">{{ replyError }}</p>
          <InquiryReplyWorkspace
            v-else-if="replyPayload && !replyLoading"
            :lead="replyPayload.lead"
            :primary-date="replyPayload.primaryDate"
            :primary-venue="replyPayload.primaryVenue"
            :primary-contact="replyPayload.primaryContact"
            :conflicts="replyPayload.conflicts"
            :week="replyPayload.week"
            :mail-templates="replyPayload.mailTemplates"
            :reply-token="replyPayload.replyToken"
            :partial-reply="replyPayload.partialReply"
            :reply-blocker="replyPayload.replyBlocker"
            :latest-message-id="replyPayload.latestMessageId"
            :can-manage-messages="replyPayload.canManageMessages"
            :can-manage-quotes="replyPayload.canManageQuotes"
            :can-manage-shoots="replyPayload.canManageShoots"
            @edit-inquiry="editReplyInquiry"
          />
        </SlideOverBody>
      </SlideOverContent>
    </SlideOver>

    <!-- 815: Accepted quote booking Slide-over -->
    <SlideOver :open="bookingOpen" @update:open="handleBookingOpenChange">
      <SlideOverContent width="lg">
        <SlideOverHeader>
          <SlideOverTitle>{{ bookingPayload?.leadName ?? $t('dashboard.bookDrawerTitle') }}</SlideOverTitle>
          <Link v-if="bookingCaseHref" :href="bookingCaseHref" class="text-small text-ring no-underline hover:underline">
            {{ $t('dashboard.openFullRecord') }}
          </Link>
        </SlideOverHeader>
        <SlideOverBody>
          <p v-if="bookingError" role="alert" class="m-0 text-small text-destructive">{{ bookingError }}</p>
          <BookingWorkspace
            v-else-if="bookingPayload && !bookingLoading"
            :lead-id="bookingPayload.leadId"
            :lead-name="bookingPayload.leadName"
            :can-book="bookingPayload.canBook"
            :can-manage-settings="bookingPayload.canManageSettings"
            :booking="bookingPayload.booking"
          />
        </SlideOverBody>
      </SlideOverContent>
    </SlideOver>
  </AdminLayout>
</template>
