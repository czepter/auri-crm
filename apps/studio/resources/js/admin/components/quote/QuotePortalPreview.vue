<script setup lang="ts">
import { computed } from 'vue'
import { formatEuros, formatPercent } from '@/lib/money'
import { clientChooses } from '@/lib/quoteChoice'
import PortalWrap from '@/portal/components/PortalWrap.vue'
import QuoteSlider from '@/portal/components/QuoteSlider.vue'
import { shortDate } from '@/portal/lib/dates'
import type { QuoteDraft, VatSettings } from './quotePayload'
import { calculationPayload } from './quotePayload'
import { calculateQuote, useQuoteCalculation, type QuoteCalculation } from '@/admin/lib/useQuoteFigures'

// Was ein Kunde unter seinem Teilen-Link sieht — siehe
// portal/pages/Quotes/Show.vue, dessen Kopf, Fuß und Statuszeile hier fehlen:
// die Vorschau steckt schon im Editor, sie hat weder eigene Navigation noch
// einen Entwurfsstatus, den der Kunde nie sieht.
const props = defineProps<{ quoteId: string; draft: QuoteDraft; projectName: string; vatSettings: VatSettings; initialCalculation?: QuoteCalculation }>()

const calculation = useQuoteCalculation(() => calculationPayload(props.draft), props.initialCalculation)
const quote = computed(() => calculation.value?.quote)

// QuoteData numbers unsaved positions draft-0, draft-1, as the calculation payload carries no id for them.
async function calculate(hours: number, items: string[]) {
  const payload = calculationPayload(props.draft)
  const chosen = new Set(items)

  return (await calculateQuote({
    ...payload,
    hours: hours || null,
    items: payload.items.map((item, index) => (item.selectable ? { ...item, selected: chosen.has(item.id ?? `draft-${index}`) } : item)),
  }))?.figures ?? null
}

// Vorschauzeilen und Entwurfszeilen stehen 1:1 nebeneinander.
function imageSrc(itemId: string) {
  const row = props.draft.rows[quote.value!.items.findIndex((item) => item.id === itemId)]

  return row.id
    ? `/angebote/${props.quoteId}/positionen/${row.id}/bild`
    : `/pakete/${row.packageId}/positionen/${row.packageItemId}/bild`
}

const ROW = '[&>td]:py-2 [&>td]:align-top [&>td]:text-body [&>td:first-child]:pr-4 [&>td:first-child]:[overflow-wrap:anywhere] [&>td:last-child]:text-right [&>td:last-child]:tabular-nums [&>td:last-child]:whitespace-nowrap'
</script>

<template>
  <div data-tokens data-theme="portal" class="bg-background text-body  text-foreground">
    <PortalWrap v-if="quote" class="py-8">
      <section>
        <p class="mb-4 text-small  font-semibold  uppercase text-muted-foreground">{{ projectName }}</p>
        <h1 class="font-serif text-display  font-normal ">
          {{ $t('portal.quoteTitle') }}
        </h1>
      </section>

      <div v-if="quote.intro" class="mt-8 max-w-[62ch] text-body  [&_p+*]:mt-4 [&_*+p]:mt-4 [&_ul]:list-disc [&_ul]:pl-4 [&_ol]:list-decimal [&_ol]:pl-4" v-html="quote.intro" />

      <QuoteSlider
        v-if="clientChooses(quote)"
        class="mt-8"
        :project="{ id: 'preview', name: projectName }"
        :quote="quote"
        :can-accept="false"
        :expired="false"
        :accepted-at="null"
        :showcase-count="0"
        :image-src="imageSrc"
        :calculate="calculate"
      />

      <div v-else class="mt-8 max-w-[680px] border-t border-border pt-8">
        <table class="w-full border-collapse">
          <tr v-for="item in quote.items" :key="item.id" :class="[ROW, (item.isIncluded || (item.selectable && !item.selected)) && '[&>td]:text-muted-foreground']">
            <td>
              <template v-if="item.selectable && !item.selected">{{ $t('quotes.optional') }}: </template>{{ item.title }}
              <div v-if="item.description" class="text-small  text-muted-foreground">
                {{ item.description }}
              </div>
            </td>
            <td>{{ item.isIncluded ? $t('quotes.includedPrice') : formatEuros(item.netTotal) }}</td>
          </tr>

          <tr :class="[ROW, '[&>td]:border-t [&>td]:border-border [&>td]:pt-3! [&>td]:font-semibold']">
            <td>{{ $t(quote.discountAmount ? 'quotes.subtotal' : quote.vatMode === 'standard' ? 'quotes.net' : 'quotes.total') }}</td>
            <td>{{ formatEuros(quote.net + quote.discountAmount) }}</td>
          </tr>
          <template v-if="quote.discountAmount">
            <tr :class="[ROW, '[&>td]:py-1! [&>td]:text-muted-foreground']">
              <td>{{ $t('quotes.discount') }}</td>
              <td>−{{ formatEuros(quote.discountAmount) }}</td>
            </tr>
            <tr :class="[ROW, '[&>td]:pt-2! [&>td]:font-serif [&>td]:text-heading!']">
              <td>{{ $t(quote.vatMode === 'standard' ? 'quotes.net' : 'quotes.total') }}</td>
              <td>{{ formatEuros(quote.net) }}</td>
            </tr>
          </template>

          <tr v-if="quote.vatMode === 'small_business' && quote.vatNote">
            <td colspan="2" class="py-1 align-top text-small text-muted-foreground [overflow-wrap:anywhere]">{{ quote.vatNote }}</td>
          </tr>
          <template v-else-if="quote.vatMode === 'standard'">
            <tr v-for="line in quote.vatLines" :key="line.rate" :class="[ROW, '[&>td]:py-1! [&>td]:text-muted-foreground']">
              <td>{{ $t('quotes.vat', { rate: formatPercent(line.rate) }) }}</td>
              <td>{{ formatEuros(line.vat) }}</td>
            </tr>
            <tr :class="[ROW, '[&>td]:pt-2! [&>td]:font-serif [&>td]:text-heading!']">
              <td>{{ $t('quotes.total') }}</td>
              <td>{{ formatEuros(quote.figures!.gross) }}</td>
            </tr>
          </template>
        </table>

        <table v-if="quote.figures!.stages.length" class="mt-8 w-full max-w-[420px] border-collapse">
          <caption class="pb-2 text-left text-small  font-semibold  uppercase text-muted-foreground">
            {{ $t('quotes.payment') }}
          </caption>
          <tr v-for="(stage, index) in quote.figures!.stages" :key="index" :class="[ROW, '[&>td]:text-muted-foreground']">
            <td>{{ stage.label }}</td>
            <td>{{ formatEuros(stage.amount) }}</td>
          </tr>
        </table>

        <div v-if="quote.outro" class="mt-8 max-w-[62ch] text-body  [&_p+*]:mt-4 [&_*+p]:mt-4 [&_ul]:list-disc [&_ul]:pl-4 [&_ol]:list-decimal [&_ol]:pl-4" v-html="quote.outro" />

        <p v-if="quote.validUntil" class="mt-8 text-small text-muted-foreground">
          {{ $t('quotes.validUntil') }} {{ shortDate(quote.validUntil) }}
        </p>
      </div>
    </PortalWrap>
  </div>
</template>
