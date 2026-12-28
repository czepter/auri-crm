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
import GalleryHead, { type HeadAction } from '@/admin/components/gallery/GalleryHead.vue'
import type { Permissions } from '@/admin/lib/galleryPermissions'
import GallerySendDialog from '@/admin/components/gallery/GallerySendDialog.vue'
import GalleryNav from '@/admin/components/gallery/GalleryNav.vue'
import { showPublish as showPublishRule, shareNotice as shareNoticeRule, showWithdraw as showWithdrawRule } from '@/admin/lib/galleryPublish'
import { xsrfHeader } from '@/admin/lib/multipartUpload'
import Images from '@/admin/pages/Galleries/panes/Images.vue'
import Activity, { type ActivityData, type GalleryListRow } from '@/admin/pages/Galleries/panes/Activity.vue'
import Settings from '@/admin/pages/Galleries/panes/Settings.vue'

const { t } = useI18n()

// Was nicht zum offenen Bereich gehört, reist nicht mit — Inertia holt es
// beim Wechsel als Teillieferung nach. Deshalb sind diese Blätter optional
// und nicht etwa manchmal leer.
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
    coverFocal: { x: number; y: number } | null
    offers: { downloads: boolean; lists: boolean; comments: boolean }
    permissions: Permissions
    introEnabled: boolean
    studioName: string | null
    viewMode: 'none' | 'text' | 'logo' | 'locked'
    watermarkText: string | null
    downloadRule: 'open' | 'after_payment' | 'off'
    downloadInvoiceId: string | null
    downloadSizes: ('original' | 'web')[]
    expiryReminder: boolean
    albumLimit: number | null
    invoices: { id: string; number: string; status: string }[]
    followsPlan: boolean
    deviates: boolean
    withdrawn: boolean
    expired: boolean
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
  }
  sets: { id: string; name: string; count: number; sortKey: string; sortDir: string; density: string; access: 'internal' | 'guests'; url: string }[]
  assets?: { id: string; key: string; setId: string; src: string; filename: string; width: number | null; height: number | null; isCover: boolean; favorites: number; published: boolean; private?: boolean }[]
  versions?: { version: number; publishedAt: string | null; assetCount: number }[]
  builds?: { id: string; size: string; status: string; parts: number; bytes: number }[]
  lists?: GalleryListRow[]
  activity?: ActivityData
  favoriteKeys?: string[] | null
  failedAssets?: { publicId: string; filename: string; error: string }[]
  pendingUploads?: { id: string; setId: string; filename: string; stage: 'transferring' | 'processing' | 'stalled'; size: number; modifiedAt: number }[]
  // Bereich, Set und Abschnitt kommen aus dem Pfad. Als ref() warf jedes
  // Neuladen den Menschen zurück auf Bilder/Alle.
  nav: App.Gallery.Data.GalleryNavData
  area: 'bilder' | 'gestaltung' | 'einstellungen' | 'aktivitaet'
  activeSetId: string | null
  settingsSection: 'zugang' | 'download' | 'darstellung'
}>(), {
  siblings: () => [],
  assets: () => [],
  versions: () => [],
  builds: () => [],
  lists: () => [],
  activity: () => ({ counts: { favorites: 0, comments: 0, hidden: 0, downloads: 0 }, events: [], favorites: [], hidden: [], task: { available: false, url: null } }),
  favoriteKeys: null,
  failedAssets: () => [],
  pendingUploads: () => [],
})

const tab = computed(() => props.area)

// Was der Gast oben sieht, ist das Titelbild — nicht das erste Bild der
// Liste. Solange keins gesetzt ist, greift dieselbe Regel wie im Betrachter:
// das erste. Der Rest der Vorschau ist die Reihe darunter, also alles ohne
// das Titelbild.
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

// Wer aus einem Menü kommt, hat nach dem Schließen nur noch dessen Auslöser.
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

// Die Bilder gehören nur zu zwei Bereichen; hier werden sie erst bei Bedarf nachgeladen.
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

// R31: JSON, not Inertia — each mints a pass and hands back the guest url,
// nothing here reloads the page.
async function mintPreviewUrl(path: string): Promise<string | null> {
  const response = await fetch(`/galerien/${props.gallery.id}/${path}`, {
    method: 'POST',
    headers: { ...xsrfHeader(), Accept: 'application/json' },
  })

  return response.ok ? ((await response.json()) as { url: string }).url : null
}

// Minor (fix round 1): a failed mint (403, stale CSRF, network) used to be a
// silent no-op — no tab, nothing copied, nothing said — and a successful
// copy gave no confirmation either, so the studio could not tell one from
// the other. actionStatus is the one place both outcomes surface, next to
// the buttons that triggered them. `url` is set only when a link exists but
// could not be copied — shown selectable rather than lost, and left on
// screen (no auto-clear) until the next action replaces it.
const actionStatus = ref<{ ok: boolean; message: string; url?: string } | null>(null)
let actionStatusTimer: ReturnType<typeof setTimeout> | undefined

function flashStatus(ok: boolean, message: string, url?: string) {
  clearTimeout(actionStatusTimer)
  actionStatus.value = { ok, message, url }
  if (!url) {
    actionStatusTimer = setTimeout(() => (actionStatus.value = null), 3000)
  }
}

