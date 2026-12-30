<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import { EllipsisVertical } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import Page from '@/ui/page/Page.vue'
import PageHead from '@/ui/page/PageHead.vue'
import Empty from '@/ui/page/Empty.vue'
import { Table, TableCell, TableHead, TableRow } from '@/ui/table'
import { Input } from '@/ui/input'
import { Button } from '@/ui/button'
import { Popover, PopoverContent, PopoverTrigger } from '@/ui/popover'
import DocumentViews from '@/admin/components/DocumentViews.vue'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import InstallmentPaidDialog from '@/admin/components/payments/InstallmentPaidDialog.vue'
import InvoiceReminderDrawer from '@/admin/components/payments/InvoiceReminderDrawer.vue'
import InstallmentStornoDialog from '@/admin/components/payments/InstallmentStornoDialog.vue'
import CreditNoteImportDialog from '@/admin/components/payments/CreditNoteImportDialog.vue'
import ImportDeleteDialog from '@/admin/components/document/ImportDeleteDialog.vue'
import { deleteWithUndo, isHidden } from '@/admin/lib/deferredDelete'
import { formatEuros, formatEurosRounded } from '@/lib/money'
import { dayMonth, daysUntil, dayWithWeekday, monthDate } from '@/admin/lib/dates'
import Chip from '@/ui/page/Chip.vue'
import { invoiceStatusDetail } from '@/admin/lib/invoiceStatus'
import { pickInvoiceFile } from '@/admin/lib/invoiceFile'

type Draft = { id: string; recipient: string | null; projectName: string | null; updatedOn: string; dueOn: string | null; amount: number }
type CreditNoteDraft = { invoiceId: string; updatedOn: string; amount: number }
type Invoice = App.Payments.Data.InvoiceRowData
type CreditNote = Invoice['creditNotes'][number]

const props = defineProps<{
  invoices: Invoice[]
  drafts: Draft[]
  creditNoteDrafts: CreditNoteDraft[]
  exportYears: number[]
}>()

const { t } = useI18n()
const remove = (url: string) => deleteWithUndo(url, { deleted: t('common.deleted'), undo: t('common.undo'), failed: t('common.deleteFailed') })

const query = ref('')

const OPEN = ['open', 'partial', 'overdue']
const matches = (value: string, status: string) => value === 'all' || (value === 'open' ? OPEN.includes(status) : status === value)
const FILTERS = ['open', 'drafts', 'paid', 'cancelled', 'credits', 'all'] as const

const page = usePage()
const exportError = computed(() => (page.props.errors as Record<string, string> | undefined)?.export ?? null)
const openRows = computed(() => props.invoices.filter((invoice) => OPEN.includes(invoice.status)))
const lateRows = computed(() => props.invoices.filter((invoice) => invoice.status === 'overdue'))
const paidRows = computed(() => props.invoices.filter((invoice) => invoice.status === 'paid'))
const cancelledRows = computed(() => props.invoices.filter((invoice) => invoice.status === 'cancelled'))
const creditRows = computed(() => props.invoices.filter((invoice) => invoice.creditNotes.length > 0 || creditDraft(invoice) !== undefined))

const requested = new URLSearchParams(page.url.split('?')[1]).get('filter') ?? ''
const defaultFilter = openRows.value.length > 0 ? 'open' : 'all'
const filter = ref<string>((FILTERS as readonly string[]).includes(requested) ? requested : defaultFilter)

const openTotalCents = computed(() => openRows.value.reduce((sum, row) => sum + row.openAmount, 0))
const overdueTotalCents = computed(() => lateRows.value.reduce((sum, row) => sum + row.overdueAmount, 0))

const headline = computed(() => {
  if (overdueTotalCents.value > 0) {
    return t('invoicesOverview.overdueHeadline', { amount: formatEurosRounded(overdueTotalCents.value) })
  }
  if (openRows.value.length > 0) {
    return t('invoicesOverview.openHeadline', { amount: formatEurosRounded(openTotalCents.value) })
  }
  return t('invoicesOverview.title')
})

