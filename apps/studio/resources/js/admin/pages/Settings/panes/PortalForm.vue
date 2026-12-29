<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { debounced } from '@/admin/lib/autosave'
import { Textarea } from '@/ui/textarea'
import { Checkbox } from '@/ui/checkbox'
import { Label } from '@/ui/label'
import { Field } from '@/ui/field'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { RadioGroup, RadioGroupItem } from '@/ui/radio-group'
import { SectionTabs } from '@/ui/section-tabs'
import { useI18n } from 'vue-i18n'

type WelcomeState = 'inquiry' | 'active' | 'done'

const props = defineProps<{
  settings: App.Settings.Data.PortalSettingsData
  welcomeState: WelcomeState
}>()

const emit = defineEmits<{
  saved: []
  'update:welcomeState': [value: WelcomeState]
}>()

const { t } = useI18n()

const STATES = ['inquiry', 'active', 'done'] as const

const form = useForm({
  portal_maintenance_enabled: props.settings.maintenanceEnabled,
  portal_maintenance_message: props.settings.maintenanceMessage ?? '',
  portal_accept_quotes_enabled: props.settings.acceptQuotesEnabled,
  portal_payment_status_enabled: props.settings.paymentStatusEnabled,
  portal_invoice_link_days: props.settings.invoiceLinkDays,
  portal_offers_enabled: props.settings.offersEnabled,
  portal_messaging_mode: props.settings.messagingMode,
  portal_welcome_inquiry: props.settings.welcomeInquiry ?? '',
  portal_welcome_active: props.settings.welcomeActive ?? '',
  portal_welcome_done: props.settings.welcomeDone ?? '',
})

const maintenanceOpen = ref(props.settings.maintenanceEnabled)

const CAPABILITIES = [
  {
    field: 'portal_accept_quotes_enabled',
    label: 'portalSettings.acceptQuotesEnabledLabel',
    desc: 'portalSettings.acceptQuotesEnabledDesc',
  },
  {
    field: 'portal_payment_status_enabled',
    label: 'portalSettings.paymentStatusEnabledLabel',
    desc: 'portalSettings.paymentStatusEnabledDesc',
  },
  {
    field: 'portal_offers_enabled',
    label: 'portalSettings.offersEnabledLabel',
    desc: 'portalSettings.offersEnabledDesc',
  },
] as const

const welcomeTabs = computed(() =>
  STATES.map((state) => ({
    key: state,
    label: t(`portalSettings.welcomeState.${state}`),
    controls: `welcome-panel-${state}`,
  })),
)

const activeState = computed<WelcomeState>({
  get: () => props.welcomeState,
  set: (value) => emit('update:welcomeState', value),
})

function submit() {
  form
    .transform((data) => ({
      ...data,
      portal_maintenance_message: data.portal_maintenance_message || null,
      portal_welcome_inquiry: data.portal_welcome_inquiry || null,
      portal_welcome_active: data.portal_welcome_active || null,
      portal_welcome_done: data.portal_welcome_done || null,
    }))
    .patch('/einstellungen/portal', { preserveScroll: true, onSuccess: () => emit('saved') })
}

const autosave = debounced(() => form.isDirty && !form.processing && submit(), 800)

watch(() => STATES.map((state) => form[`portal_welcome_${state}`]), autosave)

defineExpose({ form, submit })
</script>

