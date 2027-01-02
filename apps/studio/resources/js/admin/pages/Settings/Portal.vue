<script setup lang="ts">
import { computed, ref } from 'vue'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import FormShell from '@/ui/page/FormShell.vue'
import SettingsNav from '@/admin/components/settings/SettingsNav.vue'
import PortalForm from './panes/PortalForm.vue'
import { Button } from '@/ui/button'
import { SectionTabs } from '@/ui/section-tabs'
import { useI18n } from 'vue-i18n'
import { onKeyStroke, refDebounced } from '@vueuse/core'
import { Eye, Maximize2, Monitor, Smartphone, X } from 'lucide-vue-next'
import { saveState } from '@/admin/lib/autosave'

const props = defineProps<{
  settings: App.Settings.Data.PortalSettingsData
  branding: App.Settings.Data.StudioSettingsData
}>()

const { t } = useI18n()

const formRef = ref<InstanceType<typeof PortalForm>>()

const state = ref<'inquiry' | 'active' | 'done'>('inquiry')
const register = ref<'formal' | 'informal'>(props.settings.clientRegister === 'informal' ? 'informal' : 'formal')

const source = computed(() => {
  const form = formRef.value?.form
  const query = new URLSearchParams({ zustand: state.value, anrede: register.value })

  if (form) {
    query.set('text', form[`portal_welcome_${state.value}`])
    query.set('leistungen', form.portal_offers_enabled ? '1' : '0')
    query.set('geschlossen', form.portal_maintenance_enabled ? '1' : '0')
    query.set('hinweis', form.portal_maintenance_message)
  }

  return `/einstellungen/portal/vorschau?${query}`
})

const src = refDebounced(source, 400)

const stateTabs = computed(() =>
  (['inquiry', 'active', 'done'] as const).map((value) => ({
    key: value,
    label: t(`portalSettings.welcomeState.${value}`),
  })),
)

const DEVICES = {
  desktop: { width: null as number | null, expanded: 1180, icon: Monitor },
  mobile: { width: 390, expanded: 390, icon: Smartphone },
}

const device = ref<keyof typeof DEVICES>('mobile')
const expanded = ref(false)

onKeyStroke('Escape', () => (expanded.value = false))

const expandedWidth = computed(() => {
  const size = DEVICES[device.value].expanded
  return size === null ? '100%' : `${size}px`
})

const isClosed = computed(() =>
  formRef.value ? formRef.value.form.portal_maintenance_enabled : props.settings.maintenanceEnabled,
)
</script>

<template>
  <AdminLayout active="einstellungen">
    <FormShell
      :kicker="$t('settings.backToAll')"
      kicker-href="/einstellungen"
      :title="isClosed ? $t('portalSettings.titleClosed') : $t('portalSettings.titleOpen')"
      :state="saveState([formRef?.form])"
    >
      <template #head>
        <Button
          v-if="formRef?.form.isDirty"
          variant="default"
          type="submit"
          form="portal-settings-form"
          :disabled="formRef?.form.processing"
        >
          {{ $t('common.save') }}
        </Button>
      </template>

      <template #nav><SettingsNav active="portal" /></template>

      <PortalForm ref="formRef" v-model:welcome-state="state" :settings="settings" />

      <template #preview>
        <aside class="surface-card sticky top-6 w-[320px] flex-none rounded-[var(--r-lg)] p-4 max-[1280px]:hidden">
          <div class="mb-4 flex items-center gap-2">
            <h2 class="mr-auto text-body font-semibold">{{ $t('portalSettings.previewHeading') }}</h2>
            <Button
              type="button"
              variant="ghost"
              size="sm"
              @click="register = register === 'formal' ? 'informal' : 'formal'"
            >
              {{ $t(register === 'formal' ? 'settings.clientRegisterFormal' : 'settings.clientRegisterInformal') }}
            </Button>
            <Button
              :aria-label="$t('portalSettings.previewExpand')"
              size="icon"
              type="button"
              variant="outline"
              @click="expanded = true"
            >
              <Maximize2 />
            </Button>
          </div>
          <div class="mx-auto w-full overflow-hidden rounded-[28px] border border-control bg-background">
            <iframe
              :src="src"
              class="block h-[560px] w-full border-0 bg-background"
              :title="$t('portalSettings.previewHeading')"
            />
          </div>
        </aside>

        <Button
          class="fixed right-6 bottom-6 z-40 min-[1281px]:hidden max-[640px]:bottom-16"
          variant="default"
          type="button"
          @click="expanded = true"
        >
          <Eye />
          {{ $t('settings.previewShow') }}
        </Button>

        <div
          v-if="expanded"
          role="dialog"
          aria-modal="true"
          :aria-label="$t('portalSettings.previewHeading')"
          class="fixed inset-0 z-50 overflow-y-auto bg-background/95 p-6 backdrop-blur-[12px]"
        >
          <div class="mx-auto flex max-w-[1180px] flex-wrap items-center gap-4 pb-4">
            <SectionTabs v-model="state" :tabs="stateTabs" :aria-label="$t('portalSettings.welcomeTabsLabel')" />
            <div class="ml-auto flex items-center gap-2">
              <Button
                type="button"
                variant="outline"
                size="sm"
                @click="register = register === 'formal' ? 'informal' : 'formal'"
              >
                {{ $t(register === 'formal' ? 'settings.clientRegisterFormal' : 'settings.clientRegisterInformal') }}
              </Button>
              <Button
                v-for="key in (['mobile', 'desktop'] as const)"
                :key="key"
                type="button"
                size="icon"
                :variant="device === key ? 'secondary' : 'outline'"
                :aria-label="$t(`portalSettings.device.${key}`)"
                :aria-pressed="device === key"
                @click="device = key"
              >
                <component :is="DEVICES[key].icon" />
              </Button>
              <Button
                :aria-label="$t('common.close')"
                size="icon"
                type="button"
                variant="outline"
                @click="expanded = false"
              >
                <X />
              </Button>
            </div>
          </div>
          <iframe
            :src="src"
            class="mx-auto block h-[calc(100dvh-140px)] rounded-lg border border-border bg-background"
            :style="{ width: expandedWidth }"
            :title="$t('portalSettings.previewHeading')"
          />
        </div>
      </template>
    </FormShell>
  </AdminLayout>
</template>
