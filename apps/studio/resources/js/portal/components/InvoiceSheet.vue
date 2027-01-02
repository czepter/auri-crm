<script setup lang="ts">
import { useI18n } from 'vue-i18n'

/*
 * #419. Die Rechnung als Seite, mit denselben ROW-Klassen wie Quotes/Show.vue:
 * was im PDF in der Summenkette steht, steht hier in derselben Reihenfolge.
 * #480: auch die Portal-Vorschau beim Anlegen zeigt genau dieses Blatt.
 */
export type InvoicePage = {
  metaRows: [string, string][]
  description: string
  lines: { title: string; quantity: string; unitPrice: string; discount: string; total: string; vatRate: string }[]
  deposits: { title: string; number: string; date: string; net: string; vat: string; gross: string; untaxed?: boolean }[]
  depositsVat?: string | null
  gross?: string
  totalGross: string
  pricesIncludeVat?: boolean
  deviation?: string
  smallBusiness?: boolean
  showVatRates?: boolean
  summaryRows: [string, string, boolean][]
  vatNote: string
  paymentLines: string[]
  intro: string
  outro: string
}

const props = defineProps<{ invoice: InvoicePage }>()

const { t } = useI18n()

function lineDetail(line: InvoicePage['lines'][number]): string {
  return [
    line.unitPrice ? `${line.quantity} × ${line.unitPrice}` : null,
    line.discount ? `${t('quotes.discount')} ${line.discount}` : null,
    props.invoice.showVatRates && line.vatRate ? line.vatRate : null,
  ]
    .filter(Boolean)
    .join(' · ')
}

function depositDetail(deposit: InvoicePage['deposits'][number]): string {
  return [
    deposit.number ? t('portal.invoiceDeposit', { number: deposit.number, date: deposit.date }) : null,
    !props.invoice.smallBusiness && deposit.untaxed ? t('portal.invoiceDepositUntaxed') : null,
    !props.invoice.smallBusiness && !deposit.untaxed && deposit.net && deposit.vat
      ? t('portal.invoiceDepositTax', { net: deposit.net, vat: deposit.vat })
      : null,
  ]
    .filter(Boolean)
    .join(' · ')
}

const ROW = '[&>td]:py-2 [&>td]:align-top [&>td]:text-body [&>td:first-child]:pr-4 [&>td:first-child]:[overflow-wrap:anywhere] [&>td:last-child]:text-right [&>td:last-child]:tabular-nums [&>td:last-child]:whitespace-nowrap'
const META_ROW = '[&>td]:py-1 [&>td]:align-top [&>td]:text-body [&>td]:text-muted-foreground [&>td:first-child]:pr-4 [&>td:first-child]:[overflow-wrap:anywhere] [&>td:last-child]:text-right [&>td:last-child]:tabular-nums [&>td:last-child]:[overflow-wrap:anywhere]'
</script>