const subline = computed(() => {
  if (overdueTotalCents.value > 0) {
    return t('invoicesOverview.openSubline', { amount: formatEurosRounded(openTotalCents.value), count: openRows.value.length }, openRows.value.length)
  }
  if (openRows.value.length > 0) {
    return t('invoicesOverview.kpiCount', openRows.value.length)
  }
  return null
})

const tabs = computed(() => [
  { value: 'open', label: t('invoicesOverview.open'), count: openRows.value.length },
  { value: 'drafts', label: t('invoicesOverview.drafts'), count: props.drafts.filter((draft) => !isHidden(`/rechnungen/entwuerfe/${draft.id}`)).length },
  { value: 'paid', label: t('invoicesOverview.paid'), count: paidRows.value.length },
  { value: 'cancelled', label: t('invoicesOverview.cancelled'), count: cancelledRows.value.length },
  { value: 'credits', label: t('invoicesOverview.credits'), count: creditRows.value.length },
  { value: 'all', label: t('invoicesOverview.all'), count: props.invoices.length },
])

const dialog = ref<string | null>(null)
const bind = (kind: string, id: string) => ({
  open: dialog.value === `${kind}:${id}`,
  'onUpdate:open': (open: boolean) => (dialog.value = open ? `${kind}:${id}` : null),
})

const unpaid = (invoice: Invoice) => invoice.status !== 'cancelled' && invoice.openInstallments.length > 0
const creditable = (invoice: Invoice) => invoice.status !== 'cancelled' && (invoice.refundable ?? Math.max(0, invoice.paidAmount - invoice.credited)) > 0
const cancellable = (invoice: Invoice) => invoice.status !== 'cancelled' && invoice.status !== 'paid' && invoice.paidAmount === 0 && !invoice.hasUndatedTick && !invoice.hasPaidInstallment
const remindable = (invoice: Invoice) => unpaid(invoice) && !invoice.imported && Boolean(invoice.sentOn) && !invoice.hasPendingStripePayment

const importable = (invoice: Invoice) => invoice.imported && invoice.status !== 'cancelled' && invoice.amount > invoice.credited
const noteUrl = (invoice: Invoice, note: CreditNote) => `/rechnungen/${invoice.id}/gutschrift/${note.id}`
const deleting = ref<InstanceType<typeof ImportDeleteDialog>['$props']['modelValue']>(null)
const removeImport = (invoice: Invoice) => {
  deleting.value = { url: `/rechnungen/${invoice.id}/hochgeladen`, kind: 'invoice', number: invoice.number, hasFile: invoice.hasDocument, hasNotes: invoice.creditNotes.length > 0 }
}
const removeNote = (invoice: Invoice, note: CreditNote) => {
  deleting.value = { url: `${noteUrl(invoice, note)}/hochgeladen`, kind: 'creditNote', number: note.number, hasFile: note.hasDocument }
}
const importing = ref<{ invoice: Invoice; note?: CreditNote } | null>(null)
const importOpen = ref(false)
const importCreditNote = (invoice: Invoice, note?: CreditNote) => {
  importing.value = { invoice, note }
  importOpen.value = true
}

const quick = (invoice: Invoice): 'remind' | 'send' | 'paid' | 'credit' | null => {
  if (unpaid(invoice)) {
    if (!invoice.sentOn && !invoice.imported) {
      return 'send'
    }
    if (invoice.status === 'overdue' && remindable(invoice) && !invoice.firstReminderSentAt && !invoice.legacyReminded) {
      return 'remind'
    }
    if (!invoice.hasPendingStripePayment) {
      return 'paid'
    }
    return null
  }
  return creditable(invoice) ? 'credit' : null
}

const hasMenu = (invoice: Invoice) => unpaid(invoice) || cancellable(invoice) || creditable(invoice) || invoice.hasDocument || invoice.imported

