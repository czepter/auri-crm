<script setup lang="ts">
import { computed, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Link, router, useForm } from '@inertiajs/vue3'
import { ChevronLeft } from 'lucide-vue-next'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import Page from '@/ui/page/Page.vue'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { Input } from '@/ui/input'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { Label } from '@/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import Chip from '@/ui/page/Chip.vue'
import {
  complete,
  STYLES,
  styleOf,
  withStyle,
  type GalleryDesign,
} from '@/admin/lib/galleryDesign'
import {
  clientPermissionsEnabled,
  DEFAULT_RELEASE,
  formatPresetSets,
  guestPermissionsEnabled,
  parsePresetSets,
  withClientPermissions,
  withGuestPermissions,
  type PresetSet,
} from '@/admin/lib/galleryPreset'
import type { Permissions } from '@/admin/lib/galleryPermissions'

const props = defineProps<{
  settings: App.Settings.Data.GallerySettingsData
  presets: App.Gallery.Data.GalleryPresetData[]
  galleryHost: string
  studioName: string | null
  selectedPresetId: string | null
}>()

const { t } = useI18n()

const VIEW_MODES = ['none', 'text', 'logo', 'locked'] as const
const DOWNLOAD_RULES = ['open', 'after_payment', 'off'] as const
const EXPIRY_MODES = ['days', 'never', 'inherit'] as const
const WATERMARK_POSITIONS = ['bottom_right', 'center', 'tiled'] as const

const chosenId = ref(
  props.presets.find((row) => row.id === props.selectedPresetId)?.id
  ?? props.presets.find((row) => row.isDefault)?.id
  ?? props.presets[0]?.id
  ?? '',
)

const activePreset = computed(
  () => props.presets.find((row) => row.id === chosenId.value) ?? props.presets[0] ?? null,
)

function normalizedPermissions(row: App.Gallery.Data.GalleryPresetData | null): Permissions {
  const raw = row?.permissions as Partial<Permissions> | null | undefined

  return {
    client: {
      favorites: raw?.client?.favorites ?? DEFAULT_RELEASE.permissions.client.favorites,
      comments: raw?.client?.comments ?? DEFAULT_RELEASE.permissions.client.comments,
      hide: raw?.client?.hide ?? DEFAULT_RELEASE.permissions.client.hide,
      share: raw?.client?.share ?? DEFAULT_RELEASE.permissions.client.share,
    },
    guest: {
      favorites: raw?.guest?.favorites ?? DEFAULT_RELEASE.permissions.guest.favorites,
      comments: raw?.guest?.comments ?? DEFAULT_RELEASE.permissions.guest.comments,
      hide: false,
      share: raw?.guest?.share ?? DEFAULT_RELEASE.permissions.guest.share,
    },
  }
}

function presetState(row: App.Gallery.Data.GalleryPresetData | null) {
  const design = complete((row?.design ?? props.settings.design) as Partial<GalleryDesign> | null)

  return {
    name: row?.name ?? '',
    view_mode: (row?.viewMode ?? 'none') as (typeof VIEW_MODES)[number],
    watermark_text: row?.watermarkText ?? null,
    download_rule: (row?.downloadRule ?? props.settings.downloadRule ?? 'open') as (typeof DOWNLOAD_RULES)[number],
    download_sizes: (row?.downloadSizes ?? ['original', 'web']) as ('original' | 'web')[],
    design,
    expiry_mode: (row?.expiryMode ?? 'inherit') as (typeof EXPIRY_MODES)[number],
    expiry_days: (row?.expiryDays ?? '') as string | number,
    setsText: formatPresetSets(row?.sets as PresetSet[] | null),
    permissions: normalizedPermissions(row),
    intro_enabled: row?.introEnabled ?? false,
    expiry_reminder: row?.expiryReminder ?? true,
    mail_template_family_id: row?.mailTemplateFamilyId ?? null,
  }
}

