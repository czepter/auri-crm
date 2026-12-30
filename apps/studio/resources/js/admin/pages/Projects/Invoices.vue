<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import ProjectShell from '@/admin/components/crm/ProjectShell.vue'
import { dayWithWeekday } from '@/admin/lib/dates'
import { formatEuros } from '@/lib/money'
import { useI18n } from 'vue-i18n'
import { INVOICE_CHIP, invoiceStatusDetail } from '@/admin/lib/invoiceStatus'
import { Button } from '@/ui/button'
import { Table, TableCell, TableHead, TableRow } from '@/ui/table'
import Chip from '@/ui/page/Chip.vue'
import Empty from '@/ui/page/Empty.vue'

defineProps<{
  header: App.Crm.Screens.CaseHeaderData
  invoices: App.Payments.Data.InvoiceRowData[]
}>()

const { t } = useI18n()
</script>

<template>
  <AdminLayout :active="header.isBooked ? 'projekte' : 'anfragen'">
    <ProjectShell :header="header" active="invoices">
      <div class="flex flex-col gap-2">
        <div v-if="invoices.length" class="flex items-center justify-end gap-2">
          <Button :as="Link" variant="outline" :href="`/rechnungen/hochladen?projekt=${header.id}`">{{ $t('uploads.invoice') }}</Button>
          <Button :as="Link" variant="outline" :href="`/rechnungen/neu?projekt=${header.id}`">{{ $t('invoicesOverview.create') }}</Button>
        </div>

        <Table v-if="invoices.length">
          <thead>
            <tr>
              <TableHead>{{ $t('invoicesOverview.number') }}</TableHead>
              <TableHead class="max-[640px]:hidden">{{ $t('invoicesOverview.issuedOn') }}</TableHead>
              <TableHead align="right">{{ $t('invoicesOverview.amount') }}</TableHead>
              <TableHead>{{ $t('invoicesOverview.status') }}</TableHead>
            </tr>
          </thead>
          <tbody>
            <template v-for="invoice in invoices" :key="invoice.id">
              <TableRow>
                <TableCell tone="name" class="whitespace-nowrap">
                  <Link :href="`/rechnungen/${invoice.id}`">{{ invoice.number }}</Link>
                </TableCell>
                <TableCell class="whitespace-nowrap max-[640px]:hidden">{{ dayWithWeekday(invoice.issuedOn) }}</TableCell>
                <TableCell align="right" class="whitespace-nowrap">{{ formatEuros(invoice.amount) }}</TableCell>
                <TableCell>
                  <Chip :tone="INVOICE_CHIP[invoice.status]">{{ invoice.statusLabel }}</Chip>
                  <span v-if="invoiceStatusDetail(invoice, t)" class="block pt-1 text-small text-ink-2">{{ invoiceStatusDetail(invoice, t) }}</span>
                </TableCell>
              </TableRow>
              <TableRow v-for="note in invoice.creditNotes" :key="note.id">
                <TableCell class="min-[641px]:whitespace-nowrap first:pl-8">
                  <a v-if="note.hasDocument" :href="`/rechnungen/${invoice.id}/gutschrift/${note.id}`">{{ $t('payments.creditNoteRow', { number: note.number }) }}</a>
                  <template v-else>{{ $t('payments.creditNoteRow', { number: note.number }) }}</template>
                </TableCell>
                <TableCell class="whitespace-nowrap max-[640px]:hidden">{{ dayWithWeekday(note.issuedOn) }}</TableCell>
                <TableCell align="right" class="whitespace-nowrap">{{ formatEuros(-note.amount) }}</TableCell>
                <TableCell>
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
              </TableRow>
            </template>
          </tbody>
        </Table>

        <Empty v-else>
          <Button :as="Link" variant="outline" :href="`/rechnungen/hochladen?projekt=${header.id}`">{{ $t('uploads.invoice') }}</Button>
          <Button :as="Link" variant="default" :href="`/rechnungen/neu?projekt=${header.id}`">{{ $t('invoicesOverview.create') }}</Button>
        </Empty>
      </div>
    </ProjectShell>
  </AdminLayout>
</template>