function dueLabel(invoice: Invoice): { text: string; late: boolean } | null {
  if (invoice.status === 'overdue' && invoice.overdueDays !== null) {
    return { text: t('invoicesOverview.dueSince', invoice.overdueDays), late: true }
  }
  if (OPEN.includes(invoice.status) && invoice.dueOn) {
    const left = daysUntil(invoice.dueOn)
    if (!Number.isNaN(left)) {
      if (left < 0) return { text: t('invoicesOverview.dueSince', -left), late: true }
      if (left === 0) return { text: t('invoicesOverview.dueToday'), late: false }
      return { text: t('invoicesOverview.dueIn', left), late: false }
    }
  }
  if (invoice.status === 'paid' && invoice.settledOn) {
    return { text: dayMonth(invoice.settledOn, true), late: false }
  }
  if (invoice.status === 'cancelled' && invoice.cancelledOn) {
    return { text: dayMonth(invoice.cancelledOn, true), late: false }
  }
  return invoice.dueOn ? { text: dayMonth(invoice.dueOn, true), late: false } : null
}

function standInfo(invoice: Invoice): { chip?: { text: string; tone: 'danger' | 'warn' | 'neutral' | 'success' }; text?: string; sub?: string } {
  if (invoice.status === 'paid' || invoice.status === 'cancelled') {
    return {
      chip: { text: invoice.statusLabel, tone: invoice.status === 'paid' ? 'success' : 'neutral' },
      sub: invoiceStatusDetail(invoice, t) ?? undefined,
    }
  }

  if (invoice.hasPendingStripePayment) {
    return { chip: { text: t('invoicesOverview.standPendingStripe'), tone: 'warn' } }
  }

  if (invoice.reminderEscalatedAt) {
    return {
      chip: { text: t('invoicesOverview.standEscalated'), tone: 'danger' },
      sub: invoice.secondReminderSentAt ? t('invoicesOverview.standSecondReminded', { date: dayMonth(invoice.secondReminderSentAt) }) : undefined,
    }
  }

  if (invoice.secondReminderSentAt) {
    return {
      text: t('invoicesOverview.standSecondReminded', { date: dayMonth(invoice.secondReminderSentAt) }),
      sub: invoice.reminderPausedAt
        ? t('invoicesOverview.standPaused')
        : invoice.escalateOn
          ? t('invoiceReminder.stepCallDate', { date: dayMonth(invoice.escalateOn) })
          : undefined,
    }
  }

  if (invoice.firstReminderSentAt) {
    return {
      text: t('invoicesOverview.standReminded', { date: dayMonth(invoice.firstReminderSentAt) }),
      sub: invoice.reminderPausedAt
        ? t('invoicesOverview.standPaused')
        : invoice.secondReminderDraftPending
          ? t('invoicesOverview.standSecondDraft')
          : invoice.nextReminderOn
            ? t('invoicesOverview.standNextReminder', { date: dayMonth(invoice.nextReminderOn) })
            : undefined,
    }
  }

  if (invoice.legacyReminded && invoice.lastRemindedAt) {
    return {
      text: t('invoicesOverview.standReminded', { date: dayMonth(invoice.lastRemindedAt) }),
    }
  }

  if (!invoice.sentOn && !invoice.imported) {
    return { chip: { text: t('invoicesOverview.standUnsent'), tone: 'warn' } }
  }

  if (invoice.viewedOn) {
    return {
      text: t('invoicesOverview.standViewedUnreminded', { date: dayMonth(invoice.viewedOn) }),
      sub: invoice.status === 'partial' ? invoiceStatusDetail(invoice, t) ?? undefined : undefined,
    }
  }

  if (invoice.sentOn) {
    return {
      text: t('invoicesOverview.standSentUnopened', { date: dayMonth(invoice.sentOn) }),
      sub: invoice.status === 'partial' ? invoiceStatusDetail(invoice, t) ?? undefined : undefined,
    }
  }

  return {
    chip: { text: invoice.statusLabel, tone: invoice.status === 'overdue' ? 'danger' : 'neutral' },
    sub: invoiceStatusDetail(invoice, t) ?? undefined,
  }
}

