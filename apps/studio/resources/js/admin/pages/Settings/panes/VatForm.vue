<script setup lang="ts">
import FormSection from '@/ui/page/FormSection.vue'
import { Link, useForm } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { computed } from 'vue'
import { basisPointsToPercent, formatEuros, formatPercent, percentToBasisPoints } from '@/lib/money'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { Textarea } from '@/ui/textarea'
import { Input } from '@/ui/input'
import { Checkbox } from '@/ui/checkbox'
import { RadioGroup, RadioGroupItem } from '@/ui/radio-group'
import { Label } from '@/ui/label'
import { Field } from '@/ui/field'
import { Switch } from '@/ui/switch'
import { shortDate } from '@/admin/lib/dates'

type PlannedRate = { category: 'standard' | 'reduced'; rate: number; validFrom: string }

const props = defineProps<{ settings: App.Settings.Data.StudioSettingsData; untaxed?: { id: string; number: string }[]; inexactNetPrices?: { title: string; price: number }[]; reducedRate?: number; plannedRates?: PlannedRate[] }>()
const emit = defineEmits<{ saved: [] }>()
const { t } = useI18n()

const form = useForm({
  vat_mode: props.settings.vatMode,
  vat_rate: basisPointsToPercent(props.settings.vatRate),
  vat_rate_reduced: props.reducedRate === undefined ? '' : basisPointsToPercent(props.reducedRate),
  vat_note: props.settings.vatNote ?? '',
  zero_rate_note: props.settings.zeroRateNote ?? '',
  vat_valid_from: '',
  vat_limit_exceeded: false,
  prices_include_vat: props.settings.pricesIncludeVat,
})

const midYearSwitch = computed(() => props.settings.vatMode === 'small_business'
  && form.vat_mode === 'standard'
  && form.vat_valid_from !== ''
  && !form.vat_valid_from.endsWith('-01-01'))

const rateFields = computed(() => [
  { category: 'standard', id: 'v-satz', name: 'vat_rate' as const, label: 'settings.vatRateLabel' },
  ...(props.reducedRate === undefined ? [] : [{ category: 'reduced', id: 'v-satz-reduced', name: 'vat_rate_reduced' as const, label: 'settings.vatRateReducedLabel' }]),
])

function submit() {
  const rate = percentToBasisPoints(form.vat_rate)

  if (form.vat_mode === 'standard' && (rate === null || Number.isNaN(rate))) {
    form.setError('vat_rate', t('common.invalid.percent'))
    return
  }

  const reduced = props.reducedRate === undefined ? undefined : percentToBasisPoints(form.vat_rate_reduced)

  if (form.vat_mode === 'standard' && reduced !== undefined && (reduced === null || Number.isNaN(reduced))) {
    form.setError('vat_rate_reduced', t('common.invalid.percent'))
    return
  }

  form.clearErrors('vat_rate', 'vat_rate_reduced')

  form
    .transform((data) => ({
      vat_mode: data.vat_mode,
      vat_rate: rate !== null && Number.isNaN(rate) ? null : rate,
      vat_rate_reduced: reduced === null || Number.isNaN(reduced) ? undefined : reduced,
      vat_note: data.vat_note || null,
      zero_rate_note: data.zero_rate_note || null,
      vat_valid_from: data.vat_valid_from || null,
      vat_limit_exceeded: midYearSwitch.value && data.vat_limit_exceeded,
      prices_include_vat: data.prices_include_vat,
    }))
    .patch('/einstellungen/ust', { preserveScroll: true, onSuccess: () => emit('saved') })
}

defineExpose({ form, submit })
</script>

