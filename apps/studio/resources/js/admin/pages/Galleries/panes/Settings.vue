<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Link, router, useForm, usePage } from '@inertiajs/vue3'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { CopyButton } from '@/ui/copy-button'
import { DatePicker } from '@/ui/date-picker'
import { Input } from '@/ui/input'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/ui/input-group'
import { Label } from '@/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { Textarea } from '@/ui/textarea'
import Chip from '@/ui/page/Chip.vue'
import { addressPrefix } from '@/admin/lib/galleryAddress'
import { decideExpiryOnBlur } from '@/admin/lib/galleryExpiry'
import { ACTIONS, AUDIENCES, offered, withPermission, type Action, type Audience, type Permissions } from '@/admin/lib/galleryPermissions'
import {
  arrivalSummary,
  pinValidationState,
  presetDeviationInfo,
  SETTINGS_ANCHORS,
  settingsAnchorFor,
  type GalleryPresetStatus,
  type SettingsAnchor,
} from '@/admin/lib/gallerySummary'
import { shortDate } from '@/admin/lib/dates'
import { centsToEuros, eurosToCents, formatEuros } from '@/lib/money'

const page = usePage()
const canManageSettings = computed(() =>
  ((page.props.auth as { can?: string[] } | undefined)?.can ?? []).includes('manage_settings'),
)

const props = withDefaults(defineProps<{
  gallery: {
    id: string
    title: string | null
    slug: string
    url: string
    eventDate: string | null
    viewPassword: string | null
    downloadPin: string | null
    requiresVerifiedEmail: boolean
    expiresAt: string | null
    isExternal: boolean
    externalUrl: string | null
    externalPassword: string | null
    info: string | null
    offers: { downloads: boolean; lists: boolean; comments: boolean }
    permissions: Permissions
    introEnabled: boolean
    studioName: string | null
    viewMode: 'none' | 'text' | 'logo' | 'locked'
    watermarkText: string | null
    downloadRule: 'open' | 'after_payment' | 'off'
    downloadInvoiceId: string | null
    downloadBlockedByPayment?: boolean
    downloadInvoiceOpenAmount?: number | null
    downloadSizes: ('original' | 'web')[]
    expiryReminder: boolean
    status?: string
    isExpired?: boolean
    preset?: GalleryPresetStatus | null
    albumLimit: number | null
    albumDeadlineOn?: string | null
    albumExtraPriceCents?: number | null
    invoices: { id: string; number: string; status: string; openAmount?: number }[]
    followsPlan: boolean
    listedOnHome: boolean
    homePinned: boolean
    homeBlocker: 'locked' | 'draft' | 'withdrawn' | 'expired' | 'external' | null
    homeMode: 'none' | 'redirect' | 'overview'
    categoryId: string | null
    categories: { id: string; name: string }[]
    prerelease?: boolean
    canPublish?: boolean
  }
  siblings: { id: string; title: string | null; assetCount: number; open: boolean }[]
  settingsSection: string
  hasPresets?: boolean
  canPrerelease?: boolean
}>(), {
  hasPresets: false,
  canPrerelease: false,
})

const emit = defineEmits<{
  applyPreset: []
  savePreset: []
  startPrerelease: []
  stopPrerelease: []
  extendExpiry: []
}>()

const { t } = useI18n()

const VIEW_MODES = ['none', 'text', 'logo', 'locked'] as const
const DOWNLOAD_RULES = ['open', 'after_payment', 'off'] as const
const SIZES = ['original', 'web'] as const
const ALL_INVOICES = 'all'
const NO_CATEGORY = 'none'

const activeAnchor = ref<SettingsAnchor>(settingsAnchorFor(props.settingsSection))

onMounted(() => {
  const anchor = settingsAnchorFor(props.settingsSection)
  activeAnchor.value = anchor
  if (anchor !== 'zugang') {
    document.getElementById(anchor)?.scrollIntoView?.({ behavior: 'auto', block: 'start' })
  }
})

function jumpTo(anchor: SettingsAnchor) {
  activeAnchor.value = anchor
  document.getElementById(anchor)?.scrollIntoView?.({ behavior: 'smooth', block: 'start' })
}

const addressPrefixText = computed(() => addressPrefix(props.gallery.url))

