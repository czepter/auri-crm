<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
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
import { ChoiceGroup } from '@/ui/choice-group'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import InstallmentPaidDialog from '@/admin/components/payments/InstallmentPaidDialog.vue'
import InstallmentStornoDialog from '@/admin/components/payments/InstallmentStornoDialog.vue'
import CreditNoteImportDialog from '@/admin/components/payments/CreditNoteImportDialog.vue'
import ImportDeleteDialog from '@/admin/components/document/ImportDeleteDialog.vue'
import { deleteWithUndo, isHidden } from '@/admin/lib/deferredDelete'
import { formatEuros } from '@/lib/money'
import { dayWithWeekday, monthDate } from '@/admin/lib/dates'
import Chip from '@/ui/page/Chip.vue'
import { invoiceStatusDetail } from '@/admin/lib/invoiceStatus'
import { pickInvoiceFile } from '@/admin/lib/invoiceFile'

type Draft = { id: string; recipient: string | null; projectName: string | null; updatedOn: string; dueOn: string | null; amount: number }

type CreditNoteDraft = { invoiceId: string; updatedOn: string; amount: number }

const props = defineProps<{ invoices: App.Payments.Data.InvoiceRowData[], drafts: Draft[], creditNoteDrafts: CreditNoteDraft[], exportYears: number[] }>()

const { t } = useI18n()
const remove = (url: string) => deleteWithUndo(url, { deleted: t('common.deleted'), undo: t('common.undo'), failed: t('common.deleteFailed') })

const query = ref('')

const OPEN = ['open', 'partial', 'overdue']
const matches = (value: string, status: string) => value === 'all' || (value === 'open' ? OPEN.includes(status) : status === value)
const FILTERS = ['all', 'drafts', 'open', 'paid', 'cancelled', 'credits']
const page = usePage()
const exportError = computed(() => (page.props.errors as Record<string, string> | undefined)?.export ?? null)
const requested = new URLSearchParams(page.url.split('?')[1]).get('filter') ?? ''
const filter = ref(FILTERS.includes(requested) ? requested : 'all')

const filters = computed(() => FILTERS.map((value) => ({ value, label: t(`invoicesOverview.${value}`) })))

const euros = (rows: App.Payments.Data.InvoiceRowData[], key: 'openAmount' | 'overdueAmount') => formatEuros(rows.reduce((sum, row) => sum + row[key], 0))
const openRows = computed(() => props.invoices.filter((invoice) => OPEN.includes(invoice.status)))
const lateRows = computed(() => props.invoices.filter((invoice) => invoice.status === 'overdue'))
const paidRows = computed(() => props.invoices.filter((invoice) => invoice.status === 'paid' && invoice.issuedOn.startsWith(String(new Date().getFullYear()))))
const paidTotal = computed(() => formatEuros(paidRows.value.reduce((sum, row) => sum + Math.max(row.paidAmount, row.amount), 0)))

const dialog = ref<string | null>(null)
const bind = (kind: string, id: string) => ({ open: dialog.value === `${kind}:${id}`, 'onUpdate:open': (open: boolean) => (dialog.value = open ? `${kind}:${id}` : null) })

const unpaid = (invoice: App.Payments.Data.InvoiceRowData) => invoice.status !== 'cancelled' && invoice.openInstallments.length > 0
const creditable = (invoice: App.Payments.Data.InvoiceRowData) => invoice.status !== 'cancelled' && invoice.paidAmount > invoice.credited
type Invoice = App.Payments.Data.InvoiceRowData
const cancellable = (invoice: Invoice) => invoice.status !== 'cancelled' && invoice.status !== 'paid' && invoice.paidAmount === 0 && !invoice.hasUndatedTick && !invoice.hasPaidInstallment
type CreditNote = Invoice['creditNotes'][number]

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

const quick = (invoice: App.Payments.Data.InvoiceRowData) => unpaid(invoice) ? (invoice.sentOn || invoice.imported ? 'paid' : 'send') : creditable(invoice) ? 'credit' : null
const hasMenu = (invoice: App.Payments.Data.InvoiceRowData) => unpaid(invoice) || cancellable(invoice) || creditable(invoice) || invoice.hasDocument || invoice.imported

const needle = computed(() => query.value.trim().toLocaleLowerCase('de'))

const shownDrafts = computed(() =>
  ['all', 'drafts'].includes(filter.value)
    ? props.drafts.filter((draft) => !isHidden(`/rechnungen/entwuerfe/${draft.id}`) && (!needle.value || `${draft.projectName ?? ''} ${draft.recipient ?? ''}`.toLocaleLowerCase('de').includes(needle.value)))
    : [])