// Fix round 3: `await navigator.clipboard?.writeText(url)` used to await
// undefined outright when the browser offered no Clipboard API (any
// non-secure context) — the optional chain short-circuits the call, but
// `await` sits outside it, so execution reached flashStatus(true, …)
// regardless and reported a copy that never happened, onto a link that
// then existed nowhere at all. Checked explicitly instead, and the link
// itself is shown when it cannot be copied — a link the studio can select
// beats a message about one it cannot.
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

// Important (fix round 1): downloads/lists/comments go live the instant
// this posts on an already-published gallery — unlike design, which only
// creates a draft deviation until the next Veröffentlichen. The dialog
// names exactly what the chosen preset will overwrite, the same way
// Create.vue's own fields already do by reflecting the preset's values.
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

const design = useForm({ design: complete(props.gallery.design) })

function saveDesign() {
  design.patch(`/galerien/${props.gallery.id}`, { preserveScroll: true })
}

function saveFocal(focal: { x: number; y: number }) {
  router.patch(`/galerien/${props.gallery.id}/titelbild`, { asset_id: cover.value.id, focal_x: focal.x, focal_y: focal.y }, { preserveScroll: true })
}

const changingCover = ref(false)

const HEAD: Record<HeadAction, () => unknown> = {
  share: () => openSend('link'),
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
}

function onHead(name: HeadAction, from: HTMLElement | null) {
  opener = from
  HEAD[name]()
}

const online = useOnline()
const galleryNav = useTemplateRef<InstanceType<typeof GalleryNav>>('galleryNav')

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
    <div data-tokens class="flex h-screen min-w-0 flex-1 flex-col max-[640px]:h-auto">
      <GalleryHead
        :gallery="gallery"
        :state="publishState"
        :expires-at="figures.expiresAt"
        :publishable="showPublish"
        :withdrawable="showWithdraw"
        :has-presets="presets.length > 0"
        :status="actionStatus"
        @action="onHead"
      />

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
      <GalleryCoverDialog v-model:open="changingCover" :gallery-id="gallery.id" :assets="assets" />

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
              <p v-if="presetForm.errors.name" class="text-small  text-destructive">{{ presetForm.errors.name }}</p>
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
              <p v-if="presetChanges.length" class="text-small  text-faint">
                {{ $t('galleryRecord.applyPresetChanges') }} {{ presetChanges.join(' · ') }}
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

      <div class="flex min-h-0 flex-1 max-[640px]:flex-col">
        <GalleryNav
          ref="galleryNav"
          :nav="nav"
          :area="area"
          :active-set-id="activeSetId"
          :gallery-id="gallery.id"
          @change-cover="changingCover = true"
        />

        <div class="flex min-w-0 flex-1 flex-col overflow-y-auto max-[640px]:overflow-visible">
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
              :gallery="gallery"
              :sets="sets"
              :assets="assets"
              :active-set-id="activeSetId"
              :failed-assets="failedAssets"
              :pending-uploads="pendingUploads"
              :favorite-keys="favoriteKeys"
              :online="online"
              @set-action="galleryNav?.run($event)"
              @add-set="galleryNav?.add($event)"
            />
          </template>
          <!-- Gestaltung: choosing without seeing is guessing, so the choice is
               on the left and the result on the right. -->
          <div v-else-if="tab === 'gestaltung'" class="flex min-w-0 flex-auto max-[640px]:flex-col">
            <div class="w-[360px] flex-none pt-4 pr-4 pb-6 pl-8 max-[640px]:w-auto max-[640px]:pl-4">
              <GalleryDesignFields
                v-model="design.design"
                :cover="cover?.src ? { src: cover.src, focal: gallery.coverFocal } : null"
                @focal="saveFocal"
                @update:model-value="saveDesign"
              />
            </div>

            <div class="min-w-0 flex-1 bg-sunk px-6 pt-4 pb-6">
              <GalleryPreview
                :design="design.design"
                :offers="gallery.offers"
                :photos="cover?.src ? { cover: `${cover.src}?w=1200&fmt=jpeg`, focal: gallery.coverFocal, rest: beneath.map((asset) => `${asset.src}?w=400&fmt=jpeg`) } : null"
                :title="gallery.title ?? ''"
                :url="gallery.url"
              />

              <div class="mt-4 flex items-center gap-2">
                <a class="ml-auto text-small  whitespace-nowrap text-ring no-underline hover:underline" :href="gallery.url">{{ $t('galleryRecord.openLive') }}</a>
              </div>
            </div>
          </div>

          <!-- Einstellungen: Pixieset's General Settings shape — a
               sub-navigation in the rail, one labelled section at a time here. -->
          <div v-else-if="tab === 'einstellungen'" class="flex min-w-0 px-6 pt-6 pb-8 max-[640px]:px-4">
            <Settings :gallery="gallery" :siblings="siblings" :settings-section="settingsSection" />
          </div>

          <div v-else class="flex min-w-0 px-6 pt-6 pb-8">
            <Activity :gallery-id="gallery.id" :activity="activity" :builds="builds" :lists="lists" :versions="versions" :figures="figures" />
          </div>
        </div>
      </div>
    </div>
    </Page>
  </AdminLayout>
</template>
