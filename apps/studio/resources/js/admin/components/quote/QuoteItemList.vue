<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { formatEuros } from '@/lib/money'
import { clientChooses, isCharged } from '@/lib/quoteTotals'

const props = defineProps<{ quote: App.Quotes.Data.QuoteData }>()

const { t } = useI18n()

type Row = {
  key: string
  title: string
  description: string | null
  amount: string
  muted: boolean
  charged: boolean
  mark: string | null
}

const chooses = computed(() => clientChooses(props.quote))
const accepted = computed(() => props.quote.status === 'accepted')

// Same position and hours as RenderQuotePdf::sliderRows(), so card and PDF list the time at one place.
const rows = computed<Row[]>(() => {
  const quote = props.quote
  const rows: Row[] = quote.items.map((item) => ({
    key: item.id,
    title: item.title,
    description: item.description,
    amount: item.isIncluded ? t('quotes.includedPrice') : formatEuros(item.netTotal),
    muted: item.isIncluded,
    charged: isCharged(item),
    mark: chooses.value && !accepted.value && item.selectable ? t(item.selected ? 'quotes.preselected' : 'quotes.pickable') : null,
  }))

  if (quote.hourlyRate !== null) {
    const hours = quote.hours ?? quote.minHours ?? 0

    rows.splice(Math.min(quote.timeSortOrder ?? 0, rows.length), 0, {
      key: 'time',
      title: quote.timeTitle ?? t('quotes.hoursCount', hours),
      description: quote.timeTitle === null ? null : t('quotes.hoursCount', hours),
      amount: accepted.value ? formatEuros(hours * quote.hourlyRate) : t('quotes.perHour', { amount: formatEuros(quote.hourlyRate) }),
      muted: false,
      charged: true,
      mark: null,
    })
  }

  return rows
})

const split = computed(() => chooses.value && accepted.value)
const booked = computed(() => (split.value ? rows.value.filter((row) => row.charged) : rows.value))
const notChosen = computed(() => (split.value ? rows.value.filter((row) => !row.charged) : []))
</script>

<template>
  <div>
    <div
      v-for="row in booked"
      :key="row.key"
      data-booked
      class="flex gap-2 py-2 text-small"
      :class="row.muted ? 'text-ink-2' : 'text-foreground'"
    >
      <span class="flex-1">
        {{ row.title }}<span v-if="row.mark" class="text-ink-2"> · {{ row.mark }}</span>
        <span v-if="row.description" class="mt-px block text-small text-ink-2">{{ row.description }}</span>
      </span>
      <span class="w-[110px] flex-none text-right font-semibold tabular-nums">{{ row.amount }}</span>
    </div>

    <section v-if="notChosen.length" class="mt-4 border-t border-rule pt-4">
      <h3 class="m-0 text-small font-semibold text-ink-2">{{ $t('quotes.notChosen') }}</h3>
      <div v-for="row in notChosen" :key="row.key" data-not-chosen class="flex gap-2 py-2 text-small text-ink-2">
        <span class="flex-1">
          {{ row.title }}
          <span v-if="row.description" class="mt-px block text-small">{{ row.description }}</span>
        </span>
        <span class="w-[110px] flex-none text-right tabular-nums">{{ row.amount }}</span>
      </div>
    </section>
  </div>
</template>
