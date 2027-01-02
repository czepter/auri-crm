<script setup lang="ts">
import { computed, onUnmounted, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { toast } from 'vue-sonner'
import { router, useForm } from '@inertiajs/vue3'
import { useOnline } from '@vueuse/core'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import Page from '@/ui/page/Page.vue'
import { ChoiceGroup } from '@/ui/choice-group'
import { Button } from '@/ui/button'
import { SectionTabs, type SectionTab } from '@/ui/section-tabs'
import { copyText } from '@/ui/copy-button'
import { HoldToConfirm } from '@/ui/hold-to-confirm'
import { AlertDialog, AlertDialogBody, AlertDialogCancel, AlertDialogContent, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { Input } from '@/ui/input'
import { Label } from '@/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'
import { useSkeletonSwap } from '@/ui/skeleton-swap'
import GalleryDesignFields from '@/admin/components/gallery/GalleryDesignFields.vue'
import GalleryPreview from '@/admin/components/gallery/GalleryPreview.vue'
import { complete } from '@/admin/lib/galleryDesign'
import GalleryAssetPicker from '@/admin/components/gallery/GalleryAssetPicker.vue'
import { copyCount, copyIds } from '@/admin/lib/galleryCopySelection'
import { titleMatches } from '@/admin/lib/galleryDelete'
import type { SelectionState } from '@/admin/lib/gallerySelection'
import GalleryCoverDialog from '@/admin/components/gallery/GalleryCoverDialog.vue'
import GalleryExtendDialog from '@/admin/components/gallery/GalleryExtendDialog.vue'
import GalleryHead, { type HeadAction } from '@/admin/components/gallery/GalleryHead.vue'
import GalleryQrDialog from '@/admin/components/gallery/GalleryQrDialog.vue'
import GallerySetDialogs, { type ManagedSet } from '@/admin/components/gallery/GallerySetDialogs.vue'
import type { Permissions } from '@/admin/lib/galleryPermissions'
import type { GalleryPresetStatus } from '@/admin/lib/gallerySummary'
import GallerySendDialog from '@/admin/components/gallery/GallerySendDialog.vue'
import { showPublish as showPublishRule, shareNotice as shareNoticeRule, showWithdraw as showWithdrawRule } from '@/admin/lib/galleryPublish'
import { xsrfHeader } from '@/admin/lib/multipartUpload'
import Images from '@/admin/pages/Galleries/panes/Images.vue'
import Selection, { type AlbumSelectionData } from '@/admin/pages/Galleries/panes/Selection.vue'
import Activity, { type ActivityData, type GalleryListRow } from '@/admin/pages/Galleries/panes/Activity.vue'
import Settings from '@/admin/pages/Galleries/panes/Settings.vue'

const { t } = useI18n()

const props = withDefaults(defineProps<{
  gallery: {
    id: string
    title: string | null
    slug: string
    url: string
    signinUrl: string | null
    guestImages: number
    eventDate: string | null
    viewPassword: string | null
    downloadPin: string | null
    requiresVerifiedEmail: boolean
    expiresAt: string | null
    design: Record<string, string> | null
    hasCover?: boolean
    coverFocal: { x: number; y: number } | null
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
    albumReminderAfterDays?: number | null
    invoices: { id: string; number: string; status: string; openAmount?: number }[]
    followsPlan: boolean
    deviates: boolean
    withdrawn: boolean
    expired?: boolean
    prerelease: boolean
    isExternal: boolean
    externalUrl: string | null
    externalPassword: string | null
    info: string | null
    canPublish: boolean
    canDelete: boolean
    copy: { done: number; total: number } | null
    canMail: boolean
    recipient: { name: string; email: string } | null
    mailBlocker?: string | null
    mailMessage?: string | null
    listedOnHome: boolean
    homePinned: boolean
    homeBlocker: 'locked' | 'draft' | 'withdrawn' | 'expired' | 'external' | null
    homeMode: 'none' | 'redirect' | 'overview'
    categoryId: string | null
    categories: { id: string; name: string }[]
  }
  siblings?: { id: string; title: string | null; assetCount: number; open: boolean }[]
  presets: App.Gallery.Data.GalleryPresetData[]
  figures: {
    published: number | null
    assets: number
    expiresAt: string | null
    marked: number
    downloaded: number
    viewed: number
    recent?: { viewed: number; marked: number; downloaded: number }
  }
  sets: { id: string; name: string; count: number; sortKey: string; sortDir: string; density: string; access: 'internal' | 'guests'; url: string }[]
  assets?: { id: string; key: string; setId: string; src: string; filename: string; width: number | null; height: number | null; isCover: boolean; favorites: number; published: boolean; private?: boolean }[]
  versions?: { version: number; publishedAt: string | null; assetCount: number }[]
  builds?: { id: string; size: string; status: string; parts: number; bytes: number }[]
  lists?: GalleryListRow[]
  albumSelection?: AlbumSelectionData | null
  activity?: ActivityData
  favoriteKeys?: string[] | null
  failedAssets?: { publicId: string; filename: string; error: string }[]
  pendingUploads?: { id: string; setId: string; filename: string; stage: 'transferring' | 'processing' | 'stalled'; size: number; modifiedAt: number }[]
  nav: App.Gallery.Data.GalleryNavData
  area: 'bilder' | 'auswahl' | 'gestaltung' | 'einstellungen' | 'aktivitaet'
  activeSetId: string | null
  settingsSection: string
}>(), {
  siblings: () => [],
  assets: () => [],
  versions: () => [],
  builds: () => [],
  lists: () => [],
  albumSelection: null,
  activity: () => ({ counts: { favorites: 0, comments: 0, hidden: 0, downloads: 0 }, events: [], favorites: [], hidden: [], task: { available: false, url: null } }),
  favoriteKeys: null,
  failedAssets: () => [],
  pendingUploads: () => [],
})

const tab = computed(() => props.area)

const TAB_ORDER = ['bilder', 'auswahl', 'einstellungen', 'gestaltung'] as const

const sectionTabs = computed<SectionTab[]>(() => {
  const byKey = new Map(props.nav.tabs.map((row) => [row.key, row]))
  return TAB_ORDER
    .map((key) => byKey.get(key))
    .filter((row): row is NonNullable<typeof row> => Boolean(row))
    .map((row) => ({
      key: row.key,
      label: t(row.label),
      href: row.href,
      count: row.key === 'auswahl' ? row.count : null,
    }))
})

const managedSets = computed<ManagedSet[]>(() => {
  const bilder = props.nav.tabs.find((row) => row.key === 'bilder')
  return (bilder?.children ?? [])
    .filter((child) => child.reorderable)
    .map((child) => ({
      key: child.key,
      label: child.label,
      count: child.count,
      description: child.description,
    }))
})

const cover = computed(() => props.assets.find((asset) => asset.isCover) ?? props.assets[0])
const beneath = computed(() => props.assets.filter((asset) => asset.id !== cover.value?.id).slice(0, 6))

const publishState = computed(() => ({
  deviates: props.gallery.deviates,
  withdrawn: props.gallery.withdrawn,
  expired: props.gallery.expired,
  published: props.figures.published,
  assets: props.figures.assets,
}))
const shareNotice = computed(() => shareNoticeRule(publishState.value))
const showPublish = computed(() => props.gallery.canPublish && showPublishRule(publishState.value))
const showWithdraw = computed(() => props.gallery.canPublish && showWithdrawRule(publishState.value))

const sharing = ref(false)
const sendTab = ref<'mail' | 'link'>('link')
const showingQr = ref(false)
const extendingExpiry = ref(false)

let opener: HTMLElement | null = null

function returnFocus(event: Event) {
  if (!opener?.isConnected) return
  event.preventDefault()
  opener.focus()
}

function openSend(target: 'mail' | 'link') {
  sendTab.value = target
  sharing.value = true
}

function publish() {
  if (props.gallery.canMail) return openSend('mail')

  router.post(`/galerien/${props.gallery.id}/veroeffentlichen`, {}, {
    preserveScroll: true,
    onError: (bag) => toast.error(Object.values(bag)[0] ?? t('galleryRecord.actionFailed')),
  })
}

function duplicate() {
  router.post(`/galerien/${props.gallery.id}/duplizieren`)
}

const withdrawing = ref(false)

function withdraw() {
  router.delete(`/galerien/${props.gallery.id}/veroeffentlichung`, {
    preserveScroll: true,
    onError: (bag) => toast.error(Object.values(bag)[0] ?? t('galleryRecord.actionFailed')),
    onHttpException: () => {
      toast.error(t('galleryRecord.withdrawFailed'))
      return false
    },
    onNetworkError: () => {
      toast.error(t('galleryRecord.withdrawUnknown'), { action: { label: t('galleryRecord.reload'), onClick: () => router.reload() } })
      return false
    },
  })
}

const choosingPrerelease = ref(false)
const prereleaseMode = ref<'version' | 'own'>('version')
const prereleaseSelection = ref<SelectionState>({ selected: new Set(), anchor: null })
const allAssetIds = computed(() => props.assets.map((asset) => asset.id))

watch([choosingPrerelease, prereleaseMode], ([open, mode]) => {
  if (open && mode === 'own' && props.assets.length === 0 && props.figures.assets > 0) router.reload({ only: ['assets'] })
})

function startPrerelease() {
  const own = prereleaseMode.value === 'own'

  router.post(`/galerien/${props.gallery.id}/pre-release`, { own, asset_ids: own ? copyIds(prereleaseSelection.value.selected, allAssetIds.value) : null }, {
    preserveScroll: true,
    onSuccess: () => (choosingPrerelease.value = false),
  })
}

const deleting = ref(false)
const typedTitle = ref('')

function destroy() {
  router.delete(`/galerien/${props.gallery.id}`, { data: { title: typedTitle.value } })
}

function resumeCopy() {
  router.post(`/galerien/${props.gallery.id}/kopie-fortsetzen`, {}, { preserveScroll: true })
}

function requestArchive() {
  router.post('/einstellungen/export/archiv', { gallery: props.gallery.id }, { preserveScroll: true })
}

function stopPrerelease() {
  router.delete(`/galerien/${props.gallery.id}/pre-release`, { preserveScroll: true })
}

async function mintPreviewUrl(path: string): Promise<string | null> {
  const response = await fetch(`/galerien/${props.gallery.id}/${path}`, {
    method: 'POST',
    headers: { ...xsrfHeader(), Accept: 'application/json' },
  })

  return response.ok ? ((await response.json()) as { url: string }).url : null
}

const actionStatus = ref<{ ok: boolean; message: string; url?: string } | null>(null)
let actionStatusTimer: ReturnType<typeof setTimeout> | undefined

function flashStatus(ok: boolean, message: string, url?: string) {
  clearTimeout(actionStatusTimer)
  actionStatus.value = { ok, message, url }
  if (!url) {
    actionStatusTimer = setTimeout(() => (actionStatus.value = null), 3000)
  }
}

async function createPreviewLink() {
  const url = await mintPreviewUrl('vorschau-link')
  if (!url) {
    flashStatus(false, t('galleryRecord.actionFailed'))
    return
  }

  if (await copyText(url)) flashStatus(true, t('gallery.copied'))
  else flashStatus(false, t('galleryRecord.actionFailed'), url)
}

const savingPreset = ref(false)
const presetForm = useForm({ name: props.gallery.title ?? '' })

function saveAsPreset() {
  presetForm.post(`/galerien/${props.gallery.id}/vorlage`, {
    preserveScroll: true,
    onSuccess: () => (savingPreset.value = false),
  })
}

const applyingPreset = ref(false)
const applyForm = useForm({ gallery_preset_id: '' })

const selectedPreset = computed(() => props.presets.find((row) => row.id === applyForm.gallery_preset_id) ?? null)
const presetChanges = computed(() => {
  const preset = selectedPreset.value
  if (!preset) return []

  const onOff = (value: boolean) => t(value ? 'galleryPresets.on' : 'galleryPresets.off')
  const changes: string[] = []
  if (preset.design !== null) changes.push(t('galleryRecord.tab.gestaltung'))
  if (preset.downloadsEnabled !== null) changes.push(`${t('galleryRecord.settingsNav.download')}: ${onOff(preset.downloadsEnabled)}`)
  if (preset.listsEnabled !== null) changes.push(`${t('galleryRecord.settingsNav.listen')}: ${onOff(preset.listsEnabled)}`)
  if (preset.commentsEnabled !== null) changes.push(`${t('galleryRecord.settingsNav.kommentare')}: ${onOff(preset.commentsEnabled)}`)

  return changes
})

function applyPreset() {
  applyForm.post(`/galerien/${props.gallery.id}/vorlage-anwenden`, {
    preserveScroll: true,
    onSuccess: () => (applyingPreset.value = false),
  })
}

const savedDesign = ref(complete(props.gallery.design))
const design = useForm({ design: complete(props.gallery.design) })
const designDirty = computed(() => JSON.stringify(design.design) !== JSON.stringify(savedDesign.value))

watch(
  () => props.gallery.design,
  (next) => {
    const resolved = complete(next)
    if (!designDirty.value) {
      design.design = { ...resolved }
    }
    savedDesign.value = { ...resolved }
  },
  { deep: true },
)

function resetDesign() {
  design.design = { ...savedDesign.value }
}

function saveDesign() {
  design.patch(`/galerien/${props.gallery.id}`, {
    preserveScroll: true,
    onSuccess: () => {
      savedDesign.value = { ...design.design }
    },
  })
}

function saveFocal(focal: { x: number; y: number }) {
  router.patch(`/galerien/${props.gallery.id}/titelbild`, { asset_id: cover.value.id, focal_x: focal.x, focal_y: focal.y }, { preserveScroll: true })
}

const changingCover = ref(false)
const imagesPane = useTemplateRef<InstanceType<typeof Images>>('imagesPane')
const setDialogs = useTemplateRef<InstanceType<typeof GallerySetDialogs>>('setDialogs')

const HEAD: Record<HeadAction, () => unknown> = {
  share: () => openSend(props.gallery.canMail ? 'mail' : 'link'),
  publish,
  withdraw: () => (withdrawing.value = true),
  previewLink: createPreviewLink,
  duplicate,
  savePreset: () => (savingPreset.value = true),
  applyPreset: () => (applyingPreset.value = true),
  startPrerelease: () => (choosingPrerelease.value = true),
  stopPrerelease,
  delete: () => {
    typedTitle.value = ''
    deleting.value = true
  },
  resumeCopy,
  upload: () => imagesPane.value?.triggerUpload(),
  changeCover: () => (changingCover.value = true),
  resetDesign,
  saveDesign,
  acceptSelection: () => {
    const url = props.albumSelection?.list?.acceptUrl
    if (url) router.post(url, {}, { preserveScroll: true })
  },
  reopenSelection: () => {
    const url = props.albumSelection?.list?.reopenUrl
    if (url) router.post(url, {}, { preserveScroll: true })
  },
  downloadSelection: () => {
    const url = props.albumSelection?.list?.downloadUrl
    if (url) router.post(url, {}, { preserveScroll: true })
  },
}

function onHead(name: HeadAction, from: HTMLElement | null) {
  opener = from
  HEAD[name]()
}

const online = useOnline()

const loading = ref(false)
const failedVisit = ref<URL | null>(null)
const skeleton = useSkeletonSwap(loading)
let pending: URL | null = null

const stopListening = [
  router.on('start', ({ detail: { visit } }) => {
    if (visit.async || visit.method !== 'get') return
    const bilder = `/galerien/${props.gallery.id}/bilder`
    pending = visit.url.pathname === bilder || visit.url.pathname.startsWith(`${bilder}/`) ? visit.url : null
    failedVisit.value = null
    loading.value = pending !== null && props.area !== 'bilder'
  }),
  router.on('finish', ({ detail: { visit } }) => {
    if (visit.async || visit.method !== 'get') return
    pending = null
    loading.value = false
  }),
  router.on('httpException', (event) => {
    if (pending === null || event.detail.response.status < 500) return
    event.preventDefault()
    failedVisit.value = pending
  }),
  router.on('networkError', (event) => {
    if (pending === null) return
    event.preventDefault()
    failedVisit.value = pending
  }),
]

onUnmounted(() => stopListening.forEach((stop) => stop()))

const SKELETON = [1.5, 0.67, 1.5, 1.5, 0.67, 1.5, 0.67, 1.5, 1.5, 0.67, 1.5, 1.5]
</script>

<template>
  <AdminLayout active="galerien">
    <Page wide>
      <div data-tokens class="flex min-h-screen min-w-0 flex-1 flex-col">
        <GalleryHead
          :gallery="gallery"
          :area="area"
          :state="publishState"
          :expires-at="figures.expiresAt"
          :publishable="showPublish"
          :withdrawable="showWithdraw"
          :has-presets="presets.length > 0"
          :design-dirty="designDirty"
          :design-processing="design.processing"
          :album-selection="albumSelection"
          :status="actionStatus"
          @action="onHead"
        />

        <div class="px-8 max-[640px]:px-4">
          <SectionTabs :tabs="sectionTabs" :active="area" :aria-label="gallery.title ?? $t('galleries.title')" />
        </div>

        <GallerySendDialog
          v-model:open="sharing"
          v-model:tab="sendTab"
          :gallery="gallery"
          :sets="sets"
          :total="figures.assets"
          :recipient="gallery.recipient"
          :publishable="showPublish"
          :notice="shareNotice"
          @close-auto-focus="returnFocus"
        />
        <GalleryQrDialog v-model:open="showingQr" :gallery="gallery" />
        <GalleryExtendDialog v-model:open="extendingExpiry" :gallery="gallery" />
        <GalleryCoverDialog v-model:open="changingCover" :gallery-id="gallery.id" :assets="assets" />
        <GallerySetDialogs ref="setDialogs" :gallery-id="gallery.id" :sets="managedSets" :active-set-id="activeSetId" />

        <AlertDialog v-model:open="withdrawing">
          <AlertDialogContent @close-auto-focus="returnFocus">
            <AlertDialogHeader>
              <AlertDialogTitle>{{ $t('galleryRecord.withdrawTitle') }}</AlertDialogTitle>
            </AlertDialogHeader>
            <AlertDialogBody>{{ $t('galleryRecord.withdrawBody') }}</AlertDialogBody>
            <AlertDialogFooter>
              <Button type="button" tone="destructive" @click="withdrawing = false; withdraw()">{{ $t('galleryRecord.withdraw') }}</Button>
              <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>

        <AlertDialog v-model:open="deleting">
          <AlertDialogContent @close-auto-focus="returnFocus">
            <AlertDialogHeader>
              <AlertDialogTitle>{{ $t('galleryRecord.deleteTitle') }}</AlertDialogTitle>
            </AlertDialogHeader>
            <AlertDialogBody class="flex flex-col gap-2">
              <Button type="button" variant="outline" class="self-start" @click="requestArchive">{{ $t('galleryRecord.deleteArchive') }}</Button>
              <div v-if="gallery.title" class="flex flex-col gap-2">
                <Label for="gallery-delete-title">{{ $t('galleryRecord.deleteConfirm', { title: gallery.title }) }}</Label>
                <Input id="gallery-delete-title" v-model="typedTitle" type="text" autocomplete="off" />
              </div>
            </AlertDialogBody>
            <AlertDialogFooter>
              <HoldToConfirm tone="destructive" :disabled="!titleMatches(typedTitle, gallery.title)" @confirm="deleting = false; destroy()">{{ $t('common.delete') }}</HoldToConfirm>
              <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>

        <Dialog v-model:open="choosingPrerelease">
          <DialogContent @close-auto-focus="returnFocus">
            <DialogHeader>
              <DialogTitle>{{ $t('galleryRecord.prerelease') }}</DialogTitle>
            </DialogHeader>

            <DialogBody>
              <ChoiceGroup
                v-model="prereleaseMode"
                :options="(['version', 'own'] as const).map((value) => ({ value, label: $t(`galleryRecord.prereleaseMode.${value}`) }))"
              />
              <template v-if="prereleaseMode === 'own' && assets.length">
                <p class="mt-4 text-small text-ink-2">{{ $t('galleryRecord.prereleasePick', { count: copyCount(prereleaseSelection.selected, allAssetIds) }) }}</p>
                <GalleryAssetPicker v-model="prereleaseSelection" :assets="assets" class="mt-2" />
              </template>
            </DialogBody>

            <DialogFooter>
              <Button class="ml-auto" type="button" @click="startPrerelease">{{ $t('galleryRecord.prereleaseStart') }}</Button>
              <DialogClose as-child>
                <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
              </DialogClose>
            </DialogFooter>
          </DialogContent>
        </Dialog>

        <Dialog v-model:open="savingPreset">
          <DialogContent @close-auto-focus="returnFocus">
            <DialogHeader>
              <DialogTitle>{{ $t('galleryRecord.saveAsPreset') }}</DialogTitle>
            </DialogHeader>

            <DialogBody>
              <form id="gallery-preset-form" class="flex flex-col gap-2" @submit.prevent="saveAsPreset">
                <Label for="preset-name">{{ $t('galleryPresets.nameField') }}</Label>
                <Input id="preset-name" v-model="presetForm.name" type="text" maxlength="120" required />
                <p v-if="presetForm.errors.name" class="text-small text-destructive">{{ presetForm.errors.name }}</p>
              </form>
            </DialogBody>

            <DialogFooter>
              <Button class="ml-auto" type="submit" form="gallery-preset-form" :disabled="presetForm.processing">
                {{ $t('common.save') }}
              </Button>
              <DialogClose as-child>
                <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
              </DialogClose>
            </DialogFooter>
          </DialogContent>
        </Dialog>

        <Dialog v-model:open="applyingPreset">
          <DialogContent @close-auto-focus="returnFocus">
            <DialogHeader>
              <DialogTitle>{{ $t('galleryRecord.applyPreset') }}</DialogTitle>
            </DialogHeader>

            <DialogBody>
              <form id="gallery-preset-apply-form" class="flex flex-col gap-2" @submit.prevent="applyPreset">
                <Label for="preset-apply">{{ $t('galleryRecord.applyPresetField') }}</Label>
                <Select v-model="applyForm.gallery_preset_id" required>
                  <SelectTrigger id="preset-apply"><SelectValue :placeholder="$t('galleryRecord.applyPresetPlaceholder')" /></SelectTrigger>
                  <SelectContent>
                    <SelectItem v-for="preset in presets" :key="preset.id" :value="preset.id">{{ preset.name }}</SelectItem>
                  </SelectContent>
                </Select>
                <p v-if="presetChanges.length" class="text-small text-ink-2">
                  {{ $t('galleryRecord.applyPresetChanges') }} {{ presetChanges.join(', ') }}
                </p>
              </form>
            </DialogBody>

            <DialogFooter>
              <Button class="ml-auto" type="submit" form="gallery-preset-apply-form" :disabled="applyForm.processing">
                {{ $t('galleryRecord.applyPreset') }}
              </Button>
              <DialogClose as-child>
                <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
              </DialogClose>
            </DialogFooter>
          </DialogContent>
        </Dialog>

        <div class="flex min-w-0 flex-1 flex-col">
          <div v-if="failedVisit" class="m-auto flex flex-col items-center gap-4 p-6 text-center" role="alert">
            <h2 class="m-0 text-title font-semibold">{{ $t('galleryRecord.errorTitle') }}</h2>
            <Button type="button" class="text-body max-[640px]:h-11" @click="router.visit(failedVisit.href)">{{ $t('galleryRecord.errorRetry') }}</Button>
          </div>
          <ul v-else-if="skeleton" class="m-0 flex list-none flex-wrap gap-2 p-6 max-[640px]:gap-1 max-[640px]:px-4" aria-busy="true" :aria-label="$t('galleryRecord.loading')">
            <li
              v-for="(ratio, index) in SKELETON"
              :key="index"
              class="h-48 animate-pulse rounded-[4px] bg-sunk-2 motion-reduce:animate-none max-[640px]:h-32"
              :style="{ flex: `${ratio} 1 ${ratio * 192}px` }"
            />
          </ul>
          <template v-else-if="tab === 'bilder'">
            <Images
              v-if="!gallery.isExternal"
              ref="imagesPane"
              :gallery="gallery"
              :sets="sets"
              :assets="assets"
              :active-set-id="activeSetId"
              :failed-assets="failedAssets"
              :pending-uploads="pendingUploads"
              :favorite-keys="favoriteKeys"
              :recent="figures.recent"
              :online="online"
              @set-action="setDialogs?.run($event)"
              @add-set="setDialogs?.add($event)"
              @open-qr="showingQr = true"
            />
          </template>
          <template v-else-if="tab === 'auswahl'">
            <Selection
              v-if="albumSelection"
              :gallery-id="gallery.id"
              :selection="albumSelection"
            />
          </template>
          <div v-else-if="tab === 'gestaltung'" class="grid min-w-0 flex-1 grid-cols-[minmax(0,1fr)_380px] items-start gap-8 px-8 pt-6 pb-12 max-[1024px]:grid-cols-1 max-[640px]:px-4 max-[640px]:pt-4">
            <section class="min-w-0">
              <GalleryDesignFields
                v-model="design.design"
                :cover="cover?.src ? { src: cover.src, focal: gallery.coverFocal } : null"
                @focal="saveFocal"
              />
            </section>

            <div class="min-w-0">
              <GalleryPreview
                :design="design.design"
                :offers="gallery.offers"
                :asset-count="figures.assets"
                :can-share="gallery.permissions.client.share || gallery.permissions.guest.share"
                :photos="cover?.src ? { cover: `${cover.src}?w=1200&fmt=jpeg`, focal: gallery.coverFocal, rest: beneath.map((asset) => `${asset.src}?w=400&fmt=jpeg`) } : null"
                :title="gallery.title ?? ''"
                :url="gallery.url"
              />

              <div class="mt-4 flex items-center justify-end">
                <a class="text-small whitespace-nowrap text-ring no-underline hover:underline" :href="gallery.url">{{ $t('galleryRecord.openLive') }}</a>
              </div>
            </div>
          </div>

          <div v-else-if="tab === 'einstellungen'" class="flex min-w-0 flex-1">
            <Settings
              :gallery="gallery"
              :siblings="siblings"
              :settings-section="settingsSection"
              :has-presets="presets.length > 0"
              :can-prerelease="figures.published === null"
              @apply-preset="applyingPreset = true"
              @save-preset="savingPreset = true"
              @start-prerelease="choosingPrerelease = true"
              @stop-prerelease="stopPrerelease"
              @extend-expiry="extendingExpiry = true"
            />
          </div>

          <div v-else class="flex min-w-0 px-8 pt-6 pb-8 max-[640px]:px-4">
            <Activity :gallery-id="gallery.id" :activity="activity" :builds="builds" :lists="lists" :versions="versions" :figures="figures" />
          </div>
        </div>
      </div>
    </Page>
  </AdminLayout>
</template>
