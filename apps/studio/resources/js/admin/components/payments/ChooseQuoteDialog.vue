<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { Button } from '@/ui/button'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/ui/dialog'
import { RadioGroup, RadioGroupItem } from '@/ui/radio-group'
import { formatEuros } from '@/lib/money'

const props = defineProps<{
  projectId: string
  offers: App.Payments.Data.QuoteOfferData[]
  installments: App.Payments.Data.PaymentInstallmentData[]
}>()

const open = ref(false)
const chosen = ref('')
const offer = computed(() => props.offers.find((candidate) => candidate.id === chosen.value))

watch(open, () => (chosen.value = ''))

function add() {
  router.post(`/auftraege/${props.projectId}/angebote/${chosen.value}/raten`, {}, { preserveScroll: true })
  open.value = false
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogTrigger as-child>
      <Button variant="secondary" type="button">{{ $t('quotePayments.add') }}</Button>
    </DialogTrigger>

    <DialogContent>
      <DialogHeader>
        <DialogTitle>{{ $t('quotePayments.add') }}</DialogTitle>
      </DialogHeader>

      <DialogBody>
        <div class="grid grid-cols-2 gap-6 max-sm:grid-cols-1">
          <RadioGroup v-model="chosen" class="content-start gap-2">
            <label v-for="candidate in offers" :key="candidate.id" class="flex min-w-0 items-center gap-2 text-small">
              <RadioGroupItem :value="candidate.id" class="shrink-0" />
              <span class="min-w-0 flex-1 [overflow-wrap:anywhere]">{{ $t('quotePayments.quote', { number: candidate.number }) }}</span>
              <span class="shrink-0 tabular-nums">{{ formatEuros(candidate.open) }}</span>
            </label>
          </RadioGroup>

          <div class="flex flex-col gap-2 text-small text-ink-2">
            <div v-for="installment in installments" :key="installment.id" class="flex gap-2">
              <span class="min-w-0 flex-1 [overflow-wrap:anywhere]">{{ installment.label }}</span>
              <span class="shrink-0 tabular-nums">{{ formatEuros(installment.amount) }}</span>
            </div>
          </div>
        </div>
        <p v-if="offer?.invoiced" class="mt-4 mb-0 text-small [overflow-wrap:anywhere]">{{ $t('quotePayments.billed', { number: offer.number, billed: formatEuros(offer.billed), open: formatEuros(offer.open) }) }}</p>
      </DialogBody>

      <DialogFooter>
        <Button class="ml-auto max-sm:h-11" type="button" :disabled="!offer" @click="add">{{ $t('quotePayments.add') }}</Button>
        <DialogClose as-child>
          <Button class="max-sm:h-11" variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
        </DialogClose>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
