<script setup lang="ts">
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { AlertDialog, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { Button } from '@/ui/button'
import { formatEuros } from '@/lib/money'

const props = defineProps<{ projectId: string; offer: App.Payments.Data.QuoteOfferData }>()

const confirming = ref(false)

function add() {
  confirming.value = false
  router.post(`/auftraege/${props.projectId}/angebote/${props.offer.id}/raten`, {}, { preserveScroll: true })
}
</script>

<template>
  <Button variant="secondary" type="button" @click="offer.invoiced ? (confirming = true) : add()">{{ $t('quotePayments.add') }}</Button>

  <AlertDialog v-model:open="confirming">
    <AlertDialogContent>
      <AlertDialogHeader>
        <AlertDialogTitle>{{ $t('quotePayments.add') }}</AlertDialogTitle>
        <AlertDialogDescription class="[overflow-wrap:anywhere]">{{ $t('quotePayments.billed', { number: offer.number, billed: formatEuros(offer.billed), open: formatEuros(offer.open) }) }}</AlertDialogDescription>
      </AlertDialogHeader>
      <AlertDialogFooter>
        <Button type="button" @click="add">{{ $t('quotePayments.add') }}</Button>
        <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
      </AlertDialogFooter>
    </AlertDialogContent>
  </AlertDialog>
</template>