<template>
  <form id="portal-settings-form" class="flex flex-col gap-4" @submit.prevent="submit">
    <section class="surface-card rounded-[var(--r-lg)] p-6 max-[640px]:p-4">
      <div class="mb-4 flex flex-wrap items-baseline justify-between gap-2">
        <h2 class="text-body font-semibold">{{ $t('portalSettings.capabilitiesSection') }}</h2>
        <span class="text-small text-muted-foreground">{{ $t('portalSettings.perContactHint') }}</span>
      </div>

      <div>
        <div
          v-for="capability in CAPABILITIES"
          :key="capability.field"
          class="border-t border-border py-3 first:border-t-0"
        >
          <div class="flex items-start gap-4">
            <Checkbox :id="`cb-${capability.field}`" v-model="form[capability.field]" class="mt-1" />
            <div class="min-w-0 flex-1">
              <Label variant="inline" :for="`cb-${capability.field}`" class="block font-semibold text-foreground">
                {{ $t(capability.label) }}
              </Label>
              <p class="mt-1 text-small text-muted-foreground">{{ $t(capability.desc) }}</p>
            </div>
          </div>

          <Field
            v-if="capability.field === 'portal_payment_status_enabled' && form.portal_payment_status_enabled"
            id="d-invoice-link-days"
            class="mt-4 ml-8 max-w-[240px]"
            :label="$t('portalSettings.invoiceLinkDaysLabel')"
            :error="form.errors.portal_invoice_link_days"
          >
            <InputGroup>
              <InputGroupInput
                id="d-invoice-link-days"
                v-model.number="form.portal_invoice_link_days"
                class="tabular-nums"
                type="number"
                min="1"
                max="365"
              />
              <InputGroupAddon align="inline-end">{{ $t('common.unitDays') }}</InputGroupAddon>
            </InputGroup>
          </Field>
        </div>
      </div>

      <div class="mt-2 border-t border-border pt-4">
        <fieldset class="border-0 p-0">
          <legend class="mb-2 text-body font-semibold text-foreground">{{ $t('portalSettings.messagingLabel') }}</legend>
          <RadioGroup v-model="form.portal_messaging_mode" class="flex-row flex-wrap gap-6">
            <div v-for="mode in ['off', 'booking', 'any']" :key="mode" class="flex min-h-8 items-center gap-2">
              <RadioGroupItem :id="`rb-messaging-${mode}`" :value="mode" />
              <Label variant="inline" :for="`rb-messaging-${mode}`">
                {{ $t(`portalSettings.messagingMode.${mode}`) }}
              </Label>
            </div>
          </RadioGroup>
        </fieldset>
      </div>
    </section>

    <section class="surface-card rounded-[var(--r-lg)] p-6 max-[640px]:p-4">
      <h2 class="mb-4 text-body font-semibold">{{ $t('portalSettings.welcomeSection') }}</h2>

      <SectionTabs
        v-model="activeState"
        :tabs="welcomeTabs"
        :aria-label="$t('portalSettings.welcomeTabsLabel')"
        class="mb-4"
      />

      <div :id="`welcome-panel-${activeState}`" role="tabpanel">
        <Field :id="`ta-welcome-${activeState}`" :label="$t('portalSettings.welcomeLabel')">
          <Textarea
            :id="`ta-welcome-${activeState}`"
            v-model="form[`portal_welcome_${activeState}`]"
            rows="3"
          />
        </Field>
      </div>
    </section>

    <div v-if="!maintenanceOpen && !form.portal_maintenance_enabled">
      <button
        type="button"
        class="min-h-10 cursor-pointer border-0 bg-transparent p-0 text-left text-small font-semibold text-destructive underline-offset-4 hover:underline max-[640px]:min-h-11"
        @click="maintenanceOpen = true"
      >
        {{ $t('portalSettings.maintenanceCloseLink') }}
      </button>
    </div>

    <section v-else class="surface-card rounded-[var(--r-lg)] p-6 max-[640px]:p-4">
      <h2 class="mb-4 text-body font-semibold">{{ $t('portalSettings.maintenanceSection') }}</h2>
      <div class="flex items-center gap-2">
        <Checkbox id="cb-portal-maintenance-enabled" v-model="form.portal_maintenance_enabled" />
        <Label variant="inline" for="cb-portal-maintenance-enabled">{{ $t('portalSettings.maintenanceEnabledLabel') }}</Label>
      </div>
      <div v-if="form.portal_maintenance_enabled" class="mt-4">
        <Field :error="form.errors.portal_maintenance_message" v-slot="{ id }">
          <Label :for="id">{{ $t('portalSettings.maintenanceMessageLabel') }} <em>{{ $t('settings.optional') }}</em></Label>
          <Textarea :id v-model="form.portal_maintenance_message" rows="3" />
        </Field>
      </div>
    </section>
  </form>
</template>
