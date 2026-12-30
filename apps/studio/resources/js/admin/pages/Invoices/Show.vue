<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { EllipsisVertical } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import Page from '@/ui/page/Page.vue'
import PageHead from '@/ui/page/PageHead.vue'
import Chip from '@/ui/page/Chip.vue'
import { Alert, AlertDescription, AlertTitle } from '@/ui/alert'
import { Button } from '@/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import InstallmentPaidDialog from '@/admin/components/payments/InstallmentPaidDialog.vue'
import InvoiceReminderDrawer from '@/admin/components/payments/InvoiceReminderDrawer.vue'
import TickDateDialog from '@/admin/components/payments/TickDateDialog.vue'
import InstallmentStornoDialog from '@/admin/components/payments/InstallmentStornoDialog.vue'
import CreditNoteImportDialog from '@/admin/components/payments/CreditNoteImportDialog.vue'
import { formatEuros, formatPercent } from '@/lib/money'
import DocumentLayout from '@/admin/components/document/DocumentLayout.vue'
import DocumentTimeline from '@/admin/components/document/DocumentTimeline.vue'
import ImportDeleteDialog from '@/admin/components/document/ImportDeleteDialog.vue'
import StoredSheetPane from '@/admin/components/document/StoredSheetPane.vue'
import { dayWithWeekday } from '@/admin/lib/dates'
import { invoiceStand } from '@/admin/lib/documentState'
import { INVOICE_CHIP } from '@/admin/lib/invoiceStatus'
import { pickInvoiceFile } from '@/admin/lib/invoiceFile'

const props = defineProps<{ invoice: App.Payments.Data.InvoiceDetailData; hasCreditNoteDraft: boolean }>()

const { t } = useI18n()

const row = computed(() => props.invoice.row)
const live = computed(() => row.value.status !== 'cancelled')
const unpaid = computed(() => row.value.openInstallments.length > 0)
const sendFirst = computed(() => live.value && unpaid.value && !row.value.sentOn && !row.value.imported)
const remaining = computed(() => row.value.openAmount)
const stand = computed(() => invoiceStand(row.value, t))

const deleting = ref<InstanceType<typeof ImportDeleteDialog>['$props']['modelValue']>(null)
const removeImport = () => {
  deleting.value = { url: `/rechnungen/${row.value.id}/hochgeladen`, kind: 'invoice', number: row.value.number, hasFile: row.value.hasDocument, hasNotes: row.value.creditNotes.length > 0 }
}

const noteUrl = (note: { id: string }) => `/rechnungen/${row.value.id}/gutschrift/${note.id}`
const creditable = computed(() => row.value.imported && live.value && row.value.amount > row.value.credited)
const importing = ref(false)
const editing = ref<(typeof row.value.creditNotes)[number]>()
const importCreditNote = (note?: (typeof row.value.creditNotes)[number]) => {
  editing.value = note
  importing.value = true
}
const removeNote = (note: (typeof row.value.creditNotes)[number]) => {
  deleting.value = { url: `${noteUrl(note)}/hochgeladen`, kind: 'creditNote', number: note.number, hasFile: note.hasDocument }
}

const undoablePayments = computed(() =>
  props.invoice.undoablePayments.length > 0
    ? props.invoice.undoablePayments
    : (props.invoice.undoablePaymentId
        ? [{ id: props.invoice.undoablePaymentId, label: '', paidAmount: 0, paidOn: null }]
        : []),
)
const undoInstallment = (id: string) => router.delete(`/raten/${id}/bezahlt`, { preserveScroll: true })
const reminderOpen = ref(false)
const paidOpen = ref(false)
const remindable = computed(() => live.value && unpaid.value && !row.value.imported && !row.value.hasPendingStripePayment)
</script>

