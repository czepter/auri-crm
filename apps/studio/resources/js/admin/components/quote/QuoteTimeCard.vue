<script setup lang="ts">
import { computed, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import type { SliderDraft } from './quotePayload'
import { eurosToCents } from '@/lib/money'
import { Input } from '@/ui/input'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { Label } from '@/ui/label'
import { Textarea } from '@/ui/textarea'

const timeTitle = defineModel<string | null>('timeTitle', { required: true })
const timeDescription = defineModel<string | null>('timeDescription', { required: true })
const slider = defineModel<SliderDraft>('slider', { required: true })
const props = defineProps<{ errors?: Record<string, string | undefined> }>()
const emit = defineEmits<{ change: [] }>()
const { t } = useI18n()

const uid = useId()

function numberField(key: 'minHours' | 'maxHours' | 'hours' | 'imagesPerHour') {
  return computed({
    get: () => slider.value[key] ?? '',
    set: (value: string) => (slider.value[key] = value === '' ? null : Number(value)),
  })
}

const minHours = numberField('minHours')
const maxHours = numberField('maxHours')
const hours = numberField('hours')
const imagesPerHour = numberField('imagesPerHour')

const titleField = computed({ get: () => timeTitle.value ?? '', set: (value: string) => (timeTitle.value = value === '' ? null : value) })
const descriptionField = computed({
  get: () => timeDescription.value ?? '',
  set: (value: string) => (timeDescription.value = value === '' ? null : value),
})

const parsedRate = computed(() => eurosToCents(slider.value.hourlyRate))
const rateError = computed(() => {
  if (parsedRate.value !== null && Number.isNaN(parsedRate.value)) {
    return t('common.invalid.amount')
  }

  if (slider.value.hourlyRate.trim() !== '' && (parsedRate.value ?? 0) <= 0) {
    return t('quotes.rateInvalid')
  }

  return props.errors?.hourly_rate
})
const minHoursInvalid = computed(() => slider.value.minHours !== null && slider.value.minHours < 1)
const maxBelowMin = computed(
  () => slider.value.minHours !== null && slider.value.maxHours !== null && slider.value.maxHours < slider.value.minHours,
)
const hoursOutOfRange = computed(
  () =>
    slider.value.hours !== null &&
    slider.value.minHours !== null &&
    slider.value.maxHours !== null &&
    (slider.value.hours < slider.value.minHours || slider.value.hours > slider.value.maxHours),
)
const imagesPerHourInvalid = computed(() => slider.value.imagesPerHour !== null && slider.value.imagesPerHour < 1)
</script>

<template>
  <div class="flex flex-col gap-4">
    <div class="flex min-w-0 flex-col gap-2">
      <Label :for="`time-title-${uid}`">{{ $t('quotes.timeTitle') }}</Label>
      <Input :id="`time-title-${uid}`" v-model="titleField" type="text" @blur="emit('change')" />
    </div>

    <div class="flex min-w-0 flex-col gap-2">
      <Label :for="`time-description-${uid}`">{{ $t('quotes.timeDescription') }}</Label>
      <Textarea :id="`time-description-${uid}`" v-model="descriptionField" rows="2" @blur="emit('change')" />
    </div>

    <div class="grid grid-cols-5 gap-4">
      <div class="flex min-w-0 flex-col gap-2">
        <Label :for="`time-rate-${uid}`">{{ $t('quotes.hourlyRate') }}</Label>
        <InputGroup>
          <InputGroupInput :id="`time-rate-${uid}`" v-model="slider.hourlyRate" class="tabular-nums" type="text" inputmode="decimal" :aria-invalid="!!rateError || undefined" @blur="emit('change')" />
          <InputGroupAddon align="inline-end">€</InputGroupAddon>
        </InputGroup>
        <p v-if="rateError" role="alert" class="text-small text-destructive">{{ rateError }}</p>
      </div>
      <div class="flex min-w-0 flex-col gap-2">
        <Label :for="`time-min-${uid}`">{{ $t('quotes.minHours') }}</Label>
        <InputGroup>
          <InputGroupInput :id="`time-min-${uid}`" v-model="minHours" class="tabular-nums" type="number" min="0" @blur="emit('change')" />
          <InputGroupAddon align="inline-end">{{ $t('quotes.hours') }}</InputGroupAddon>
        </InputGroup>
        <p v-if="minHoursInvalid" class="text-small text-destructive">{{ $t('quotes.minHoursInvalid') }}</p>
      </div>
      <div class="flex min-w-0 flex-col gap-2">
        <Label :for="`time-max-${uid}`">{{ $t('quotes.maxHours') }}</Label>
        <InputGroup>
          <InputGroupInput :id="`time-max-${uid}`" v-model="maxHours" class="tabular-nums" type="number" min="0" @blur="emit('change')" />
          <InputGroupAddon align="inline-end">{{ $t('quotes.hours') }}</InputGroupAddon>
        </InputGroup>
        <p v-if="maxBelowMin" class="text-small text-destructive">{{ $t('quotes.maxBelowMin') }}</p>
      </div>
      <div class="flex min-w-0 flex-col gap-2">
        <Label :for="`time-hours-${uid}`">{{ $t('quotes.spanPreselected') }}</Label>
        <InputGroup>
          <InputGroupInput :id="`time-hours-${uid}`" v-model="hours" class="tabular-nums" type="number" min="0" @blur="emit('change')" />
          <InputGroupAddon align="inline-end">{{ $t('quotes.hours') }}</InputGroupAddon>
        </InputGroup>
        <p v-if="hoursOutOfRange" class="text-small text-destructive">{{ $t('quotes.hoursOutOfRange') }}</p>
      </div>
      <div class="flex min-w-0 flex-col gap-2">
        <Label :for="`time-images-${uid}`">{{ $t('quotes.imagesPerHour') }}</Label>
        <InputGroup>
          <InputGroupInput :id="`time-images-${uid}`" v-model="imagesPerHour" class="tabular-nums" type="number" min="0" @blur="emit('change')" />
          <InputGroupAddon align="inline-end">{{ $t('quotes.imagesUnit') }}</InputGroupAddon>
        </InputGroup>
        <p v-if="imagesPerHourInvalid" class="text-small text-destructive">{{ $t('quotes.imagesPerHourInvalid') }}</p>
      </div>
    </div>
  </div>
</template>