const general = useForm({ slug: props.gallery.slug, expires_at: props.gallery.expiresAt ?? '' })
const viewPasswordForm = useForm({ view_password: props.gallery.viewPassword ?? '' })
const emailGate = useForm({ requires_verified_email: props.gallery.requiresVerifiedEmail })
const downloadPin = useForm({ download_pin: props.gallery.downloadPin ?? '' })
const home = useForm({ listed_on_home: props.gallery.listedOnHome, home_pinned: props.gallery.homePinned })
const category = useForm({ project_type_id: props.gallery.categoryId ?? NO_CATEGORY })
const reminder = useForm({ expiry_reminder: props.gallery.expiryReminder })
function formatPriceField(cents: number | null | undefined): string {
  return cents == null ? '' : centsToEuros(cents).replace('.', ',')
}

function parsePriceField(raw: string): number | string | null {
  const trimmed = raw.trim()
  if (trimmed === '') return null
  if (!/^\d+([.,]\d{1,2})?$/.test(trimmed)) return trimmed

  return eurosToCents(trimmed)
}

const album = useForm({
  album_limit: props.gallery.albumLimit === null ? '' : String(props.gallery.albumLimit),
  album_deadline_on: props.gallery.albumDeadlineOn ?? '',
  album_extra_price: formatPriceField(props.gallery.albumExtraPriceCents),
})
const external = useForm({
  external_url: props.gallery.externalUrl ?? '',
  external_password: props.gallery.externalPassword ?? '',
  info: props.gallery.info ?? '',
})

function clonePermissions(value: Permissions): Permissions {
  return {
    client: { ...value.client },
    guest: { ...value.guest },
  }
}

const viewMode = ref(props.gallery.viewMode)
const watermarkText = ref(props.gallery.watermarkText ?? '')
const downloadRule = ref(props.gallery.downloadRule)
const downloadInvoiceId = ref<string | null>(props.gallery.downloadInvoiceId)
const downloadSizes = ref<('original' | 'web')[]>([...props.gallery.downloadSizes])
const permissions = ref<Permissions>(clonePermissions(props.gallery.permissions))
const introEnabled = ref(props.gallery.introEnabled)

watch(() => props.gallery.viewMode, (v) => (viewMode.value = v))
watch(() => props.gallery.watermarkText, (v) => (watermarkText.value = v ?? ''))
watch(() => props.gallery.downloadRule, (v) => (downloadRule.value = v))
watch(() => props.gallery.downloadInvoiceId, (v) => (downloadInvoiceId.value = v))
watch(() => props.gallery.downloadSizes, (v) => (downloadSizes.value = [...v]))
watch(() => props.gallery.permissions, (v) => (permissions.value = clonePermissions(v)), { deep: true })
watch(() => props.gallery.introEnabled, (v) => (introEnabled.value = v))
watch(() => props.gallery.expiresAt, (v) => (general.expires_at = v ?? ''))
watch(() => props.gallery.albumLimit, (v) => (album.album_limit = v === null ? '' : String(v)))
watch(() => props.gallery.albumDeadlineOn, (v) => (album.album_deadline_on = v ?? ''))
watch(() => props.gallery.albumExtraPriceCents, (v) => (album.album_extra_price = formatPriceField(v)))

const passwordTooShort = computed(() => pinValidationState(viewPasswordForm.view_password) === 'tooShort')
const pinTooShort = computed(() => pinValidationState(downloadPin.download_pin) === 'tooShort')

function patchGallery(payload: Parameters<typeof router.patch>[1]) {
  router.patch(`/galerien/${props.gallery.id}`, payload, { preserveScroll: true })
}

function saveGeneral() {
  general.transform((data) => ({ ...data, expires_at: data.expires_at === '' ? null : data.expires_at }))
    .patch(`/galerien/${props.gallery.id}`, { preserveScroll: true })
}

function saveExpiryOnBlur(text: string) {
  const decision = decideExpiryOnBlur(text)
  if (!decision.save) return

  general.expires_at = decision.value ?? ''
  saveGeneral()
}

function saveViewPassword() {
  if (passwordTooShort.value) return
  viewPasswordForm.transform((data) => ({
    view_password: data.view_password.trim() === '' ? null : data.view_password.trim(),
  })).patch(`/galerien/${props.gallery.id}`, { preserveScroll: true })
}