const presetInitial = ref(presetState(activePreset.value))
const presetForm = useForm(presetState(activePreset.value))
const presetBaseline = ref(JSON.stringify(presetState(activePreset.value)))
const setAccessOverrides = ref<Record<string, PresetSet['access']>>({})

const parsedSets = computed<PresetSet[]>(() => {
  const existing = (activePreset.value?.sets ?? []) as PresetSet[]
  const merged = existing.map((set) => {
    const override = setAccessOverrides.value[set.name.toLowerCase()]
    return override ? { ...set, access: override } : set
  })
  const extra: PresetSet[] = Object.entries(setAccessOverrides.value)
    .filter(([key]) => !merged.some((set) => set.name.toLowerCase() === key))
    .map(([name, access]) => ({ name, access }))

  return parsePresetSets(presetForm.setsText, [...merged, ...extra])
})

function toggleSetAccess(name: string) {
  const key = name.toLowerCase()
  const current = parsedSets.value.find((set) => set.name.toLowerCase() === key)?.access ?? 'internal'
  setAccessOverrides.value = {
    ...setAccessOverrides.value,
    [key]: current === 'guests' ? 'internal' : 'guests',
  }
}

watch(activePreset, (row) => {
  const next = presetState(row)
  presetInitial.value = JSON.parse(JSON.stringify(next))
  setAccessOverrides.value = {}
  presetForm.defaults(next)
  presetForm.reset()
  presetBaseline.value = JSON.stringify({ ...next, sets: (row?.sets ?? []) as PresetSet[] })
})

const currentStyle = computed(() => styleOf(presetForm.design))

function selectStyle(value: string) {
  if (value === 'eigene') return
  presetForm.design = withStyle(presetForm.design, value)
}

const clientAllowed = computed(() => clientPermissionsEnabled(presetForm.permissions))
const guestAllowed = computed(() => guestPermissionsEnabled(presetForm.permissions))

function toggleClientAllowed(checked: boolean | 'indeterminate') {
  presetForm.permissions = withClientPermissions(presetForm.permissions, checked === true)
}

function toggleGuestAllowed(checked: boolean | 'indeterminate') {
  presetForm.permissions = withGuestPermissions(presetForm.permissions, checked === true)
}

const studioState = () => ({
  gallery_watermark_text: props.settings.watermarkText ?? '',
  gallery_watermark_position: props.settings.watermarkPosition ?? 'tiled',
  gallery_home_mode: props.settings.homeMode,
  gallery_home_redirect_url: props.settings.homeRedirectUrl ?? '',
  gallery_home_noindex: props.settings.homeNoindex,
})

const studioForm = useForm(studioState())
const studioBaseline = ref(JSON.stringify(studioState()))

watch(
  () => props.settings,
  () => {
    const next = studioState()
    studioForm.defaults(next)
    studioForm.reset()
    studioBaseline.value = JSON.stringify(next)
  },
  { deep: true },
)

const presetDirty = computed(() => {
  if (!activePreset.value) return false
  const current = {
    name: presetForm.name,
    view_mode: presetForm.view_mode,
    watermark_text: presetForm.watermark_text,
    download_rule: presetForm.download_rule,
    download_sizes: presetForm.download_sizes,
    design: presetForm.design,
    expiry_mode: presetForm.expiry_mode,
    expiry_days: presetForm.expiry_days,
    setsText: presetForm.setsText,
    permissions: presetForm.permissions,
    intro_enabled: presetForm.intro_enabled,
    expiry_reminder: presetForm.expiry_reminder,
    mail_template_family_id: presetForm.mail_template_family_id,
    sets: parsedSets.value,
  }
  return JSON.stringify(current) !== presetBaseline.value
})

presetBaseline.value = JSON.stringify({
  ...presetInitial.value,
  sets: (activePreset.value?.sets ?? []) as PresetSet[],
})