<template>
  <form id="vat-form" @submit.prevent="submit">
    <FormSection :title="$t('settings.vatModeLabel')">
      <div class="flex flex-col gap-4">
        <Field :error="form.errors.vat_mode">
          <RadioGroup
            name="vatmode"
            :model-value="form.vat_mode"
            @update:model-value="(value) => (form.vat_mode = String(value))"
          >
            <div class="flex items-center gap-2">
              <RadioGroupItem id="vat-standard" value="standard" />
              <Label variant="inline" for="vat-standard">{{ $t('settings.vatModeStandard') }}</Label>
            </div>
            <div class="flex items-center gap-2">
              <RadioGroupItem id="vat-small-business" value="small_business" />
              <Label variant="inline" for="vat-small-business">{{ $t('settings.vatModeSmallBusiness') }}</Label>
            </div>
          </RadioGroup>
        </Field>
        <p v-if="settings.taxedFrom" class="text-body">{{ $t('settings.taxedFrom', { date: shortDate(settings.taxedFrom, 'UTC') }) }}</p>
        <div v-if="form.vat_mode === 'standard'" class="flex flex-wrap gap-4">
          <div v-for="field in rateFields" :key="field.category" class="flex max-w-[160px] flex-col gap-2">
            <Field :id="field.id" :label="$t(field.label)" :error="form.errors[field.name]">
              <InputGroup>
                <InputGroupInput :id="field.id" v-model="form[field.name]" class="tabular-nums" type="text" inputmode="decimal" />
                <InputGroupAddon align="inline-end">%</InputGroupAddon>
              </InputGroup>
            </Field>
            <p v-for="planned in plannedRates?.filter((row) => row.category === field.category)" :key="planned.validFrom" class="m-0 text-small text-ink-2 tabular-nums">
              {{ $t('settings.plannedRate', { rate: formatPercent(planned.rate), date: shortDate(planned.validFrom, 'UTC') }) }}
            </p>
          </div>
          <Field v-slot="{ id }" class="max-w-[160px]" :label="$t('settings.vatValidFrom')" :error="form.errors.vat_valid_from">
            <Input :id="id" v-model="form.vat_valid_from" lang="de" type="date" />
          </Field>
        </div>
        <template v-if="form.vat_mode === 'standard'">
          <div class="flex items-center gap-2">
            <Switch id="prices-include-vat" v-model="form.prices_include_vat" />
            <Label variant="inline" for="prices-include-vat">{{ $t('settings.pricesIncludeVat') }}</Label>
          </div>
          <ul v-if="!form.prices_include_vat && inexactNetPrices?.length" class="text-small text-ink-2">
            <li v-for="(row, index) in inexactNetPrices" :key="index" class="tabular-nums">{{ row.title }} · {{ formatEuros(row.price) }}</li>
          </ul>
        </template>
        <Field v-if="midYearSwitch" :error="form.errors.vat_limit_exceeded">
          <div class="flex items-center gap-2">
            <Checkbox id="vat-limit" v-model="form.vat_limit_exceeded" />
            <Label variant="inline" for="vat-limit">{{ $t('settings.vatLimitExceeded') }}</Label>
          </div>
        </Field>
        <Field v-if="form.vat_mode === 'standard'" v-slot="{ id }" :label="$t('settings.zeroRateNote')" :error="form.errors.zero_rate_note">
          <Textarea :id="id" v-model="form.zero_rate_note" rows="3" />
        </Field>
      </div>
    </FormSection>

    <FormSection v-if="untaxed?.length" :title="$t('settings.untaxedSinceSwitch')">
      <div class="flex flex-wrap gap-4">
        <Link v-for="invoice in untaxed" :key="invoice.id" class="text-ring underline" :href="`/rechnungen/${invoice.id}`">{{ invoice.number }}</Link>
      </div>
    </FormSection>

    <template v-if="form.vat_mode === 'small_business'">
    <FormSection :title="$t('settings.vatNoteLabel')">
      <div>
        <Field :error="form.errors.vat_note" v-slot="{ id }">
          <Label :for="id">{{ $t('settings.vatNoteFieldLabel') }} <em>{{ $t('settings.optional') }}</em></Label>
          <Textarea :id v-model="form.vat_note" rows="3" />
        </Field>
      </div>
    </FormSection>

    <FormSection :title="$t('settings.vatPreviewLabel')">
      <div class="relative block cursor-default rounded-lg border border-border p-2">
        <div class="mb-4 flex items-center justify-between"><span class="mb-1 text-small  font-semibold text-faint">{{ $t('settings.vatPreviewKicker') }}</span></div>
        <p v-if="form.vat_note" style="margin: 0; font:400 var(--text-small)/var(--text-small--line-height) var(--font); color: var(--ink)">
          {{ form.vat_note }}
        </p>
        <p v-else class="m-0 text-small  text-faint">{{ $t('settings.vatPreviewEmpty') }}</p>
      </div>
    </FormSection>
    </template>
  </form>
</template>