function togglePause(invoice: Invoice) {
  const targetId = invoice.automationInstallmentId ?? invoice.reminderInstallmentId
  if (!targetId) return
  const isPaused = invoice.automationInstallmentId ? invoice.automationPausedAt : invoice.reminderPausedAt
  router.patch(
    `/raten/${targetId}/erinnerung-automatik`,
    { paused: !isPaused },
    { preserveScroll: true },
  )
}

const needle = computed(() => query.value.trim().toLocaleLowerCase('de'))

const shownDrafts = computed(() =>
  ['all', 'drafts'].includes(filter.value)
    ? props.drafts.filter((draft) => !isHidden(`/rechnungen/entwuerfe/${draft.id}`) && (!needle.value || `${draft.projectName ?? ''} ${draft.recipient ?? ''}`.toLocaleLowerCase('de').includes(needle.value)))
    : [])

const creditDraft = (invoice: Invoice) =>
  isHidden(`/rechnungen/${invoice.id}/gutschrift/entwurf`) ? undefined : props.creditNoteDrafts.find((draft) => draft.invoiceId === invoice.id)

const shown = computed(() =>
  filter.value === 'drafts'
    ? []
    : props.invoices.filter((invoice) =>
      (filter.value === 'credits' ? invoice.creditNotes.length > 0 || creditDraft(invoice) !== undefined : matches(filter.value, invoice.status))
      && (!needle.value || `${invoice.number} ${invoice.projectName ?? ''} ${invoice.contact ?? ''} ${invoice.creditNotes.map((note) => note.number).join(' ')}`.toLocaleLowerCase('de').includes(needle.value))))
</script>