const studioDirty = computed(() => {
  const current = {
    gallery_watermark_text: studioForm.gallery_watermark_text,
    gallery_watermark_position: studioForm.gallery_watermark_position,
    gallery_home_mode: studioForm.gallery_home_mode,
    gallery_home_redirect_url: studioForm.gallery_home_redirect_url,
    gallery_home_noindex: studioForm.gallery_home_noindex,
  }
  return JSON.stringify(current) !== studioBaseline.value
})

const isDirty = computed(() => presetDirty.value || studioDirty.value)
const saving = computed(() => presetForm.processing || studioForm.processing)
const savedNotice = ref(false)
let noticeTimer: ReturnType<typeof setTimeout> | undefined

function showSaved() {
  clearTimeout(noticeTimer)
  savedNotice.value = true
  noticeTimer = setTimeout(() => (savedNotice.value = false), 2500)
}

function submitStudio() {
  const base = studioState()

  studioForm
    .transform((data) => {
      const payload: Record<string, unknown> = {
        gallery_watermark_text: data.gallery_watermark_text.trim() === '' ? null : data.gallery_watermark_text.trim(),
        gallery_watermark_position: data.gallery_watermark_position,
      }

      if (data.gallery_home_mode !== base.gallery_home_mode) {
        payload.gallery_home_mode = data.gallery_home_mode
        if (data.gallery_home_mode === 'redirect' && props.settings.homeRedirectUrl) {
          payload.gallery_home_redirect_url = props.settings.homeRedirectUrl
        }
      }

      if (data.gallery_home_noindex !== base.gallery_home_noindex) {
        payload.gallery_home_noindex = data.gallery_home_noindex
      }

      return payload
    })
    .patch('/einstellungen/galerien', {
      preserveScroll: true,
      onSuccess: () => {
        studioBaseline.value = JSON.stringify({
          gallery_watermark_text: studioForm.gallery_watermark_text,
          gallery_watermark_position: studioForm.gallery_watermark_position,
          gallery_home_mode: studioForm.gallery_home_mode,
          gallery_home_redirect_url: studioForm.gallery_home_redirect_url,
          gallery_home_noindex: studioForm.gallery_home_noindex,
        })
        showSaved()
      },
    })
}

function preserveNull<T>(original: unknown, current: T, initial: T): T | null {
  if (original === null && JSON.stringify(current) === JSON.stringify(initial)) {
    return null
  }

  return current
}

function submitPreset(after?: () => void) {
  if (!activePreset.value) return

  const row = activePreset.value
  const initial = presetInitial.value
  const sets = parsedSets.value

  presetForm
    .transform((data) => ({
      name: data.name.trim() || t('galleryPresets.untitled'),
      view_mode: preserveNull(row.viewMode, data.view_mode, initial.view_mode),
      watermark_text: data.watermark_text,
      download_rule: preserveNull(row.downloadRule, data.download_rule, initial.download_rule),
      download_sizes: preserveNull(row.downloadSizes, data.download_sizes, initial.download_sizes),
      design: preserveNull(row.design, data.design, initial.design),
      expiry_mode: data.expiry_mode,
      expiry_days: data.expiry_mode === 'days' && data.expiry_days !== '' ? Number(data.expiry_days) : null,
      sets: row.sets === null && sets.length === 0 ? null : sets,
      permissions: preserveNull(row.permissions, data.permissions, initial.permissions),
      intro_enabled: preserveNull(row.introEnabled, data.intro_enabled, initial.intro_enabled),
      expiry_reminder: preserveNull(row.expiryReminder, data.expiry_reminder, initial.expiry_reminder),
      mail_template_family_id: data.mail_template_family_id,
    }))
    .patch(`/einstellungen/galerie-vorlagen/${row.id}`, {
      preserveScroll: true,
      onSuccess: () => {
        const next = presetState(activePreset.value)
        presetInitial.value = JSON.parse(JSON.stringify(next))
        setAccessOverrides.value = {}
        presetBaseline.value = JSON.stringify({ ...next, sets: (activePreset.value?.sets ?? []) as PresetSet[] })
        if (after) after()
        else showSaved()
      },
    })
}

