<script setup lang="ts">
import type { TaxCategory } from '@/lib/taxCategory'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'

const model = defineModel<TaxCategory>({ required: true })
const props = defineProps<{ id?: string }>()
</script>

<template>
  <Select :model-value="model" @update:model-value="(value) => (model = String(value) as TaxCategory)">
    <SelectTrigger :id="props.id">
      <SelectValue />
    </SelectTrigger>
    <SelectContent>
      <SelectItem value="standard">{{ $t('quotes.taxStandard') }}</SelectItem>
      <SelectItem value="reduced">{{ $t('quotes.taxReduced') }}</SelectItem>
      <SelectItem value="zero">0 %</SelectItem>
    </SelectContent>
  </Select>
</template>