<template>
  <AdminLayout active="rechnungen">
    <Page data-tokens wide>
      <div class="min-w-0 flex-1">
        <PageHead :title="$t('invoiceDetail.title', { number: row.number })" :kicker="$t('invoicesOverview.title')" kicker-href="/rechnungen">
          <template #title>
            <span class="block min-w-0 [overflow-wrap:anywhere]">{{ $t('invoiceDetail.title', { number: row.number }) }}</span>
          </template>
          <Chip :tone="INVOICE_CHIP[row.status]">{{ row.statusLabel }}</Chip>
          <div class="ml-auto flex flex-wrap items-center gap-2">
            <Button v-if="row.hasDocument" as="a" :variant="row.status === 'paid' ? 'default' : 'outline'" :href="`/rechnungen/${row.id}/pdf`" target="_blank">{{ $t(row.imported ? 'uploads.download' : 'invoiceDetail.download') }}</Button>
            <Button v-else-if="row.imported" variant="outline" type="button" @click="pickInvoiceFile(row.id, $t('uploads.tooLarge'))">{{ $t('uploads.upload') }}</Button>
            <Button v-if="row.imported && live" :as="Link" variant="outline" :href="`/rechnungen/${row.id}/bearbeiten`">{{ $t('common.edit') }}</Button>
            <Button v-if="live && unpaid && !row.imported" :as="Link" :variant="sendFirst ? 'default' : 'outline'" :href="`/rechnungen/${row.id}/versenden`">
              {{ $t(row.sentOn ? 'invoiceDetail.sendAgain' : 'invoicesOverview.send') }}
            </Button>
            <Button
              v-if="remindable && (row.status === 'overdue' || row.firstReminderSentAt || row.legacyReminded)"
              :variant="row.status === 'overdue' && !row.firstReminderSentAt && !row.legacyReminded ? 'default' : 'outline'"
              type="button"
              @click="reminderOpen = true"
            >
              {{ row.firstReminderSentAt || row.legacyReminded ? $t('invoicesOverview.reminderStatus') : $t('invoicesOverview.remind') }}
            </Button>
            <InstallmentPaidDialog
              v-if="live && unpaid && !row.hasPendingStripePayment"
              v-model:open="paidOpen"
              :invoice-id="row.id"
              :installment-id="row.openInstallments[0].id"
              :subject="row.number"
              :recipient="row.mailRecipientName ?? invoice.recipient"
              :recipient-email="row.mailRecipientEmail"
              :mail-blocker="row.mailBlocker"
              :imported="row.imported"
              :remaining="remaining"
              :primary="!sendFirst && !(row.status === 'overdue' && !row.firstReminderSentAt && !row.legacyReminded)"
            />
            <InvoiceReminderDrawer
              v-if="remindable"
              v-model:open="reminderOpen"
              :invoice="row"
              @switch-to-payment="paidOpen = true"
            />
            <DropdownMenu v-if="row.imported && !row.creditNotes.some((note) => !note.imported)">
              <DropdownMenuTrigger as-child>
                <Button variant="ghost" size="icon" type="button" class="hover:bg-sunk-2" :aria-label="$t('project.more')" :title="$t('project.more')">
                  <EllipsisVertical />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end">
                <DropdownMenuItem class="text-destructive" @select="removeImport">{{ $t('common.delete') }}</DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
          </div>
        </PageHead>

        <div class="px-6 pt-6 pb-8">
          <Alert v-if="invoice.stripeRefundReviewNeeded" variant="warning" class="mb-4">
            <AlertTitle>{{ $t('invoiceDetail.stripeRefundReviewTitle') }}</AlertTitle>
            <AlertDescription>{{ $t('invoiceDetail.stripeRefundReviewBody') }}</AlertDescription>
          </Alert>
          <DocumentLayout :stand="stand" :subject-title="$t('quotes.payment')">
            <section v-if="!row.imported || row.hasDocument" class="surface-card px-6 py-4 max-[640px]:p-4">
              <StoredSheetPane :key="row.id" :url="`/rechnungen/${row.id}/${row.imported ? 'datei' : 'vorschau'}`" />
            </section>

            <section v-else class="surface-card p-8 max-[640px]:p-4">
              <div class="flex items-start justify-between gap-6">
                <div class="min-w-0 flex-1 [overflow-wrap:anywhere]">
                  <div class="text-small text-ink-2">{{ $t('invoiceDetail.recipient') }}</div>
                  <div class="font-semibold">{{ invoice.recipient }}</div>
                  <Link v-if="row.projectId" class="text-small text-ink-2" :href="`/auftraege/${row.projectId}`">{{ row.projectName }}</Link>
                </div>
                <div class="min-w-0 max-w-[50%] text-right text-small text-ink-2 [overflow-wrap:anywhere]">
                  <div class="text-title font-semibold text-foreground">{{ row.number }}</div>
                  <div>{{ dayWithWeekday(row.issuedOn) }}</div>
                  <div v-if="row.dueOn">{{ $t('invoicesOverview.dueOn') }} {{ dayWithWeekday(row.dueOn) }}</div>
                </div>
              </div>

              <div class="mt-8 overflow-x-auto">
                <table class="w-full border-collapse text-left">
                  <thead>
                    <tr class="border-b border-foreground text-small text-ink-2">
                      <th class="pb-2 font-semibold">{{ $t('invoiceDetail.description') }}</th>
                      <th class="pb-2 pl-2 text-right font-semibold max-[640px]:hidden">{{ $t('invoiceDetail.quantity') }}</th>
                      <th class="pb-2 pl-2 text-right font-semibold max-[640px]:hidden">{{ $t('invoiceDetail.unitPrice') }}</th>
                      <th class="pb-2 pl-2 text-right font-semibold">{{ $t('invoiceDetail.net') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(item, index) in invoice.items" :key="index" class="border-b border-border align-top">
                      <td class="py-2 [overflow-wrap:anywhere]">
                        {{ item.title }}
                        <span v-if="item.description" class="block text-small text-ink-2">{{ item.description }}</span>
                        <span class="hidden text-small text-ink-2 tabular-nums max-[640px]:block">{{ item.quantity }} × {{ formatEuros(item.unitPrice) }}</span>
                      </td>
                      <td class="py-2 pl-2 text-right tabular-nums max-[640px]:hidden">{{ item.quantity }}</td>
                      <td class="py-2 pl-2 text-right tabular-nums max-[640px]:hidden">{{ formatEuros(item.unitPrice) }}</td>
                      <td class="py-2 pl-2 text-right font-semibold tabular-nums">{{ formatEuros(item.total) }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <dl class="mt-6 ml-auto grid w-[320px] max-w-full grid-cols-[1fr_auto] gap-x-6 gap-y-2 tabular-nums max-[640px]:w-full">
                <dt class="text-ink-2">{{ $t('invoiceDetail.net') }}</dt>
                <dd class="m-0 text-right text-ink-2">{{ formatEuros(invoice.net) }}</dd>
                <template v-if="invoice.taxLines.length > 1">
                  <template v-for="line in invoice.taxLines" :key="line.rate">
                    <dt class="text-ink-2">{{ $t('invoiceDetail.vat', { rate: `${formatPercent(line.rate)} %` }) }}</dt>
                    <dd class="m-0 text-right text-ink-2">{{ formatEuros(line.vat) }}</dd>
                  </template>
                </template>
                <template v-else>
                  <dt class="text-ink-2">{{ $t('invoiceDetail.vat', { rate: invoice.vatRate }) }}</dt>
                  <dd class="m-0 text-right text-ink-2">{{ formatEuros(invoice.vat) }}</dd>
                </template>
                <dt class="mt-2 border-t border-foreground pt-3 text-title font-semibold">{{ $t('invoiceDetail.gross') }}</dt>
                <dd class="m-0 mt-2 border-t border-foreground pt-3 text-right text-title font-semibold">{{ formatEuros(invoice.gross) }}</dd>
              </dl>
            </section>

            <template v-if="undoablePayments.length || invoice.undatedTickId || invoice.editableTicks.length" #status>
              <div class="flex flex-wrap items-center gap-2">
                <template v-if="invoice.undatedTickId">
                  <Chip tone="warn">{{ $t('payments.tickUndated') }}</Chip>
                  <TickDateDialog :installment-id="invoice.undatedTickId" />
                </template>
                <TickDateDialog
                  v-for="tick in invoice.editableTicks"
                  :key="tick.id"
                  :installment-id="tick.id"
                  :current-date="tick.paidOn"
                  :label="invoice.editableTicks.length > 1 ? $t('payments.tickDateEditFor', { label: tick.label }) : $t('payments.tickDateEdit')"
                />
                <Button v-if="undoablePayments.length === 1" variant="outline" type="button" @click="undoInstallment(undoablePayments[0].id)">{{ $t('common.undo') }}</Button>
                <template v-else-if="undoablePayments.length > 1">
                  <Button
                    v-for="payment in undoablePayments"
                    :key="payment.id"
                    variant="outline"
                    type="button"
                    @click="undoInstallment(payment.id)"
                  >
                    {{ $t('payments.undoRate', { label: payment.label, amount: formatEuros(payment.paidAmount) }) }}
                  </Button>
                </template>
              </div>
            </template>

            <template #subject>
              <dl class="m-0 grid grid-cols-[1fr_auto] gap-x-4 gap-y-2 tabular-nums">
                <dt class="text-ink-2">{{ $t('invoiceDetail.gross') }}</dt>
                <dd class="m-0 text-right font-semibold">{{ formatEuros(invoice.gross) }}</dd>
                <template v-if="row.paidAmount > 0">
                  <dt class="text-ink-2">{{ $t('invoicesOverview.paid') }}</dt>
                  <dd class="m-0 text-right">{{ formatEuros(row.paidAmount) }}</dd>
                </template>
                <template v-if="row.credited > 0">
                  <dt class="text-ink-2">{{ $t('invoicesOverview.credits') }}</dt>
                  <dd class="m-0 text-right">−{{ formatEuros(row.credited) }}</dd>
                </template>
                <template v-if="live && remaining > 0">
                  <dt class="text-ink-2">{{ $t('invoicesOverview.open') }}</dt>
                  <dd class="m-0 text-right font-semibold">{{ formatEuros(remaining) }}</dd>
                </template>
              </dl>

              <div v-if="(!row.imported || row.hasDocument) && row.projectId" class="mt-4 flex items-baseline justify-between gap-4">
                <span class="text-ink-2">{{ $t('invoiceDetail.project') }}</span>
                <Link class="min-w-0 text-right font-semibold [overflow-wrap:anywhere]" :href="`/auftraege/${row.projectId}`">{{ row.projectName }}</Link>
              </div>

              <div v-if="invoice.quoteId" class="mt-4 flex items-baseline justify-between gap-4">
                <span class="text-ink-2">{{ $t('invoiceDetail.quote') }}</span>
                <Link class="font-semibold" :href="`/angebote/${invoice.quoteId}`">{{ invoice.quoteNumber ?? $t('invoiceDetail.quoteOpen') }}</Link>
              </div>

              <ul v-if="row.creditNotes.length" class="m-0 mt-4 grid list-none gap-2 p-0">
                <li v-for="note in row.creditNotes" :key="note.id" class="flex min-w-0 items-center gap-2">
                  <div class="min-w-0 flex-1">
                    <a v-if="note.hasDocument" class="block truncate" :title="note.number" :href="noteUrl(note)" target="_blank">{{ note.number }}</a>
                    <span v-else class="block truncate" :title="note.number">{{ note.number }}</span>
                    <span class="block text-small text-ink-2">{{ dayWithWeekday(note.issuedOn) }}</span>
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
                  </div>
                  <span class="shrink-0 tabular-nums">−{{ formatEuros(note.amount) }}</span>
                  <DropdownMenu v-if="note.imported">
                    <DropdownMenuTrigger as-child>
                      <Button variant="ghost" size="icon" type="button" class="shrink-0 hover:bg-sunk-2" :aria-label="$t('project.more')" :title="$t('project.more')">
                        <EllipsisVertical />
                      </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                      <DropdownMenuItem v-if="note.hasDocument" as-child>
                        <a :href="noteUrl(note)" target="_blank">{{ $t('uploads.download') }}</a>
                      </DropdownMenuItem>
                      <DropdownMenuItem v-else @select="pickInvoiceFile(row.id, $t('uploads.tooLarge'), `${noteUrl(note)}/datei`)">{{ $t('uploads.upload') }}</DropdownMenuItem>
                      <DropdownMenuItem v-if="live" @select="importCreditNote(note)">{{ $t('common.edit') }}</DropdownMenuItem>
                      <DropdownMenuItem class="text-destructive" @select="removeNote(note)">{{ $t('common.delete') }}</DropdownMenuItem>
                    </DropdownMenuContent>
                  </DropdownMenu>
                </li>
              </ul>

              <div v-if="live && ((row.refundable ?? Math.max(0, row.paidAmount - row.credited)) > 0 || creditable)" class="mt-4 flex flex-wrap gap-2">
                <Button v-if="(row.refundable ?? Math.max(0, row.paidAmount - row.credited)) > 0" :as="Link" variant="outline" :href="`/rechnungen/${row.id}/gutschrift/neu`">{{ $t(hasCreditNoteDraft ? 'payments.creditNoteDraft' : 'payments.creditNote') }}</Button>
                <Button v-if="creditable" variant="outline" type="button" @click="importCreditNote()">{{ $t('creditNoteImport.title') }}</Button>
              </div>
            </template>

            <template #history>
              <DocumentTimeline :entries="invoice.timeline" />
            </template>

            <template v-if="live && row.status !== 'paid' && row.paidAmount === 0 && !invoice.undatedTickId && !row.hasPaidInstallment" #danger>
              <InstallmentStornoDialog :invoice-id="row.id" :number="row.number" :recipient="invoice.recipient" :amount="row.amount" />
            </template>
          </DocumentLayout>
        </div>
      </div>
    </Page>
    <ImportDeleteDialog v-model="deleting" />
    <CreditNoteImportDialog v-if="row.imported" v-model:open="importing" :invoice-id="row.id" :credit-note="editing" />
  </AdminLayout>
</template>