function saveAll() {
  if (presetDirty.value && studioDirty.value) {
    submitPreset(() => submitStudio())
    return
  }
  if (presetDirty.value) {
    submitPreset()
    return
  }
  if (studioDirty.value) {
    submitStudio()
  }
}

function addPreset() {
  const knownIds = new Set(props.presets.map((row) => row.id))

  router.post(
    '/einstellungen/galerie-vorlagen',
    {
      name: t('galleryPresets.untitled'),
      expiry_mode: 'days',
      expiry_days: 180,
      view_mode: 'none',
      download_rule: props.settings.downloadRule || 'open',
      download_sizes: ['original', 'web'],
      design: complete(props.settings.design),
      permissions: DEFAULT_RELEASE.permissions,
      expiry_reminder: true,
    },
    {
      preserveScroll: true,
      onSuccess: () => {
        const newest = props.presets.find((row) => !knownIds.has(row.id))
        if (newest) chosenId.value = newest.id
      },
    },
  )
}

function markDefault() {
  if (!activePreset.value || activePreset.value.isDefault) return
  router.patch(`/einstellungen/galerie-vorlagen/${activePreset.value.id}/standard`, {}, { preserveScroll: true })
}

function removePreset() {
  if (!activePreset.value) return
  const deletingId = activePreset.value.id
  router.delete(`/einstellungen/galerie-vorlagen/${deletingId}`, {
    preserveScroll: true,
    onSuccess: () => {
      chosenId.value = props.presets.find((row) => row.id !== deletingId)?.id ?? ''
    },
  })
}

const logoInput = useTemplateRef<HTMLInputElement>('logoInput')
const logoForm = useForm<{ logo: File | null }>({ logo: null })

function pickLogo() {
  logoInput.value?.click()
}

function onLogoSelected(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0]
  if (!file) return

  logoForm.logo = file
  logoForm.post('/einstellungen/galerien/wasserzeichen-logo', {
    forceFormData: true,
    preserveScroll: true,
    onFinish: () => {
      logoForm.logo = null
      if (logoInput.value) logoInput.value.value = ''
    },
  })
}

function removeLogo() {
  router.delete('/einstellungen/galerien/wasserzeichen-logo', { preserveScroll: true })
}

function toggleHomeOverview(checked: boolean | 'indeterminate') {
  const offMode = props.settings.homeMode === 'redirect' ? 'redirect' : 'none'
  studioForm.gallery_home_mode = checked === true ? 'overview' : offMode
}

function jumpTo(id: string) {
  document.getElementById(id)?.scrollIntoView?.({ behavior: 'smooth', block: 'start' })
}
</script>

