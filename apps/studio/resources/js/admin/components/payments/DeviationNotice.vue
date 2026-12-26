<script setup lang="ts">
import { router } from '@inertiajs/vue3'
import { Alert, AlertDescription } from '@/ui/alert'
import { Button } from '@/ui/button'
import { deviationText } from './deviation'

defineProps<{ rows: Pick<App.Payments.Data.PaymentInstallmentData, 'id' | 'deviation'>[] }>()
</script>

<template>
  <template v-for="row in rows" :key="row.id">
    <Alert v-if="row.deviation?.invoiceId" class="mt-4 flex flex-wrap items-center gap-4 border-0 bg-[var(--due-bg)] px-4 py-4">
      <AlertDescription class="min-w-0 flex-1 text-small text-ink-2">{{ deviationText($t, row.deviation) }}</AlertDescription>
      <Button variant="outline" type="button" @click="router.post(`/rechnungen/${row.deviation.invoiceId}/abweichung`, {}, { preserveScroll: true })">
        {{ $t('payments.deviationConfirm') }}
      </Button>
    </Alert>
  </template>
</template>