function saveDownloadPin() {
  if (pinTooShort.value) return
  downloadPin.transform((data) => ({
    download_pin: data.download_pin.trim() === '' ? null : data.download_pin.trim(),
  })).patch(`/galerien/${props.gallery.id}`, { preserveScroll: true })
}

function saveEmailGate(checked: boolean | 'indeterminate') {
  emailGate.requires_verified_email = checked === true
  emailGate.patch(`/galerien/${props.gallery.id}`, { preserveScroll: true })
}

function saveHome() {
  home.patch(`/galerien/${props.gallery.id}`, { preserveScroll: true })
}

function saveCategory() {
  category.transform((data) => ({ project_type_id: data.project_type_id === NO_CATEGORY ? null : data.project_type_id }))
    .patch(`/galerien/${props.gallery.id}`, { preserveScroll: true })
}

function saveReminder(checked: boolean | 'indeterminate') {
  reminder.expiry_reminder = checked === true
  reminder.patch(`/galerien/${props.gallery.id}`, { preserveScroll: true })
}

function saveAlbum() {
  album
    .transform((data) => ({
      album_limit: data.album_limit === '' ? null : Number(data.album_limit),
      album_deadline_on: data.album_deadline_on === '' ? null : data.album_deadline_on,
      album_extra_price_cents: parsePriceField(data.album_extra_price),
    }))
    .patch(`/galerien/${props.gallery.id}`, { preserveScroll: true })
}

function saveAlbumDeadlineOnBlur(text: string) {
  const decision = decideExpiryOnBlur(text)
  if (!decision.save) return

  album.album_deadline_on = decision.value ?? ''
  saveAlbum()
}

function saveExternal() {
  external.patch(`/galerien/${props.gallery.id}`, { preserveScroll: true })
}

function selectViewMode(mode: (typeof VIEW_MODES)[number]) {
  viewMode.value = mode
  patchGallery({ view_mode: mode })
}

function saveWatermark() {
  patchGallery({ watermark_text: watermarkText.value.trim() === '' ? null : watermarkText.value.trim() })
}

function selectDownloadRule(rule: (typeof DOWNLOAD_RULES)[number]) {
  downloadRule.value = rule
  patchGallery({ download_rule: rule })
}

function selectInvoice(value: string) {
  const next = value === ALL_INVOICES ? null : value
  downloadInvoiceId.value = next
  patchGallery({ download_invoice_id: next })
}

function toggleSize(size: (typeof SIZES)[number], checked: boolean | 'indeterminate') {
  const next = SIZES.filter((option) => (option === size ? checked === true : downloadSizes.value.includes(option)))
  if (next.length === 0) return

  downloadSizes.value = [...next]
  patchGallery({ download_sizes: [...next] })
}

function togglePermission(audience: Audience, action: Action, checked: boolean | 'indeterminate') {
  const next = withPermission(permissions.value, audience, action, checked === true)
  permissions.value = next
  patchGallery({ permissions: next })
}

function toggleIntro(checked: boolean | 'indeterminate') {
  introEnabled.value = checked === true
  patchGallery({ intro_enabled: checked === true })
}

function invoiceLabel(invoice: { number: string; status: string; openAmount?: number }): string {
  const parts = [invoice.number, t(`galleryRecord.invoiceStatus.${invoice.status}`)]
  if (invoice.openAmount && invoice.openAmount > 0) {
    parts.push(t('galleryRecord.invoiceOpenAmount', { amount: formatEuros(invoice.openAmount) }))
  }
  return parts.join(', ')
}

const presetInfo = computed(() => presetDeviationInfo(props.gallery.preset ?? null))

const presetDeviationText = computed(() => {
  if (!presetInfo.value) return null
  if (presetInfo.value.count === 0) return t('galleryRecord.presetAside.noDeviations')

  const fields = presetInfo.value.keys.map((key) => t(`galleryRecord.presetAside.field.${key}`)).join(', ')

  return t('galleryRecord.presetAside.deviations', { count: presetInfo.value.count, fields }, presetInfo.value.count)
})

const liveArrival = computed(() =>
  arrivalSummary({
    viewPassword: viewPasswordForm.view_password.trim() || null,
    viewMode: viewMode.value,
    downloadRule: downloadRule.value,
    downloadSizes: downloadSizes.value,
    downloadBlockedByPayment: props.gallery.downloadBlockedByPayment ?? false,
    downloadInvoiceOpenAmount: props.gallery.downloadInvoiceOpenAmount ?? null,
    requiresVerifiedEmail: emailGate.requires_verified_email,
    permissions: permissions.value,
  }),
)

