<script setup lang="ts">
import { router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { Alert, AlertDescription } from '@/ui/alert'
import { Button } from '@/ui/button'
import { formatEuros } from '@/lib/money'
import AddRatesButton from './AddRatesButton.vue'
import ChooseQuoteDialog from './ChooseQuoteDialog.vue'

const props = defineProps<{ plan: App.Payments.Data.PaymentPlanData; projectId: string; canManage: boolean }>()
const { t } = useI18n()

function text(hint: App.Payments.Data.QuotePaymentHintData) {
  const named = { number: hint.number, amount: formatEuros(hint.amount ?? 0) }

  if (!props.plan.settledOn) return hint.quoteId ? t('quotePayments.missing', named) : t('quotePayments.unclear')
  if (hint.quoteId) return t('quotePayments.settled', named)

  return [t('quotePayments.settledUnclear'), hint.timeByHand ? t('quotePayments.timeByHand') : null, t('quotePayments.nothingOpen')].filter(Boolean).join(' ')
}

const offerFor = (quoteId: string) => props.plan.offers.find((offer) => offer.id === quoteId)

function waive(quoteId: string | null) {
  router.post(`/auftraege/${props.projectId}/${quoteId ? `angebote/${quoteId}` : 'zahlungen'}/nicht-noetig`, {}, { preserveScroll: true })
}

function waiveRemaining(quoteId: string) {
  router.post(`/auftraege/${props.projectId}/angebote/${quoteId}/raten-erledigen`, {}, { preserveScroll: true })
}
</script>

<template>
  <Alert v-for="hint in plan.hints" :key="hint.quoteId ?? 'unclear'" class="mb-4 flex flex-wrap items-center gap-4 border-0 bg-[var(--due-bg)] px-4 py-4">
    <AlertDescription class="min-w-0 flex-1 basis-64 text-small text-foreground">{{ text(hint) }}</AlertDescription>
    <div v-if="canManage" class="ml-auto flex flex-none items-center gap-2">
      <AddRatesButton v-if="hint.quoteId && offerFor(hint.quoteId)" :project-id="projectId" :offer="offerFor(hint.quoteId)!" />
      <ChooseQuoteDialog v-else-if="!hint.quoteId && plan.offers.length" :project-id="projectId" :offers="plan.offers" :installments="plan.installments" />
      <Button variant="ghost" type="button" @click="waive(hint.quoteId)">{{ $t('quotePayments.waive') }}</Button>
    </div>
  </Alert>

  <Alert v-for="item in plan.waivableQuotes ?? []" :key="`waive-${item.quoteId}`" class="mb-4 flex flex-wrap items-center gap-4 border-0 bg-[var(--due-bg)] px-4 py-4">
    <AlertDescription class="min-w-0 flex-1 basis-64 text-small text-foreground [overflow-wrap:anywhere]">
      {{ $t('quotePayments.waiveRatesPrompt', { number: item.number, amount: formatEuros(item.amount) }) }}
    </AlertDescription>
    <div v-if="canManage" class="ml-auto flex flex-none items-center gap-2">
      <Button variant="secondary" type="button" class="max-sm:h-11" @click="waiveRemaining(item.quoteId)">{{ $t('quotePayments.waiveRates') }}</Button>
    </div>
  </Alert>
</template>