<template>
  <AdminLayout active="rechnungen">
    <Page data-tokens wide>
      <div class="min-w-0 flex-1">
        <PageHead :title="headline">
          <template v-if="subline" #title>
            <div class="min-w-0">
              <div class="text-heading font-semibold text-foreground">{{ headline }}</div>
              <p class="m-0 pt-1 text-small text-ink-2">{{ subline }}</p>
            </div>
          </template>
          <div class="ml-auto flex flex-wrap items-center gap-2">
            <DropdownMenu v-if="exportYears.length">
              <DropdownMenuTrigger as-child>
                <Button variant="outline" type="button">{{ $t('invoicesOverview.export') }}</Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end">
                <DropdownMenuItem v-for="year in exportYears" :key="year" as-child>
                  <a :href="`/einstellungen/rechnungen/export?jahr=${year}`">{{ $t('invoicesOverview.exportYear', { year }) }}</a>
                </DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
            <template v-if="invoices.length || drafts.length">
              <Button :as="Link" variant="outline" href="/rechnungen/hochladen">{{ $t('uploads.invoice') }}</Button>
              <Button :as="Link" variant="default" href="/rechnungen/neu">{{ $t('invoicesOverview.create') }}</Button>
            </template>
          </div>
        </PageHead>

        <p v-if="exportError" role="alert" class="mx-6 mt-4 rounded-md border border-destructive/30 bg-destructive/10 p-4 text-small text-destructive">
          {{ exportError }}
        </p>

        <template v-if="invoices.length || drafts.length">
          <div class="flex flex-wrap items-center justify-between gap-4 border-b border-border px-6 pt-4">
            <nav class="flex flex-wrap items-center gap-6" :aria-label="$t('invoicesOverview.status')">
              <button
                v-for="tab in tabs"
                :key="tab.value"
                type="button"
                class="cursor-pointer border-0 border-b-2 bg-transparent px-0 py-2 text-body transition-colors"
                :class="filter === tab.value ? 'border-foreground font-semibold text-foreground' : 'border-transparent text-ink-2 hover:text-foreground'"
                :aria-current="filter === tab.value ? 'page' : undefined"
                @click="filter = tab.value"
              >
                {{ tab.label }}
                <span class="ml-1 tabular-nums text-small" :class="filter === tab.value ? 'font-semibold text-foreground' : 'text-ink-2'">{{ tab.count }}</span>
              </button>
            </nav>
            <Input
              v-model="query"
              :aria-label="$t('invoicesOverview.searchPlaceholder')"
              class="mb-2 h-8 min-w-60 w-64 shrink-0"
              type="search"
              :placeholder="$t('invoicesOverview.searchPlaceholder')"
            />
          </div>

          <!-- Die leere Beschriftung hält die Spalten auf voller Breite, obwohl die Tabelle als Block selbst scrollt. -->
          <Table class="block overflow-x-auto [container-type:inline-size] after:table-caption after:w-[100cqw] max-[1600px]:[&_:is(td,th):not(:first-child)]:pl-2 max-[1600px]:[&_:is(td,th):not(:last-child)]:pr-2">
            <thead>
              <tr>
                <TableHead>{{ $t('invoicesOverview.customer') }}</TableHead>
                <TableHead>{{ $t('invoicesOverview.invoice') }}</TableHead>
                <TableHead class="max-[640px]:hidden">{{ $t('invoicesOverview.dueOn') }}</TableHead>
                <TableHead>{{ $t('invoicesOverview.stand') }}</TableHead>
                <TableHead align="right">{{ $t('invoicesOverview.amount') }}</TableHead>
                <TableHead align="right">{{ $t('invoicesOverview.action') }}</TableHead>
              </tr>
            </thead>
            <tbody>
              <TableRow v-for="draft in shownDrafts" :key="draft.id">
                <TableCell tone="name">
                  <Link :href="`/rechnungen/entwuerfe/${draft.id}`">{{ draft.recipient ?? draft.projectName }}</Link>
                  <span v-if="draft.recipient && draft.projectName" class="block text-small text-ink-2">{{ draft.projectName }}</span>
                </TableCell>
                <TableCell class="whitespace-nowrap">—</TableCell>
                <TableCell class="whitespace-nowrap max-[640px]:hidden">{{ draft.dueOn ? dayWithWeekday(draft.dueOn) : '' }}</TableCell>
                <TableCell class="whitespace-nowrap"><Chip>{{ $t('invoicesOverview.draft') }}</Chip></TableCell>
                <TableCell align="right" class="whitespace-nowrap tabular-nums">{{ formatEuros(draft.amount) }}</TableCell>
                <TableCell align="right">
                  <div class="flex items-center justify-end gap-2">
                    <Button :as="Link" variant="outline" :href="`/rechnungen/entwuerfe/${draft.id}`">{{ $t('common.edit') }}</Button>
                    <DropdownMenu>
                      <DropdownMenuTrigger as-child>
                        <Button variant="ghost" size="icon" type="button" class="hover:bg-sunk-2" :aria-label="$t('project.more')" :title="$t('project.more')">
                          <EllipsisVertical />
                        </Button>
                      </DropdownMenuTrigger>
                      <DropdownMenuContent align="end">
                        <DropdownMenuItem class="text-destructive" @select="remove(`/rechnungen/entwuerfe/${draft.id}`)">{{ $t('common.delete') }}</DropdownMenuItem>
                      </DropdownMenuContent>
                    </DropdownMenu>
                  </div>
                </TableCell>
              </TableRow>
              <template v-for="invoice in shown" :key="invoice.id">
                <TableRow>
                  <TableCell tone="name">
                    <div class="flex flex-col items-start">
                      <Link class="block" :href="`/rechnungen/${invoice.id}`">{{ invoice.contact ?? invoice.projectName ?? invoice.number }}</Link>
                      <Link v-if="invoice.projectId && invoice.contact" class="block text-small text-ink-2" :href="`/auftraege/${invoice.projectId}`">
                        {{ invoice.projectName }}
                      </Link>
                    </div>
                  </TableCell>
                  <TableCell class="whitespace-nowrap">
                    <Link class="block max-w-40 truncate text-ink-2" :title="invoice.number" :href="`/rechnungen/${invoice.id}`">{{ invoice.number }}</Link>
                  </TableCell>
                  <TableCell class="whitespace-nowrap max-[640px]:hidden">
                    <template v-if="dueLabel(invoice)">
                      <Chip v-if="dueLabel(invoice)!.late" tone="danger">{{ dueLabel(invoice)!.text }}</Chip>
                      <span v-else class="text-small text-ink-2">{{ dueLabel(invoice)!.text }}</span>
                    </template>
                  </TableCell>
                  <TableCell class="whitespace-nowrap max-[1600px]:whitespace-normal">
                    <Popover>
                      <PopoverTrigger :disabled="!invoice.views.length" class="block border-0 bg-transparent p-0 text-left enabled:cursor-pointer">
                        <Chip v-if="standInfo(invoice).chip" :tone="standInfo(invoice).chip!.tone">{{ standInfo(invoice).chip!.text }}</Chip>
                        <span v-else-if="standInfo(invoice).text" class="block text-small text-ink-2">{{ standInfo(invoice).text }}</span>
                        <span v-if="standInfo(invoice).sub" class="block pt-1 text-small text-ink-2">{{ standInfo(invoice).sub }}</span>
                      </PopoverTrigger>
                      <PopoverContent class="w-[420px]">
                        <p v-if="invoice.sentOn" class="m-0 pb-2 text-small text-ink-2">{{ $t('invoicesOverview.sent') }} {{ monthDate(invoice.sentOn) }}</p>
                        <DocumentViews :views="invoice.views" />
                      </PopoverContent>
                    </Popover>
                  </TableCell>
                  <TableCell align="right" class="whitespace-nowrap font-semibold tabular-nums">
                    {{ formatEuros(invoice.openAmount > 0 && invoice.openAmount < invoice.amount ? invoice.openAmount : invoice.amount) }}
                  </TableCell>
                  <TableCell align="right">
                    <div class="flex items-center justify-end gap-2">
                      <Button v-if="quick(invoice) === 'remind'" variant="default" type="button" @click="dialog = `remind:${invoice.id}`">{{ $t('invoicesOverview.remind') }}</Button>
                      <Button v-else-if="quick(invoice) === 'send'" :as="Link" variant="outline" :href="`/rechnungen/${invoice.id}/versenden`">{{ $t('invoicesOverview.send') }}</Button>
                      <Button v-else-if="quick(invoice) === 'paid'" variant="outline" type="button" @click="dialog = `paid:${invoice.id}`">{{ $t('payments.markPaid') }}</Button>
                      <Button v-else-if="quick(invoice) === 'credit'" :as="Link" variant="outline" :href="`/rechnungen/${invoice.id}/gutschrift/neu`">{{ $t('payments.creditNote') }}</Button>
                      <DropdownMenu v-if="hasMenu(invoice)">
                        <DropdownMenuTrigger as-child>
                          <Button variant="ghost" size="icon" type="button" class="hover:bg-sunk-2" :aria-label="$t('project.more')" :title="$t('project.more')">
                            <EllipsisVertical />
                          </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                          <DropdownMenuItem v-if="remindable(invoice) && quick(invoice) !== 'remind'" @select="dialog = `remind:${invoice.id}`">
                            {{ invoice.firstReminderSentAt || invoice.legacyReminded ? $t('invoicesOverview.reminderStatus') : $t('invoicesOverview.remind') }}
                          </DropdownMenuItem>
                          <DropdownMenuItem
                            v-if="unpaid(invoice) && (invoice.automationInstallmentId || (invoice.firstReminderSentAt && invoice.reminderInstallmentId && !invoice.reminderEscalatedAt))"
                            @select="togglePause(invoice)"
                          >
                            {{ (invoice.automationInstallmentId ? invoice.automationPausedAt : invoice.reminderPausedAt) ? $t('invoicesOverview.resumeAutomation') : $t('invoicesOverview.pauseAutomation') }}
                          </DropdownMenuItem>
                          <DropdownMenuItem v-if="unpaid(invoice) && !invoice.hasPendingStripePayment && quick(invoice) !== 'paid'" @select="dialog = `paid:${invoice.id}`">
                            {{ $t('payments.markPaid') }}
                          </DropdownMenuItem>
                          <DropdownMenuItem v-if="unpaid(invoice) && invoice.sentOn && !invoice.imported" as-child>
                            <Link :href="`/rechnungen/${invoice.id}/versenden`">{{ $t('invoiceDetail.sendAgain') }}</Link>
                          </DropdownMenuItem>
                          <DropdownMenuItem v-if="creditable(invoice) && quick(invoice) !== 'credit'" as-child>
                            <Link :href="`/rechnungen/${invoice.id}/gutschrift/neu`">{{ $t('payments.creditNote') }}</Link>
                          </DropdownMenuItem>
                          <DropdownMenuItem v-if="invoice.hasDocument" as-child>
                            <a :href="`/rechnungen/${invoice.id}/pdf`" target="_blank">{{ $t(invoice.imported ? 'uploads.download' : 'invoiceDetail.download') }}</a>
                          </DropdownMenuItem>
                          <DropdownMenuItem v-else-if="invoice.imported" @select="pickInvoiceFile(invoice.id, $t('uploads.tooLarge'))">{{ $t('uploads.upload') }}</DropdownMenuItem>
                          <DropdownMenuItem v-if="invoice.imported && invoice.status !== 'cancelled'" as-child>
                            <Link :href="`/rechnungen/${invoice.id}/bearbeiten`">{{ $t('common.edit') }}</Link>
                          </DropdownMenuItem>
                          <DropdownMenuItem v-if="importable(invoice)" @select="importCreditNote(invoice)">{{ $t('creditNoteImport.title') }}</DropdownMenuItem>
                          <DropdownMenuItem v-if="cancellable(invoice)" class="mt-1 rounded-t-none border-t border-border text-destructive" @select="dialog = `storno:${invoice.id}`">{{ $t('payments.storno') }}</DropdownMenuItem>
                          <DropdownMenuItem v-if="invoice.imported && !invoice.creditNotes.some((note) => !note.imported)" class="text-destructive" :class="!cancellable(invoice) && 'mt-1 rounded-t-none border-t border-border'" @select="removeImport(invoice)">{{ $t('common.delete') }}</DropdownMenuItem>
                        </DropdownMenuContent>
                      </DropdownMenu>
                    </div>
                    <InvoiceReminderDrawer
                      v-if="remindable(invoice)"
                      v-bind="bind('remind', invoice.id)"
                      :invoice="invoice"
                      @switch-to-payment="dialog = `paid:${invoice.id}`"
                    />
                    <InstallmentPaidDialog
                      v-if="unpaid(invoice)"
                      bare
                      v-bind="bind('paid', invoice.id)"
                      :invoice-id="invoice.id"
                      :installment-id="invoice.openInstallments[0].id"
                      :subject="invoice.number"
                      :recipient="invoice.mailRecipientName ?? invoice.contact"
                      :recipient-email="invoice.mailRecipientEmail"
                      :mail-blocker="invoice.mailBlocker"
                      :imported="invoice.imported"
                      :remaining="invoice.openAmount"
                    />
                    <InstallmentStornoDialog v-if="cancellable(invoice)" bare v-bind="bind('storno', invoice.id)" :invoice-id="invoice.id" :number="invoice.number" :recipient="invoice.contact" :amount="invoice.amount" />
                  </TableCell>
                </TableRow>
                <TableRow v-for="note in invoice.creditNotes" :key="note.id">
                  <TableCell tone="muted" class="pl-8">
                    <span v-if="note.reason" class="block">{{ note.reason }}</span>
                    <span v-if="note.refundAmount !== undefined && note.refundAmount > 0 && note.refundAmount < note.amount" class="block text-small text-ink-2 tabular-nums">
                      {{ $t('invoiceDetail.refundedSub', { amount: formatEuros(note.refundAmount) }) }}
                    </span>
                    <span v-if="note.stripeRefundSkippedAt" class="block text-small text-destructive">
                      {{
                        note.stripeRefundSkippedByName
                          ? $t('invoiceDetail.stripeRefundSkippedBy', { name: note.stripeRefundSkippedByName, date: dayWithWeekday(note.stripeRefundSkippedAt) })
                          : $t('invoiceDetail.stripeRefundSkippedAt', { date: dayWithWeekday(note.stripeRefundSkippedAt) })
                      }}
                    </span>
                  </TableCell>
                  <TableCell class="whitespace-nowrap">
                    <a v-if="note.hasDocument" class="block max-w-40 truncate" :title="note.number" :href="noteUrl(invoice, note)" target="_blank">{{ note.number }}</a>
                    <span v-else class="block max-w-40 truncate" :title="note.number">{{ note.number }}</span>
                  </TableCell>
                  <TableCell class="whitespace-nowrap max-[640px]:hidden">{{ dayWithWeekday(note.issuedOn) }}</TableCell>
                  <TableCell class="whitespace-nowrap"><Chip>{{ $t('invoicesOverview.creditNote') }}</Chip></TableCell>
                  <TableCell align="right" class="whitespace-nowrap tabular-nums">−{{ formatEuros(note.amount) }}</TableCell>
                  <TableCell align="right">
                    <DropdownMenu v-if="note.imported">
                      <DropdownMenuTrigger as-child>
                        <Button variant="ghost" size="icon" type="button" class="hover:bg-sunk-2" :aria-label="$t('project.more')" :title="$t('project.more')">
                          <EllipsisVertical />
                        </Button>
                      </DropdownMenuTrigger>
                      <DropdownMenuContent align="end">
                        <DropdownMenuItem v-if="note.hasDocument" as-child>
                          <a :href="noteUrl(invoice, note)" target="_blank">{{ $t('uploads.download') }}</a>
                        </DropdownMenuItem>
                        <DropdownMenuItem v-else @select="pickInvoiceFile(invoice.id, $t('uploads.tooLarge'), `${noteUrl(invoice, note)}/datei`)">{{ $t('uploads.upload') }}</DropdownMenuItem>
                        <DropdownMenuItem v-if="invoice.status !== 'cancelled'" @select="importCreditNote(invoice, note)">{{ $t('common.edit') }}</DropdownMenuItem>
                        <DropdownMenuItem class="text-destructive" @select="removeNote(invoice, note)">{{ $t('common.delete') }}</DropdownMenuItem>
                      </DropdownMenuContent>
                    </DropdownMenu>
                  </TableCell>
                </TableRow>
                <TableRow v-if="creditDraft(invoice)">
                  <TableCell class="pl-8">—</TableCell>
                  <TableCell />
                  <TableCell class="whitespace-nowrap max-[640px]:hidden">{{ dayWithWeekday(creditDraft(invoice)!.updatedOn) }}</TableCell>
                  <TableCell class="whitespace-nowrap"><Chip>{{ $t('invoicesOverview.draft') }}</Chip></TableCell>
                  <TableCell align="right" class="whitespace-nowrap tabular-nums">−{{ formatEuros(creditDraft(invoice)!.amount) }}</TableCell>
                  <TableCell align="right">
                    <div class="flex items-center justify-end gap-2">
                      <Button :as="Link" variant="outline" :href="`/rechnungen/${invoice.id}/gutschrift/neu`">{{ $t('common.edit') }}</Button>
                      <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                          <Button variant="ghost" size="icon" type="button" class="hover:bg-sunk-2" :aria-label="$t('project.more')" :title="$t('project.more')">
                            <EllipsisVertical />
                          </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                          <DropdownMenuItem class="text-destructive" @select="remove(`/rechnungen/${invoice.id}/gutschrift/entwurf`)">{{ $t('common.delete') }}</DropdownMenuItem>
                        </DropdownMenuContent>
                      </DropdownMenu>
                    </div>
                  </TableCell>
                </TableRow>
              </template>
            </tbody>
          </Table>
          <CreditNoteImportDialog v-if="importing" v-model:open="importOpen" :invoice-id="importing.invoice.id" :credit-note="importing.note" />
        </template>

        <Empty v-else-if="!drafts.length" :text="$t('invoicesOverview.empty')">
          <Button :as="Link" variant="outline" href="/rechnungen/hochladen">{{ $t('uploads.invoice') }}</Button>
          <Button :as="Link" variant="default" href="/rechnungen/neu">{{ $t('invoicesOverview.create') }}</Button>
        </Empty>
      </div>
    </Page>
    <ImportDeleteDialog v-model="deleting" />
  </AdminLayout>
</template>