const liveDownloadText = computed(() => {
  if (liveArrival.value.downloadRule === 'off') return t('galleryRecord.summary.downloadOff')

  const parts: string[] = [
    liveArrival.value.downloadRule === 'after_payment'
      ? t('galleryRecord.summary.downloadAfterPayment')
      : t('galleryRecord.summary.downloadOpen'),
  ]

  if (liveArrival.value.requiresVerifiedEmail) {
    parts.push(t('galleryRecord.summary.downloadEmailRequired'))
  }

  return parts.join(', ')
})

const visibleAnchors = computed(() =>
  props.gallery.isExternal ? (['zugang', 'ablauf'] as SettingsAnchor[]) : SETTINGS_ANCHORS,
)

const segmentClass = (active: boolean) => [
  'inline-flex min-h-10 max-[640px]:min-h-11 cursor-pointer items-center justify-center rounded-lg border px-4 py-2 text-body transition-colors duration-[120ms] ease-out',
  active
    ? 'border-foreground bg-paper font-semibold text-foreground ring-1 ring-foreground'
    : 'border-border bg-paper font-normal text-foreground hover:bg-sunk',
]
</script>

<template>
  <div class="grid min-w-0 flex-1 grid-cols-[176px_minmax(0,1fr)_240px] items-start gap-8 px-8 pt-6 pb-12 max-[1100px]:grid-cols-[minmax(0,1fr)_240px] max-[900px]:grid-cols-1 max-[640px]:px-4 max-[640px]:pt-4">
    <!-- Left sticky anchor nav -->
    <nav
      :aria-label="$t('galleryRecord.tab.einstellungen')"
      class="sticky top-6 flex flex-col gap-2 max-[1100px]:static max-[1100px]:col-span-full max-[1100px]:flex-row max-[1100px]:gap-4 max-[1100px]:overflow-x-auto max-[1100px]:border-b max-[1100px]:border-border max-[1100px]:pb-2"
    >
      <a
        v-for="anchor in visibleAnchors"
        :key="anchor"
        :href="`#${anchor}`"
        class="inline-flex min-h-8 items-center text-body whitespace-nowrap no-underline max-[640px]:min-h-11"
        :class="activeAnchor === anchor ? 'font-semibold text-foreground' : 'text-ink-2 hover:text-foreground'"
        @click.prevent="jumpTo(anchor)"
      >
        {{ $t(`galleryRecord.settingsNav.${anchor}`) }}
      </a>
    </nav>

    <!-- Middle single-page sections -->
    <div class="flex min-w-0 flex-col gap-8">
      <!-- 1. Zugang -->
      <section id="zugang" class="flex flex-col gap-4 border-b border-border pb-8">
        <h2 class="m-0 text-title font-semibold text-foreground">{{ $t('galleryRecord.settingsNav.zugang') }}</h2>

        <template v-if="gallery.isExternal">
          <div class="flex max-w-[480px] flex-col gap-4">
            <div class="flex flex-col gap-2">
              <Label for="gallery-url">{{ $t('galleries.urlField') }}</Label>
              <Input id="gallery-url" v-model="external.external_url" type="url" @blur="saveExternal" />
              <p v-if="external.errors.external_url" class="m-0 text-small text-destructive">{{ external.errors.external_url }}</p>
            </div>
            <div class="flex flex-col gap-2">
              <Label for="gallery-ext-password">{{ $t('galleries.passwordField') }}</Label>
              <Input id="gallery-ext-password" v-model="external.external_password" type="text" @blur="saveExternal" />
            </div>
            <div class="flex flex-col gap-2">
              <Label for="gallery-info">{{ $t('galleries.infoField') }}</Label>
              <Textarea id="gallery-info" v-model="external.info" rows="3" @blur="saveExternal" />
            </div>
          </div>
        </template>

        <template v-else>
          <div class="grid grid-cols-2 gap-4 max-[640px]:grid-cols-1">
            <div class="flex min-w-0 flex-col gap-2">
              <Label for="gallery-slug">{{ $t('galleryRecord.slugLabel') }}</Label>
              <InputGroup>
                <InputGroupAddon class="min-w-0"><span class="truncate">{{ addressPrefixText }}</span></InputGroupAddon>
                <InputGroupInput
                  id="gallery-slug"
                  v-model="general.slug"
                  class="min-w-24"
                  type="text"
                  maxlength="60"
                  @blur="saveGeneral"
                />
                <CopyButton :value="addressPrefixText + general.slug" variant="ghost" class="flex-none px-3" />
              </InputGroup>
              <p v-if="general.errors.slug" class="m-0 text-small text-destructive">{{ general.errors.slug }}</p>
              <p class="m-0 text-small text-ink-2">{{ $t('galleryRecord.slugHint') }}</p>
            </div>

            <div class="flex min-w-0 flex-col gap-2">
              <Label for="gallery-view-password">{{ $t('galleryRecord.guestPasswordField') }}</Label>
              <Input
                id="gallery-view-password"
                v-model="viewPasswordForm.view_password"
                type="text"
                maxlength="64"
                :placeholder="$t('galleryRecord.passwordPlaceholder')"
                @blur="saveViewPassword"
              />
              <p v-if="passwordTooShort" class="m-0 text-small text-late">{{ $t('galleryRecord.passwordTooShort') }}</p>
              <p v-else-if="viewPasswordForm.errors.view_password" class="m-0 text-small text-destructive">{{ viewPasswordForm.errors.view_password }}</p>
            </div>
          </div>

          <div v-if="siblings.length > 1" class="flex flex-wrap gap-2">
            <Link
              v-for="sibling in siblings"
              :key="sibling.id"
              class="inline-flex items-center gap-2 rounded-lg border px-3 py-2 text-small no-underline"
              :class="sibling.open ? 'border-foreground bg-paper font-semibold text-foreground' : 'border-border bg-sunk text-foreground'"
              :href="`/galerien/${sibling.id}/einstellungen/zugang`"
            >
              <span>{{ sibling.title ?? '—' }}</span>
              <span class="tabular-nums text-ink-2">{{ sibling.assetCount }}</span>
            </Link>
          </div>

          <div class="flex flex-col gap-2">
            <div class="flex flex-wrap items-center gap-2">
              <Checkbox id="cb-home-listed" v-model="home.listed_on_home" @update:model-value="saveHome" />
              <Label variant="inline" for="cb-home-listed">{{ $t('galleryRecord.listedOnHome') }}</Label>
              <template v-if="home.listed_on_home">
                <Link
                  v-if="gallery.homeMode !== 'overview' && canManageSettings"
                  class="text-small text-ink-2 no-underline hover:underline"
                  href="/einstellungen/galerie-vorlagen#startseite"
                >
                  {{ $t('galleryRecord.homeOff') }} →
                </Link>
                <span v-else-if="gallery.homeMode !== 'overview'" class="text-small text-ink-2">
                  {{ $t('galleryRecord.homeOff') }}
                </span>
                <Chip v-else-if="gallery.homeBlocker" tone="warn">
                  {{ $t('galleryRecord.homeHidden', { reason: $t(`galleryRecord.homeBlocker.${gallery.homeBlocker}`) }) }}
                </Chip>
                <Chip v-else tone="success">{{ $t('galleryRecord.homeListed') }}</Chip>
              </template>
            </div>

            <div v-if="home.listed_on_home" class="flex items-center gap-2 pl-6">
              <Checkbox id="cb-home-pinned" v-model="home.home_pinned" @update:model-value="saveHome" />
              <Label variant="inline" for="cb-home-pinned">{{ $t('galleryRecord.homePinned') }}</Label>
            </div>
          </div>
        </template>
      </section>

      <!-- 2. Ansehen -->
      <section v-if="!gallery.isExternal" id="ansehen" class="flex flex-col gap-4 border-b border-border pb-8">
        <h2 class="m-0 text-title font-semibold text-foreground">{{ $t('galleryRecord.settingsNav.ansehen') }}</h2>

        <div role="radiogroup" :aria-label="$t('galleryRecord.settingsNav.ansehen')" class="flex flex-wrap gap-2">
          <button
            v-for="mode in VIEW_MODES"
            :key="mode"
            type="button"
            role="radio"
            :aria-checked="viewMode === mode"
            :class="segmentClass(viewMode === mode)"
            @click="selectViewMode(mode)"
          >
            {{ $t(`galleryRecord.viewMode.${mode}`) }}
          </button>
        </div>

        <div v-if="viewMode === 'text'" class="flex max-w-[360px] flex-col gap-2">
          <Label for="gallery-watermark-text">{{ $t('galleryRecord.watermarkText') }}</Label>
          <Input
            id="gallery-watermark-text"
            v-model="watermarkText"
            type="text"
            maxlength="80"
            :placeholder="gallery.studioName ?? ''"
            @blur="saveWatermark"
          />
        </div>
      </section>

      <!-- 3. Download -->
      <section v-if="!gallery.isExternal" id="download" class="flex flex-col gap-4 border-b border-border pb-8">
        <h2 class="m-0 text-title font-semibold text-foreground">{{ $t('galleryRecord.settingsNav.download') }}</h2>

        <div role="radiogroup" :aria-label="$t('galleryRecord.settingsNav.download')" class="flex flex-wrap gap-2">
          <button
            v-for="rule in DOWNLOAD_RULES"
            :key="rule"
            type="button"
            role="radio"
            :aria-checked="downloadRule === rule"
            :class="segmentClass(downloadRule === rule)"
            @click="selectDownloadRule(rule)"
          >
            {{ $t(`galleries.download.${rule}`) }}
          </button>
        </div>

        <div v-if="downloadRule === 'after_payment'" class="flex max-w-[440px] flex-col gap-2">
          <Label for="download-invoice">{{ $t('galleryRecord.invoiceField') }}</Label>
          <Select :model-value="downloadInvoiceId ?? ALL_INVOICES" @update:model-value="(value) => selectInvoice(String(value))">
            <SelectTrigger id="download-invoice"><SelectValue /></SelectTrigger>
            <SelectContent>
              <SelectItem :value="ALL_INVOICES">
                {{ $t(gallery.followsPlan ? 'galleryRecord.invoicePlan' : 'galleryRecord.invoiceAll') }}
              </SelectItem>
              <SelectItem v-for="invoice in gallery.invoices" :key="invoice.id" :value="invoice.id">
                {{ invoiceLabel(invoice) }}
              </SelectItem>
            </SelectContent>
          </Select>
          <p v-if="gallery.downloadBlockedByPayment && gallery.downloadInvoiceOpenAmount" class="m-0 text-small text-ink-2">
            {{ $t('galleries.note.paymentBlocked', { amount: formatEuros(gallery.downloadInvoiceOpenAmount) }) }}
          </p>
        </div>

        <div v-if="downloadRule !== 'off'" class="flex flex-wrap items-center gap-6">
          <div v-for="size in SIZES" :key="size" class="flex items-center gap-2">
            <Checkbox
              :id="`cb-size-${size}`"
              :model-value="downloadSizes.includes(size)"
              @update:model-value="(on) => toggleSize(size, on)"
            />
            <Label variant="inline" :for="`cb-size-${size}`">{{ $t(`galleryRecord.sizeOption.${size}`) }}</Label>
          </div>
        </div>

        <div class="flex items-center gap-2">
          <Checkbox
            id="cb-email-gate"
            :model-value="emailGate.requires_verified_email"
            @update:model-value="saveEmailGate"
          />
          <Label variant="inline" for="cb-email-gate">{{ $t('galleryRecord.emailGateDownload') }}</Label>
        </div>

        <div class="flex max-w-[340px] flex-col gap-2">
          <Label for="gallery-download-pin">{{ $t('galleryRecord.pinField') }}</Label>
          <Input
            id="gallery-download-pin"
            v-model="downloadPin.download_pin"
            type="text"
            maxlength="64"
            :placeholder="$t('galleryRecord.pinPlaceholder')"
            @blur="saveDownloadPin"
          />
          <p v-if="pinTooShort" class="m-0 text-small text-late">{{ $t('galleryRecord.pinTooShort') }}</p>
          <p v-else-if="downloadPin.errors.download_pin" class="m-0 text-small text-destructive">{{ downloadPin.errors.download_pin }}</p>
        </div>
      </section>

      <!-- 4. Erlaubt -->
      <section v-if="!gallery.isExternal" id="erlaubt" class="flex flex-col gap-4 border-b border-border pb-8">
        <h2 class="m-0 text-title font-semibold text-foreground">{{ $t('galleryRecord.settingsNav.erlaubt') }}</h2>

        <table class="w-full max-w-[460px] border-collapse text-body">
          <thead>
            <tr class="border-b border-border text-left text-small text-ink-2">
              <th class="py-2 font-normal" />
              <th v-for="audience in AUDIENCES" :key="audience" class="w-28 py-2 font-normal">
                {{ $t(`galleryRecord.permission.${audience}`) }}
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="action in ACTIONS" :key="action" class="border-b border-border">
              <td class="py-2 text-body text-foreground">{{ $t(`galleryRecord.permission.${action}`) }}</td>
              <td v-for="audience in AUDIENCES" :key="audience" class="py-2">
                <Checkbox
                  v-if="offered(audience, action)"
                  :id="`cb-perm-${audience}-${action}`"
                  :model-value="permissions[audience][action]"
                  :aria-label="`${$t(`galleryRecord.permission.${action}`)}, ${$t(`galleryRecord.permission.${audience}`)}`"
                  @update:model-value="(on) => togglePermission(audience, action, on)"
                />
                <span v-else class="text-small text-ink-2">{{ $t('galleryRecord.onlyClient') }}</span>
              </td>
            </tr>
          </tbody>
        </table>

        <div class="flex items-center gap-2">
          <Checkbox id="cb-intro" :model-value="introEnabled" @update:model-value="toggleIntro" />
          <Label variant="inline" for="cb-intro">{{ $t('galleryRecord.intro') }}</Label>
        </div>
      </section>

      <!-- 5. Ablauf und Vorab -->
      <section id="ablauf" class="flex flex-col gap-4 pb-4">
        <h2 class="m-0 text-title font-semibold text-foreground">{{ $t('galleryRecord.settingsNav.ablauf') }}</h2>

        <div class="grid grid-cols-2 gap-4 max-[640px]:grid-cols-1">
          <div class="flex min-w-0 flex-col gap-2">
            <Label for="gallery-expires-at">{{ $t('galleryRecord.onlineUntilField') }}</Label>
            <div class="flex flex-wrap items-center gap-2">
              <DatePicker id="gallery-expires-at" :model-value="general.expires_at" class="w-[160px]" @blur="saveExpiryOnBlur" />
              <Button type="button" variant="secondary" class="max-[640px]:h-11" @click="emit('extendExpiry')">
                {{ $t('galleries.action.extend') }}
              </Button>
            </div>
            <p v-if="gallery.eventDate" class="m-0 text-small text-ink-2">
              {{ $t('galleryRecord.eventDate') }}: {{ shortDate(gallery.eventDate) }}
            </p>
          </div>

          <div v-if="!gallery.isExternal" class="flex min-w-0 flex-col gap-2">
            <Label for="gallery-category">{{ $t('galleryRecord.category') }}</Label>
            <Select v-model="category.project_type_id" @update:model-value="saveCategory">
              <SelectTrigger id="gallery-category" class="w-full"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem :value="NO_CATEGORY">{{ $t('galleryRecord.categoryNone') }}</SelectItem>
                <SelectItem v-for="type in gallery.categories" :key="type.id" :value="type.id">{{ type.name }}</SelectItem>
              </SelectContent>
            </Select>
            <p v-if="category.errors.project_type_id" class="m-0 text-small text-destructive">{{ category.errors.project_type_id }}</p>
          </div>
        </div>

        <div v-if="!gallery.isExternal" class="grid grid-cols-3 gap-4 max-[640px]:grid-cols-1">
          <div class="flex min-w-0 flex-col gap-2">
            <Label for="gallery-album-limit">{{ $t('galleryRecord.albumLimit') }}</Label>
            <Input
              id="gallery-album-limit"
              v-model="album.album_limit"
              type="number"
              min="1"
              inputmode="numeric"
              @blur="saveAlbum"
            />
            <p v-if="album.errors.album_limit" class="m-0 text-small text-destructive">{{ album.errors.album_limit }}</p>
          </div>

          <div class="flex min-w-0 flex-col gap-2">
            <Label for="gallery-album-deadline">{{ $t('galleryRecord.albumDeadline') }}</Label>
            <DatePicker
              id="gallery-album-deadline"
              :model-value="album.album_deadline_on"
              class="w-full"
              @blur="saveAlbumDeadlineOnBlur"
            />
            <p v-if="album.errors.album_deadline_on" class="m-0 text-small text-destructive">{{ album.errors.album_deadline_on }}</p>
          </div>

          <div class="flex min-w-0 flex-col gap-2">
            <Label for="gallery-album-extra-price">{{ $t('galleryRecord.albumExtraPrice') }}</Label>
            <Input
              id="gallery-album-extra-price"
              v-model="album.album_extra_price"
              type="text"
              inputmode="decimal"
              placeholder="0,00"
              @blur="saveAlbum"
            />
            <p v-if="(album.errors as Record<string, string | undefined>).album_extra_price_cents" class="m-0 text-small text-destructive">
              {{ (album.errors as Record<string, string | undefined>).album_extra_price_cents }}
            </p>
          </div>
        </div>

        <div class="flex items-center gap-2">
          <Checkbox id="cb-expiry-reminder" :model-value="reminder.expiry_reminder" @update:model-value="saveReminder" />
          <Label variant="inline" for="cb-expiry-reminder">{{ $t('galleryRecord.expiryReminder') }}</Label>
        </div>

        <div v-if="!gallery.isExternal && gallery.canPublish && (gallery.prerelease || canPrerelease)" class="flex flex-wrap items-center gap-4 pt-2">
          <span class="text-body text-foreground">
            {{ $t(gallery.prerelease ? 'galleryRecord.prereleaseActive' : 'galleryRecord.prereleaseInactive') }}
          </span>
          <Button v-if="gallery.prerelease" type="button" variant="secondary" class="max-[640px]:h-11" @click="emit('stopPrerelease')">
            {{ $t('galleryRecord.prereleaseStop') }}
          </Button>
          <Button v-else type="button" variant="secondary" class="max-[640px]:h-11" @click="emit('startPrerelease')">
            {{ $t('galleryRecord.prerelease') }}
          </Button>
        </div>
      </section>
    </div>

    <!-- Right sticky summary aside (Board 52) -->
    <aside class="sticky top-6 flex flex-col gap-6 max-[900px]:static">
      <div class="flex flex-col gap-2">
        <h2 class="m-0 text-title font-semibold text-foreground max-[640px]:text-body">
          {{ $t('galleryRecord.presetAside.title') }}
        </h2>
        <template v-if="presetInfo">
          <p class="m-0 text-body font-semibold text-foreground">{{ presetInfo.name }}</p>
          <p class="m-0 text-small text-ink-2">{{ presetDeviationText }}</p>
        </template>
        <p v-else class="m-0 text-small text-ink-2">{{ $t('galleryRecord.presetAside.none') }}</p>

        <div class="mt-2 flex flex-col gap-2">
          <Button v-if="hasPresets" type="button" variant="secondary" class="w-full justify-center max-[640px]:h-11" @click="emit('applyPreset')">
            {{ $t('galleryRecord.presetAside.other') }}
          </Button>
          <Button type="button" variant="secondary" class="w-full justify-center max-[640px]:h-11" @click="emit('savePreset')">
            {{ $t('galleryRecord.presetAside.save') }}
          </Button>
        </div>
      </div>

      <div v-if="!gallery.isExternal" class="flex flex-col gap-2">
        <h2 class="m-0 text-title font-semibold text-foreground max-[640px]:text-body">
          {{ $t('galleryRecord.summary.forCouple') }}
        </h2>
        <dl class="m-0 grid grid-cols-[88px_minmax(0,1fr)] gap-x-2 gap-y-2 text-small">
          <dt class="text-ink-2">{{ $t('galleryRecord.summary.access') }}</dt>
          <dd class="m-0 text-foreground">
            {{ $t(liveArrival.access === 'password' ? 'galleryRecord.summary.accessPassword' : 'galleryRecord.summary.accessOpen') }}
          </dd>
          <dt class="text-ink-2">{{ $t('galleryRecord.summary.view') }}</dt>
          <dd class="m-0 text-foreground">{{ $t(`galleryRecord.viewMode.${liveArrival.viewMode}`) }}</dd>
          <dt class="text-ink-2">{{ $t('galleryRecord.summary.download') }}</dt>
          <dd class="m-0 text-foreground">{{ liveDownloadText }}</dd>
        </dl>
      </div>
    </aside>
  </div>
</template>
