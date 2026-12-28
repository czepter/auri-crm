<script setup lang="ts">
import { computed, watch } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { toast } from 'vue-sonner'
import { Button } from '@/ui/button'
import { DatePicker } from '@/ui/date-picker'
import { Field } from '@/ui/field'
import {
  SlideOver,
  SlideOverBody,
  SlideOverClose,
  SlideOverContent,
  SlideOverDescription,
  SlideOverFooter,
  SlideOverHeader,
  SlideOverTitle,
} from '@/ui/slide-over'
import { shortDate, todayIn } from '@/admin/lib/dates'
import { quoteTitle } from '@/admin/lib/quoteDisplay'
import { extendValidityPreset } from '@/admin/lib/quoteView'

const props = defineProps<{
  quote: App.Quotes.Data.QuoteData
  recipientName?: string | null
  returnFocusTo?: HTMLElement | null | (() => HTMLElement | null | undefined)
}>()

const open = defineModel<boolean>('open', { default: false })

const { t } = useI18n()
const page = usePage()

const today = computed(() => todayIn(page.props.studioTimezone))
const formId = computed(() => `extend-validity-${props.quote.id}`)

const form = useForm({
  valid_until: '',
  expected_valid_until: null as string | null,
})

watch(open, (isOpen) => {
  if (!isOpen) return
  form.valid_until = extendValidityPreset(props.quote, 14, today.value)
  form.expected_valid_until = props.quote.validUntil ? props.quote.validUntil.slice(0, 10) : null
  form.clearErrors()
})

const description = computed(() => {
  const title = quoteTitle(props.quote, t)

  return props.recipientName ? t('quotes.forRecipient', { title, name: props.recipientName }) : title
})

const currentValidity = computed(() =>
  props.quote.validUntil ? t('quotes.extendCurrent', { date: shortDate(`${props.quote.validUntil.slice(0, 10)}T12:00:00`) }) : null,
)

const PRESETS = [7, 14, 30] as const

function applyPreset(days: number) {
  form.valid_until = extendValidityPreset(props.quote, days, today.value)
  form.clearErrors('valid_until')
}

function submit() {
  form.patch(`/angebote/${props.quote.id}/gueltigkeit`, {
    preserveScroll: true,
    onSuccess: () => {
      open.value = false
      toast.success(t('quotes.extendSaved'))
    },
    onNetworkError: () => {
      form.setError('valid_until', t('common.savingError'))
      return false
    },
  })
}
</script>

<template>
  <SlideOver v-model:open="open">
    <SlideOverContent width="md" :return-focus-to="returnFocusTo">
      <SlideOverHeader>
        <SlideOverTitle>{{ $t('quotes.extendTitle') }}</SlideOverTitle>
        <SlideOverDescription>{{ description }}</SlideOverDescription>
      </SlideOverHeader>

      <SlideOverBody>
        <p v-if="currentValidity" class="m-0 text-small text-ink-2">
          {{ currentValidity }}
        </p>

        <form :id="formId" class="flex flex-col gap-4" @submit.prevent="submit">
          <Field v-slot="{ id }" :label="$t('quotes.extendNewDate')" :error="form.errors.valid_until">
            <DatePicker :id="id" v-model="form.valid_until" required />
          </Field>

          <div class="flex flex-wrap gap-2">
            <Button
              v-for="days in PRESETS"
              :key="days"
              type="button"
              variant="secondary"
              size="sm"
              @click="applyPreset(days)"
            >
              {{ $t('quotes.extendPresetDays', { count: days }) }}
            </Button>
          </div>
        </form>
      </SlideOverBody>

      <SlideOverFooter class="flex-wrap gap-4">
        <span class="text-small text-ink-2">{{ $t('quotes.extendNoMailHint') }}</span>
        <div class="ml-auto flex items-center gap-2 max-[640px]:w-full max-[640px]:justify-end">
          <SlideOverClose as-child>
            <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
          </SlideOverClose>
          <Button
            type="submit"
            :form="formId"
            :disabled="form.processing || !form.valid_until"
          >
            {{ $t('quotes.extendSave') }}
          </Button>
        </div>
      </SlideOverFooter>
    </SlideOverContent>
  </SlideOver>
</template>