const creditDraft = (invoice: App.Payments.Data.InvoiceRowData) =>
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
        <PageHead :title="$t('invoicesOverview.title')">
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
          <dl class="m-0 mx-6 mt-4 grid grid-cols-3 gap-px overflow-hidden rounded-lg bg-border max-[640px]:grid-cols-1">
            <div class="bg-muted p-4">
              <dt class="text-small text-ink-2">{{ $t('invoicesOverview.kpiOpen') }}</dt>
              <dd class="m-0 text-title font-semibold tabular-nums">{{ euros(openRows, 'openAmount') }}</dd>
              <dd class="m-0 text-small text-ink-2">{{ $t('invoicesOverview.kpiCount', openRows.length) }}</dd>
            </div>
            <div class="bg-muted p-4">
              <dt class="text-small text-ink-2">{{ $t('invoicesOverview.kpiOverdue') }}</dt>
              <dd class="m-0 text-title font-semibold tabular-nums">{{ euros(lateRows, 'overdueAmount') }}</dd>
              <dd class="m-0 text-small text-ink-2">{{ $t('invoicesOverview.kpiCount', lateRows.length) }}</dd>
            </div>
            <div class="bg-muted p-4">
              <dt class="text-small text-ink-2">{{ $t('invoicesOverview.kpiPaid', { year: new Date().getFullYear() }) }}</dt>
              <dd class="m-0 text-title font-semibold tabular-nums">{{ paidTotal }}</dd>
              <dd class="m-0 text-small text-ink-2">{{ $t('invoicesOverview.kpiCount', paidRows.length) }}</dd>
            </div>
          </dl>
          <div class="flex flex-wrap items-center gap-2 px-6 pt-4">
            <Input :aria-label="$t('invoicesOverview.searchPlaceholder')" v-model="query" class="h-8 min-w-60 w-64 shrink-0" type="search" :placeholder="$t('invoicesOverview.searchPlaceholder')" />
            <ChoiceGroup v-model="filter" :options="filters" />
          </div>

          <!-- Die leere Beschriftung hält die Spalten auf voller Breite, obwohl die Tabelle als Block selbst scrollt. -->
          <Table class="block overflow-x-auto [container-type:inline-size] after:table-caption after:w-[100cqw] max-[1600px]:[&_:is(td,th):not(:first-child)]:pl-2 max-[1600px]:[&_:is(td,th):not(:last-child)]:pr-2">
            <thead>
              <tr>
                <TableHead>{{ $t('invoicesOverview.number') }}</TableHead>
                <TableHead>{{ $t('invoicesOverview.recipient') }}</TableHead>
                <TableHead class="max-[640px]:hidden">{{ $t('invoicesOverview.issuedOn') }}</TableHead>
                <TableHead class="max-[640px]:hidden">{{ $t('invoicesOverview.dueOn') }}</TableHead>
                <TableHead align="right">{{ $t('invoicesOverview.amount') }}</TableHead>
                <TableHead>{{ $t('invoicesOverview.status') }}</TableHead>
                <TableHead />
              </tr>
            </thead>
            <tbody>
              <TableRow v-for="draft in shownDrafts" :key="draft.id">
                <TableCell tone="name" class="whitespace-nowrap">—</TableCell>
                <TableCell>
                  <Link :href="`/rechnungen/entwuerfe/${draft.id}`">{{ draft.recipient ?? draft.projectName }}</Link>
                  <span v-if="draft.recipient && draft.projectName" class="block text-small text-ink-2">{{ draft.projectName }}</span>
                </TableCell>
                <TableCell class="whitespace-nowrap max-[640px]:hidden">{{ dayWithWeekday(draft.updatedOn) }}</TableCell>
                <TableCell class="whitespace-nowrap max-[640px]:hidden">{{ draft.dueOn ? dayWithWeekday(draft.dueOn) : '' }}</TableCell>
                <TableCell align="right" class="whitespace-nowrap">{{ formatEuros(draft.amount) }}</TableCell>
                <TableCell class="whitespace-nowrap"><Chip>{{ $t('invoicesOverview.draft') }}</Chip></TableCell>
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
                  <TableCell tone="name" class="whitespace-nowrap">
                    <Link class="block max-w-40 truncate" :title="invoice.number" :href="`/rechnungen/${invoice.id}`">{{ invoice.number }}</Link>
                  </TableCell>
                  <TableCell>
                    {{ invoice.contact }}
                    <Link v-if="invoice.projectId" class="block text-small text-ink-2" :href="`/auftraege/${invoice.projectId}/angebote`">
                      {{ invoice.projectName }}
                    </Link>
                  </TableCell>
                  <TableCell class="whitespace-nowrap max-[640px]:hidden">{{ dayWithWeekday(invoice.issuedOn) }}</TableCell>
                  <TableCell class="whitespace-nowrap max-[640px]:hidden">{{ invoice.dueOn ? dayWithWeekday(invoice.dueOn) : '' }}</TableCell>
                  <TableCell align="right" class="whitespace-nowrap">
                    {{ formatEuros(invoice.amount) }}
                  </TableCell>
                  <TableCell class="whitespace-nowrap max-[1600px]:whitespace-normal">
                    <Popover>
                      <PopoverTrigger :disabled="!invoice.views.length" class="block border-0 bg-transparent p-0 text-left enabled:cursor-pointer">
                        <Chip :tone="invoice.status === 'overdue' ? 'danger' : 'neutral'">{{ invoice.statusLabel }}</Chip>
                        <span v-if="invoiceStatusDetail(invoice, t)" class="block pt-1 text-small text-ink-2">{{ invoiceStatusDetail(invoice, t)!.replace(/(?<!·) /g, '\u00a0') }}</span>
                      </PopoverTrigger>
                      <PopoverContent class="w-[420px]">
                        <p v-if="invoice.sentOn" class="m-0 pb-2 text-small text-ink-2">{{ $t('invoicesOverview.sent') }} {{ monthDate(invoice.sentOn) }}</p>
                        <DocumentViews :views="invoice.views" />
                      </PopoverContent>
                    </Popover>
                  </TableCell>
                  <TableCell align="right">
                    <div class="flex items-center justify-end gap-2">
                      <Button v-if="quick(invoice) === 'send'" :as="Link" variant="outline" :href="`/rechnungen/${invoice.id}/versenden`">{{ $t('invoicesOverview.send') }}</Button>
                      <Button v-else-if="quick(invoice) === 'paid'" variant="outline" type="button" @click="dialog = `paid:${invoice.id}`">{{ $t('payments.markPaid') }}</Button>
                      <Button v-else-if="quick(invoice) === 'credit'" :as="Link" variant="outline" :href="`/rechnungen/${invoice.id}/gutschrift/neu`">{{ $t('payments.creditNote') }}</Button>
                      <DropdownMenu v-if="hasMenu(invoice)">
                        <DropdownMenuTrigger as-child>
                          <Button variant="ghost" size="icon" type="button" class="hover:bg-sunk-2" :aria-label="$t('project.more')" :title="$t('project.more')">
                            <EllipsisVertical />
                          </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                          <DropdownMenuItem v-if="unpaid(invoice) && invoice.sentOn" as-child>
                            <Link :href="`/rechnungen/${invoice.id}/versenden`">{{ $t('invoiceDetail.sendAgain') }}</Link>
                          </DropdownMenuItem>
                          <DropdownMenuItem v-if="quick(invoice) === 'send'" @select="dialog = `paid:${invoice.id}`">{{ $t('payments.markPaid') }}</DropdownMenuItem>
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
                    <!-- ponytail: pays the earliest open rate; an invoice with two books them one after the other. -->
                    <InstallmentPaidDialog
                      v-if="unpaid(invoice)"
                      bare
                      v-bind="bind('paid', invoice.id)"
                      :installment-id="invoice.openInstallments[0].id"
                      :subject="invoice.number"
                      :recipient="invoice.contact"
                      :remaining="invoice.openInstallments[0].remaining"
                    />
                    <InstallmentStornoDialog v-if="cancellable(invoice)" bare v-bind="bind('storno', invoice.id)" :invoice-id="invoice.id" :number="invoice.number" :recipient="invoice.contact" :amount="invoice.amount" />
                  </TableCell>
                </TableRow>
                <TableRow v-for="note in invoice.creditNotes" :key="note.id">
                  <TableCell class="whitespace-nowrap pl-8">
                    <a v-if="note.hasDocument" class="block max-w-40 truncate" :title="note.number" :href="noteUrl(invoice, note)" target="_blank">{{ note.number }}</a>
                    <span v-else class="block max-w-40 truncate" :title="note.number">{{ note.number }}</span>
                  </TableCell>
                  <TableCell tone="muted">{{ note.reason }}</TableCell>
                  <TableCell class="whitespace-nowrap max-[640px]:hidden">{{ dayWithWeekday(note.issuedOn) }}</TableCell>
                  <TableCell class="max-[640px]:hidden" />
                  <TableCell align="right" class="whitespace-nowrap">−{{ formatEuros(note.amount) }}</TableCell>
                  <TableCell class="whitespace-nowrap"><Chip>{{ $t('invoicesOverview.creditNote') }}</Chip></TableCell>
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
                  <TableCell class="whitespace-nowrap pl-8">—</TableCell>
                  <TableCell />
                  <TableCell class="whitespace-nowrap max-[640px]:hidden">{{ dayWithWeekday(creditDraft(invoice)!.updatedOn) }}</TableCell>
                  <TableCell class="max-[640px]:hidden" />
                  <TableCell align="right" class="whitespace-nowrap">−{{ formatEuros(creditDraft(invoice)!.amount) }}</TableCell>
                  <TableCell class="whitespace-nowrap"><Chip>{{ $t('invoicesOverview.draft') }}</Chip></TableCell>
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
