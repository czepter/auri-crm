<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { parseDiscount } from '@/lib/money'
import { InputGroup, InputGroupInput } from '@/ui/input-group'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'

// parseDiscount liest "10 %" als Prozent und alles andere als Euro.
const model = defineModel<string>({ required: true })
const props = defineProps<{ disabled?: boolean; error?: string }>()
const emit = defineEmits<{ change: [] }>()
const { t } = useI18n()

const unit = ref(model.value.trim().endsWith('%') ? '%' : '€')
const amount = ref(model.value.replace('%', '').trim())

watch(model, (value) => {
  const nextUnit = value.trim().endsWith('%') ? '%' : '€'
  const nextAmount = value.replace('%', '').trim()
  if (nextUnit !== unit.value) unit.value = nextUnit
  if (nextAmount !== amount.value) amount.value = nextAmount
})

const errorMessage = computed(() => {
  if (Number.isNaN(parseDiscount(model.value).value)) {
    return t('common.invalid.discount')
  }

  return props.error
})

function sync() {
  const value = String(amount.value).trim()
  model.value = value === '' ? '' : unit.value === '%' ? `${value} %` : value
}

function setUnit(value: unknown) {
  unit.value = String(value)
  sync()
  emit('change')
}
</script>

<template>
  <div class="flex flex-col gap-1">
    <InputGroup>
      <InputGroupInput
        v-model="amount"
        :aria-label="$t('quotes.discount')"
        class="text-right tabular-nums"
        type="text"
        inputmode="decimal"
        :disabled="disabled"
        :aria-invalid="!!errorMessage || undefined"
        @update:model-value="sync"
        @blur="emit('change')"
      />
      <Select :model-value="unit" :disabled="disabled" @update:model-value="setUnit">
        <SelectTrigger size="sm" :aria-label="$t('quotes.discountUnit')" class="w-auto gap-1 border-0 bg-transparent pr-3">
          <SelectValue />
        </SelectTrigger>
        <SelectContent align="end" class="w-auto min-w-16">
          <SelectItem value="€">€</SelectItem>
          <SelectItem value="%">%</SelectItem>
        </SelectContent>
      </Select>
    </InputGroup>
    <p v-if="errorMessage" role="alert" class="m-0 text-small text-destructive">{{ errorMessage }}</p>
  </div>
</template>