<template>
  <AdminLayout active="galerien">
    <Page data-tokens wide>
      <div class="min-w-0 flex-1 px-8 py-6 max-[640px]:px-4 max-[640px]:py-4">
        <header class="flex flex-wrap items-start justify-between gap-4 border-b border-border pb-6">
          <div class="min-w-0">
            <Link
              href="/galerien"
              class="inline-flex items-center gap-1 text-small text-ink-2 no-underline hover:text-foreground hover:underline"
            >
              <ChevronLeft aria-hidden="true" class="size-4" />
              {{ $t('galleryRecord.backShort') }}
            </Link>
            <h1 class="m-0 mt-1 text-heading font-semibold text-foreground max-[640px]:text-title">
              {{ $t('galleryPresets.pageTitle') }}
            </h1>
            <p class="m-0 mt-1 text-body text-ink-2">
              {{ $t('galleryPresets.pageSubtitle') }}
            </p>
          </div>

          <div class="flex items-center gap-4">
            <span v-if="savedNotice" role="status" class="text-small text-ink-2">
              {{ $t('common.saved') }}
            </span>
            <Button
              type="button"
              variant="default"
              class="max-[640px]:h-11"
              :disabled="!isDirty || saving"
              @click="saveAll"
            >
              {{ $t('common.save') }}
            </Button>
          </div>
        </header>

        <div class="mt-6 grid min-w-0 grid-cols-[196px_minmax(0,1fr)] items-start gap-8 max-[900px]:grid-cols-1 max-[900px]:gap-6">
          <nav
            :aria-label="$t('galleryPresets.pageTitle')"
            class="sticky top-6 flex flex-col gap-2 max-[900px]:static max-[900px]:flex-row max-[900px]:flex-wrap max-[900px]:gap-2 max-[900px]:border-b max-[900px]:border-border max-[900px]:pb-4"
          >
            <button
              v-for="row in presets"
              :key="row.id"
              type="button"
              class="flex min-h-8 cursor-pointer items-center gap-2 rounded-lg border-0 bg-transparent px-2 py-1 text-left text-body transition-colors hover:bg-sunk focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring max-[640px]:min-h-11"
              :class="activePreset?.id === row.id ? 'font-semibold text-foreground' : 'font-normal text-ink-2 hover:text-foreground'"
              :aria-current="activePreset?.id === row.id ? 'true' : undefined"
              @click="chosenId = row.id; jumpTo('vorlage')"
            >
              <span class="min-w-0 flex-1 truncate">{{ row.name }}</span>
              <Chip v-if="row.isDefault" tone="info">{{ $t('gallerySettings.defaultMark') }}</Chip>
            </button>

            <button
              type="button"
              class="flex min-h-8 cursor-pointer items-center rounded-lg border-0 bg-transparent px-2 py-1 text-left text-body font-normal text-ink-2 transition-colors hover:bg-sunk hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring max-[640px]:min-h-11"
              @click="addPreset"
            >
              + {{ $t('galleryPresets.newPreset') }}
            </button>

            <div class="mt-4 flex flex-col gap-2 border-t border-border pt-4 max-[900px]:mt-0 max-[900px]:flex-row max-[900px]:border-t-0 max-[900px]:pt-0">
              <a
                href="#wasserzeichen"
                class="flex min-h-8 items-center rounded-lg px-2 py-1 text-body text-ink-2 no-underline hover:bg-sunk hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring max-[640px]:min-h-11"
                @click.prevent="jumpTo('wasserzeichen')"
              >
                {{ $t('galleryPresets.watermarkSection') }}
              </a>
              <a
                href="#startseite"
                class="flex min-h-8 items-center rounded-lg px-2 py-1 text-body text-ink-2 no-underline hover:bg-sunk hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring max-[640px]:min-h-11"
                @click.prevent="jumpTo('startseite')"
              >
                {{ $t('galleryPresets.homeSection') }}
              </a>
            </div>
          </nav>

          <div class="flex min-w-0 max-w-[760px] flex-col gap-8">
            <section id="vorlage" class="flex flex-col gap-4 border-b border-border pb-8">
              <template v-if="activePreset">
                <div class="flex flex-wrap items-center justify-between gap-4">
                  <h2 class="m-0 text-title font-semibold text-foreground">{{ activePreset.name }}</h2>
                  <div class="flex flex-wrap items-center gap-2">
                    <Button
                      v-if="!activePreset.isDefault"
                      type="button"
                      variant="secondary"
                      class="max-[640px]:h-11"
                      @click="markDefault"
                    >
                      {{ $t('gallerySettings.defaultLabel') }}
                    </Button>
                    <Button
                      type="button"
                      variant="ghost"
                      class="max-[640px]:h-11"
                      @click="removePreset"
                    >
                      {{ $t('galleryPresets.delete') }}
                    </Button>
                  </div>
                </div>

                <p class="m-0 text-body text-ink-2">{{ $t('galleryPresets.appliesToNew') }}</p>

                <div class="flex max-w-[360px] flex-col gap-2">
                  <Label for="preset-name">{{ $t('galleryPresets.nameField') }}</Label>
                  <Input id="preset-name" v-model="presetForm.name" type="text" maxlength="120" />
                  <p v-if="presetForm.errors.name" class="m-0 text-small text-destructive">{{ presetForm.errors.name }}</p>
                </div>

                <div class="grid grid-cols-2 gap-4 max-[640px]:grid-cols-1">
                  <div class="flex min-w-0 flex-col gap-2">
                    <Label for="preset-view-mode">{{ $t('galleryRecord.view') }}</Label>
                    <Select v-model="presetForm.view_mode">
                      <SelectTrigger id="preset-view-mode"><SelectValue /></SelectTrigger>
                      <SelectContent>
                        <SelectItem
                          v-for="mode in VIEW_MODES"
                          :key="mode"
                          :value="mode"
                          :disabled="mode === 'logo' && !settings.hasWatermarkLogo && presetForm.view_mode !== 'logo'"
                        >
                          {{ $t(`galleryRecord.viewMode.${mode}`) }}
                        </SelectItem>
                      </SelectContent>
                    </Select>
                  </div>

                  <div class="flex min-w-0 flex-col gap-2">
                    <Label for="preset-download-rule">{{ $t('galleryRecord.downloadsHeading') }}</Label>
                    <Select v-model="presetForm.download_rule">
                      <SelectTrigger id="preset-download-rule"><SelectValue /></SelectTrigger>
                      <SelectContent>
                        <SelectItem v-for="rule in DOWNLOAD_RULES" :key="rule" :value="rule">
                          {{ $t(`galleries.download.${rule}`) }}
                        </SelectItem>
                      </SelectContent>
                    </Select>
                  </div>

                  <div class="flex min-w-0 flex-col gap-2">
                    <Label for="preset-style">{{ $t('galleryPresets.design') }}</Label>
                    <Select :model-value="currentStyle" @update:model-value="(val) => selectStyle(String(val))">
                      <SelectTrigger id="preset-style"><SelectValue /></SelectTrigger>
                      <SelectContent>
                        <SelectItem v-for="style in STYLES" :key="style.key" :value="style.key">
                          {{ $t(`galleryDesign.style_${style.key}`) }}
                        </SelectItem>
                        <SelectItem v-if="currentStyle === 'eigene'" value="eigene">
                          {{ $t('galleryDesign.style_eigene') }}
                        </SelectItem>
                      </SelectContent>
                    </Select>
                  </div>

                  <div class="flex min-w-0 flex-col gap-2">
                    <Label for="preset-expiry-mode">{{ $t('galleryPresets.onlineFor') }}</Label>
                    <div class="flex items-center gap-2">
                      <Select v-model="presetForm.expiry_mode">
                        <SelectTrigger id="preset-expiry-mode" class="min-w-0 flex-1"><SelectValue /></SelectTrigger>
                        <SelectContent>
                          <SelectItem v-for="mode in EXPIRY_MODES" :key="mode" :value="mode">
                            {{ $t(`galleryPresets.mode_${mode}`) }}
                          </SelectItem>
                        </SelectContent>
                      </Select>
                      <InputGroup v-if="presetForm.expiry_mode === 'days'" class="w-[132px] flex-none">
                        <InputGroupInput
                          id="preset-expiry-days"
                          v-model="presetForm.expiry_days"
                          :aria-label="$t('gallerySettings.expiryLabel')"
                          class="tabular-nums"
                          min="1"
                          max="3650"
                          type="number"
                        />
                        <InputGroupAddon align="inline-end">{{ $t('common.unitDays') }}</InputGroupAddon>
                      </InputGroup>
                    </div>
                    <p v-if="presetForm.errors.expiry_days" class="m-0 text-small text-destructive">{{ presetForm.errors.expiry_days }}</p>
                  </div>
                </div>

                <div class="flex flex-col gap-2">
                  <Label for="preset-sets">{{ $t('galleryPresets.setsField') }}</Label>
                  <Input
                    id="preset-sets"
                    v-model="presetForm.setsText"
                    type="text"
                    :placeholder="$t('galleryPresets.setsPlaceholder')"
                  />
                  <div v-if="parsedSets.length > 0" class="flex flex-wrap gap-2">
                    <button
                      v-for="set in parsedSets"
                      :key="set.name"
                      type="button"
                      :data-set-access="set.name"
                      class="inline-flex min-h-8 cursor-pointer items-center gap-2 rounded-lg border border-border bg-paper px-3 py-1 text-small text-foreground transition-colors hover:bg-sunk focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring max-[640px]:min-h-11"
                      @click="toggleSetAccess(set.name)"
                    >
                      <span class="font-semibold">{{ set.name }}</span>
                      <span class="text-ink-2">{{ $t(`galleryRecord.setVisibility.${set.access}`) }}</span>
                    </button>
                  </div>
                </div>

                <div class="flex flex-col gap-2 pt-2">
                  <div class="flex items-center gap-2">
                    <Checkbox id="cb-preset-client" :model-value="clientAllowed" @update:model-value="toggleClientAllowed" />
                    <Label variant="inline" for="cb-preset-client">{{ $t('galleryPresets.clientAllows') }}</Label>
                  </div>

                  <div class="flex items-center gap-2">
                    <Checkbox id="cb-preset-guest" :model-value="guestAllowed" @update:model-value="toggleGuestAllowed" />
                    <Label variant="inline" for="cb-preset-guest">{{ $t('galleryPresets.guestAllows') }}</Label>
                  </div>

                  <div class="flex items-center gap-2">
                    <Checkbox
                      id="cb-preset-reminder"
                      :model-value="presetForm.expiry_reminder"
                      @update:model-value="(on) => (presetForm.expiry_reminder = on === true)"
                    />
                    <Label variant="inline" for="cb-preset-reminder">{{ $t('galleryPresets.expiryReminder') }}</Label>
                  </div>
                </div>
              </template>

              <div v-else class="flex flex-col items-start gap-4">
                <Button type="button" variant="secondary" class="max-[640px]:h-11" @click="addPreset">
                  + {{ $t('galleryPresets.newPreset') }}
                </Button>
              </div>
            </section>

            <section id="wasserzeichen" class="flex flex-col gap-4 border-b border-border pb-8">
              <h2 class="m-0 text-title font-semibold text-foreground">
                {{ $t('galleryPresets.watermarkSection') }}
              </h2>

              <div class="grid grid-cols-2 gap-4 max-[640px]:grid-cols-1">
                <div class="flex min-w-0 flex-col gap-2">
                  <Label for="watermark-text">{{ $t('galleryRecord.watermarkText') }}</Label>
                  <Input
                    id="watermark-text"
                    v-model="studioForm.gallery_watermark_text"
                    type="text"
                    maxlength="80"
                    :placeholder="studioName ?? ''"
                  />
                  <p v-if="studioForm.errors.gallery_watermark_text" class="m-0 text-small text-destructive">
                    {{ studioForm.errors.gallery_watermark_text }}
                  </p>
                </div>

                <div class="flex min-w-0 flex-col gap-2">
                  <Label for="watermark-position">{{ $t('galleryPresets.watermarkPosition') }}</Label>
                  <Select v-model="studioForm.gallery_watermark_position">
                    <SelectTrigger id="watermark-position"><SelectValue /></SelectTrigger>
                    <SelectContent>
                      <SelectItem v-for="pos in WATERMARK_POSITIONS" :key="pos" :value="pos">
                        {{ $t(`galleryPresets.watermarkPosition_${pos}`) }}
                      </SelectItem>
                    </SelectContent>
                  </Select>
                  <p v-if="studioForm.errors.gallery_watermark_position" class="m-0 text-small text-destructive">
                    {{ studioForm.errors.gallery_watermark_position }}
                  </p>
                </div>
              </div>

              <div class="flex flex-col gap-2">
                <input
                  ref="logoInput"
                  type="file"
                  accept="image/png,image/webp"
                  class="sr-only"
                  :aria-label="$t('galleryPresets.uploadLogo')"
                  @change="onLogoSelected"
                >

                <div class="flex flex-wrap items-center gap-4">
                  <div
                    v-if="settings.hasWatermarkLogo && settings.watermarkLogoUrl"
                    class="flex h-12 min-w-20 items-center justify-center rounded-lg border border-border bg-sunk px-3 py-1"
                  >
                    <img
                      :key="settings.watermarkLogoUrl"
                      :src="settings.watermarkLogoUrl"
                      :alt="$t('galleryPresets.watermarkLogoAlt')"
                      class="max-h-10 max-w-[140px] object-contain"
                    >
                  </div>

                  <Button
                    type="button"
                    variant="secondary"
                    class="max-[640px]:h-11"
                    :disabled="logoForm.processing"
                    @click="pickLogo"
                  >
                    {{ settings.hasWatermarkLogo ? $t('galleryPresets.replaceLogo') : $t('galleryPresets.uploadLogo') }}
                  </Button>

                  <Button
                    v-if="settings.hasCustomWatermarkLogo"
                    type="button"
                    variant="ghost"
                    class="max-[640px]:h-11"
                    @click="removeLogo"
                  >
                    {{ $t('galleryPresets.removeLogo') }}
                  </Button>
                </div>

                <p v-if="logoForm.errors.logo" role="alert" class="m-0 text-small text-destructive">
                  {{ logoForm.errors.logo }}
                </p>
              </div>
            </section>

            <section id="startseite" class="flex flex-col gap-4 pb-4">
              <h2 class="m-0 text-title font-semibold text-foreground">
                {{ $t('galleryPresets.homeSection') }}
              </h2>

              <div class="flex items-center gap-2">
                <Checkbox
                  id="cb-home-overview"
                  :model-value="studioForm.gallery_home_mode === 'overview'"
                  @update:model-value="toggleHomeOverview"
                />
                <Label variant="inline" for="cb-home-overview">
                  {{ $t('galleryPresets.homeListPublicly') }}
                </Label>
              </div>
              <p v-if="studioForm.errors.gallery_home_mode" class="m-0 text-small text-destructive">
                {{ studioForm.errors.gallery_home_mode }}
              </p>
              <p v-if="studioForm.errors.gallery_home_redirect_url" class="m-0 text-small text-destructive">
                {{ studioForm.errors.gallery_home_redirect_url }}
              </p>

              <div v-if="studioForm.gallery_home_mode === 'overview'" class="flex items-center gap-2 pl-6">
                <Checkbox
                  id="cb-home-noindex"
                  :model-value="studioForm.gallery_home_noindex"
                  @update:model-value="(on) => (studioForm.gallery_home_noindex = on === true)"
                />
                <Label variant="inline" for="cb-home-noindex">
                  {{ $t('gallerySettings.homeNoindex') }}
                </Label>
              </div>

              <div class="flex flex-col gap-1">
                <span class="text-small font-semibold text-ink-2">{{ $t('galleryRecord.slugLabel') }}</span>
                <a
                  v-if="studioForm.gallery_home_mode === 'overview'"
                  :href="`https://${galleryHost}`"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="text-body text-ring no-underline hover:underline"
                >
                  {{ galleryHost }}
                </a>
                <span v-else class="text-body text-foreground">{{ galleryHost }}</span>
              </div>
            </section>
          </div>
        </div>
      </div>
    </Page>
  </AdminLayout>
</template>