<template>
  <div>
    <!-- #480: bereinigtes Editor.js-HTML, Felder escaped (InvoiceDocument). -->
    <div v-if="invoice.intro" class="mt-8 max-w-[62ch] text-body [overflow-wrap:anywhere] [&_p+*]:mt-4 [&_*+p]:mt-4 [&_ul]:list-disc [&_ul]:pl-4 [&_ol]:list-decimal [&_ol]:pl-4" v-html="invoice.intro" />

    <table class="mt-8 w-full max-w-[420px] border-collapse">
      <tr v-for="row in invoice.metaRows" :key="row[0]" :class="META_ROW">
        <td>{{ row[0] }}</td>
        <td>{{ row[1] }}</td>
      </tr>
    </table>

    <table class="mt-8 w-full border-collapse">
      <!-- #411: die ganze Leistung, wenn dies die Endrechnung ist, sonst
           die eine Zeile dieser Rate. -->
      <template v-if="invoice.lines.length">
        <tr v-for="(line, index) in invoice.lines" :key="`line-${index}`" :class="ROW">
          <td>
            {{ line.title }}
            <span v-if="lineDetail(line)" class="block text-small text-muted-foreground">
              {{ lineDetail(line) }}
            </span>
          </td>
          <td>{{ line.total }}</td>
        </tr>
        <tr :class="[ROW, '[&>td]:border-t [&>td]:border-border [&>td]:pt-3!']">
          <td>{{ $t(invoice.pricesIncludeVat === false && !invoice.smallBusiness ? 'portal.invoiceServiceTotalWithVat' : 'portal.invoiceServiceTotal') }}</td>
          <td>{{ invoice.totalGross }}</td>
        </tr>
        <tr v-if="invoice.deviation" :class="[ROW, '[&>td]:py-1! [&>td]:text-muted-foreground']">
          <td>{{ $t('portal.invoiceDeviation') }}</td>
          <td>{{ invoice.deviation }}</td>
        </tr>
        <template v-if="invoice.deposits.length">
          <tr v-for="deposit in invoice.deposits" :key="deposit.number" :class="[ROW, '[&>td]:py-1! [&>td]:text-muted-foreground']">
            <td>
              {{ $t('portal.invoiceDeduction', { title: deposit.title }) }}
              <span class="block text-small">{{ depositDetail(deposit) }}</span>
            </td>
            <td>−{{ deposit.gross }}</td>
          </tr>
          <tr v-if="!invoice.smallBusiness && invoice.depositsVat" :class="[ROW, '[&>td]:py-1! [&>td]:text-muted-foreground']">
            <td>{{ $t('portal.invoiceDepositsVat') }}</td>
            <td>{{ invoice.depositsVat }}</td>
          </tr>
          <tr :class="[ROW, '[&>td]:pt-2! [&>td]:font-semibold']">
            <td>{{ $t('portal.invoiceRemaining') }}</td>
            <td>{{ invoice.gross || invoice.summaryRows[invoice.summaryRows.length - 1]?.[1] }}</td>
          </tr>
        </template>
      </template>
      <tr v-else :class="ROW">
        <td>{{ invoice.description }}</td>
        <td>{{ invoice.summaryRows[invoice.summaryRows.length - 1]?.[1] }}</td>
      </tr>

      <tr
        v-for="(row, index) in invoice.summaryRows"
        :key="row[0]"
        :class="[
          ROW,
          index === 0 && '[&>td]:border-t [&>td]:border-border [&>td]:pt-3!',
          row[2]
            ? '[&>td]:pt-2! [&>td]:font-serif [&>td]:text-title!'
            : '[&>td]:py-1! [&>td]:text-muted-foreground',
        ]"
      >
        <td>{{ row[0] }}</td>
        <td>{{ row[1] }}</td>
      </tr>

      <tr v-if="invoice.vatNote">
        <td colspan="2" class="py-1 align-top text-small text-muted-foreground [overflow-wrap:anywhere]">{{ invoice.vatNote }}</td>
      </tr>
    </table>

    <table v-if="invoice.paymentLines.length" class="mt-8 w-full max-w-[420px] border-collapse">
      <tr>
        <td colspan="2" class="py-2 text-small font-semibold uppercase text-muted-foreground">
          {{ $t('portal.transferTitle') }}
        </td>
      </tr>
      <tr v-for="line in invoice.paymentLines" :key="line">
        <td colspan="2" class="py-1 align-top text-body text-muted-foreground [overflow-wrap:anywhere]">{{ line }}</td>
      </tr>
    </table>

    <div v-if="invoice.outro" class="mt-8 max-w-[62ch] text-body [overflow-wrap:anywhere] [&_p+*]:mt-4 [&_*+p]:mt-4 [&_ul]:list-disc [&_ul]:pl-4 [&_ol]:list-decimal [&_ol]:pl-4" v-html="invoice.outro" />
  </div>
</template>
