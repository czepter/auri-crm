<script setup lang="ts">
import { Button } from '@/ui/button'
import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/ui/alert-dialog'
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { useLocalStorage, useMediaQuery } from '@vueuse/core'
import { Plus, TriangleAlert, Users } from 'lucide-vue-next'
import { applyClick, uploadTarget, type SelectionState } from '@/admin/lib/gallerySelection'
import { abortUpload, checkDuplicates, StorageUnavailableError, UploadError, uploadFile } from '@/admin/lib/multipartUpload'
import { droppedFiles } from '@/admin/lib/droppedFiles'
import { arrivalSummary } from '@/admin/lib/gallerySummary'
import type { Permissions } from '@/admin/lib/galleryPermissions'
import { formatEurosRounded } from '@/lib/money'
import AssetLightbox from '@/admin/components/gallery/AssetLightbox.vue'
import DropZone from '@/admin/components/gallery/DropZone.vue'
import DuplicateDialog from '@/admin/components/gallery/DuplicateDialog.vue'
import GallerySetMenu from '@/admin/components/gallery/GallerySetMenu.vue'
import PhotoGrid, { type Photo } from '@/admin/components/gallery/PhotoGrid.vue'
import SelectionBar from '@/admin/components/gallery/SelectionBar.vue'
import SetPickerDialog from '@/admin/components/gallery/SetPickerDialog.vue'
import UploadTray, { type TrayRow } from '@/admin/components/gallery/UploadTray.vue'
import { ChoiceGroup } from '@/ui/choice-group'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/ui/select'

interface AssetRow extends Photo {
  key: string
  setId: string
  published: boolean
}

interface SetRow {
  id: string
  name: string
  count: number
  sortKey: string
  density: string
  access: 'internal' | 'guests'
}

interface PendingUploadRow {
  id: string
  setId: string
  filename: string
  stage: 'transferring' | 'processing' | 'stalled'
  size: number
  modifiedAt: number
}

interface SummaryGallery {
  id: string
  viewPassword?: string | null
  viewMode?: 'none' | 'text' | 'logo' | 'locked'
  downloadRule?: 'open' | 'after_payment' | 'off'
  downloadSizes?: ('original' | 'web')[]
  downloadBlockedByPayment?: boolean
  downloadInvoiceOpenAmount?: number | null
  requiresVerifiedEmail?: boolean
  permissions?: Permissions
}

interface RecentFigures {
  viewed: number
  marked: number
  downloaded: number
}

type SetAction =
  | { action: 'edit' | 'remove'; setId: string; opener: HTMLElement }
  | { action: 'move'; setId: string; by: -1 | 1 }

const props = withDefaults(defineProps<{
  gallery: SummaryGallery
  sets: SetRow[]
  assets: AssetRow[]
  activeSetId: string | null
  failedAssets: { publicId: string; filename: string; error: string }[]
  pendingUploads: PendingUploadRow[]
  favoriteKeys?: string[] | null
  recent?: RecentFigures
  online?: boolean
}>(), {
  favoriteKeys: null,
  recent: () => ({ viewed: 0, marked: 0, downloaded: 0 }),
  online: true,
})

const emit = defineEmits<{
  setAction: [payload: SetAction]
  addSet: [opener: HTMLElement]
  openQr: []
}>()

const { t } = useI18n()

const narrow = useMediaQuery('(max-width: 640px)')
const activeSet = computed(() => props.sets.find((row) => row.id === props.activeSetId) ?? null)
const activeSetIndex = computed(() => props.sets.findIndex((row) => row.id === props.activeSetId))
const setNames = computed(() => new Map(props.sets.map((row) => [row.id, row.name])))

// gallery_grid_prefs is keyed per set, and Alle is not a set (R21).
const allSize = useLocalStorage('galerie.bildgroesse', 'medium')
const size = computed(() => activeSet.value?.density ?? allSize.value)

const inView = computed(() =>
  props.activeSetId === null ? props.assets : props.assets.filter((asset) => asset.setId === props.activeSetId),
)
const favoriteCount = computed(() => inView.value.filter((asset) => asset.favorites > 0).length)

const hasSummary = computed(() => props.gallery.viewMode !== undefined && props.gallery.permissions !== undefined)

const arrival = computed(() => {
  if (!hasSummary.value) return null

  return arrivalSummary({
    viewPassword: props.gallery.viewPassword ?? null,
    viewMode: props.gallery.viewMode ?? 'none',
    downloadRule: props.gallery.downloadRule ?? 'open',
    downloadSizes: props.gallery.downloadSizes ?? ['original', 'web'],
    downloadBlockedByPayment: props.gallery.downloadBlockedByPayment ?? false,
    downloadInvoiceOpenAmount: props.gallery.downloadInvoiceOpenAmount ?? null,
    requiresVerifiedEmail: props.gallery.requiresVerifiedEmail ?? false,
    permissions: props.gallery.permissions!,
  })
})

const downloadSummaryText = computed(() => {
  if (!arrival.value) return ''
  if (arrival.value.downloadRule === 'off') return t('galleryRecord.summary.downloadOff')

  const parts: string[] = []
  if (arrival.value.downloadRule === 'after_payment') {
    parts.push(t('galleryRecord.summary.downloadAfterPayment'))
    if (arrival.value.downloadBlockedByPayment && arrival.value.downloadInvoiceOpenAmount) {
      parts.push(t('galleryRecord.invoiceOpenAmount', { amount: formatEurosRounded(arrival.value.downloadInvoiceOpenAmount) }))
    }
  } else {
    parts.push(t('galleryRecord.summary.downloadOpen'))
  }

  if (arrival.value.downloadSizes.length > 0) {
    parts.push(arrival.value.downloadSizes.map((s) => t(`galleryRecord.sizeOption.${s}`)).join(' & '))
  }

  return parts.join(', ')
})

const guestSummaryText = computed(() => {
  if (!arrival.value) return ''
  if (arrival.value.guestActions.length === 0) return t('galleryRecord.summary.guestsViewOnly')

  return arrival.value.guestActions.map((action) => t(`galleryRecord.permission.${action}`)).join(', ')
})

const tray = ref<TrayRow[]>([])
const resent = ref(new Map<string, File>())
const resending = computed(
  () => new Set([...resent.value].filter(([, file]) => tray.value.some((row) => row.file === file && row.status !== 'error')).map(([id]) => id)),
)

const sections = computed(() => {
  const keys = props.favoriteKeys === null ? null : new Set(props.favoriteKeys)

  return props.sets
    .map((set, index) => ({
      set,
      index,
      assets: props.assets.filter((asset) => asset.setId === set.id && (keys === null || keys.has(asset.key))),
      pending: props.pendingUploads.filter((upload) => upload.setId === set.id && upload.stage !== 'stalled'),
      stalled: props.pendingUploads.filter((upload) => upload.setId === set.id && upload.stage === 'stalled' && !resending.value.has(upload.id)),
    }))
    .filter((section) => (props.activeSetId === null || section.set.id === props.activeSetId) && (keys === null || section.assets.length > 0))
})

const blank = computed(() => props.assets.length === 0 && props.pendingUploads.length === 0)
const emptyTarget = computed(() => uploadTarget(props.sets, props.activeSetId) ?? props.sets[0]?.id ?? null)

const expanded = ref(new Set<string>())
const limits = ref<Record<string, number>>({})
const onScreen = computed(() => sections.value.flatMap((section) => section.assets.slice(0, limits.value[section.set.id])))

const pane = ref<HTMLElement | null>(null)
const selection = ref<SelectionState>({ selected: new Set(), anchor: null })
let lastToggled = ''

function toggle(asset: Photo, event: MouseEvent) {
  lastToggled = asset.id
  selection.value = applyClick(
    selection.value,
    onScreen.value.map((row) => row.id),
    asset.id,
    { shift: event.shiftKey, meta: true },
  )
}

function open(asset: Photo, event: MouseEvent) {
  if (selection.value.selected.size > 0) toggle(asset, event)
  else lightboxId.value = asset.id
}

function clear() {
  selection.value = { selected: new Set(), anchor: null }
  void nextTick(() => {
    if (document.activeElement !== null && document.activeElement !== document.body) return

    const tile = pane.value?.querySelector<HTMLElement>(`[data-check="${lastToggled}"]`)
    ;(tile ?? pane.value)?.focus({ preventScroll: true })
  })
}

watch(
  () => props.activeSetId,
  () => (selection.value = { selected: new Set(), anchor: null }),
)

watch(sections, (next) => {
  const ids = new Set(next.flatMap((section) => section.assets.map((asset) => asset.id)))
  const kept = [...selection.value.selected].filter((id) => ids.has(id))

  if (kept.length === selection.value.selected.size) return

  const anchor = selection.value.anchor
  selection.value = { selected: new Set(kept), anchor: anchor !== null && ids.has(anchor) ? anchor : null }
  if (kept.length === 0) removeOpen.value = false
})

const removeOpen = ref(false)
const publishedSelected = computed(() => props.assets.filter((asset) => asset.published && selection.value.selected.has(asset.id)).length)
let opener: HTMLElement | null = null

function askRemove(from: HTMLElement) {
  opener = from
  removeOpen.value = true
}

function focusBack() {
  ;(opener?.isConnected ? opener : pane.value)?.focus({ preventScroll: true })
}

const lightboxId = ref<string | null>(null)
const lightbox = computed(() => props.assets.find((asset) => asset.id === lightboxId.value) ?? null)

function step(by: number) {
  const index = onScreen.value.findIndex((row) => row.id === lightboxId.value)

  lightboxId.value = onScreen.value[index + by]?.id ?? lightboxId.value
}

function onKey(event: KeyboardEvent) {
  if (event.key !== 'Escape' || event.defaultPrevented || selection.value.selected.size === 0 || lightbox.value !== null) return
  if (event.target instanceof Element && event.target.closest('[role="dialog"], [role="alertdialog"], [role="menu"], [role="listbox"]')) return

  clear()
}

onMounted(() => window.addEventListener('keydown', onKey))

function moveTo(setId: string) {
  router.post(
    `/galerien/${props.gallery.id}/bilder/verschieben`,
    { asset_ids: [...selection.value.selected], gallery_set_id: setId },
    { preserveScroll: true, onSuccess: clear },
  )
}

function setCover() {
  router.patch(
    `/galerien/${props.gallery.id}/titelbild`,
    { asset_id: [...selection.value.selected][0] },
    { preserveScroll: true, onSuccess: clear },
  )
}

const downloadHref = computed(() =>
  selection.value.selected.size === 1 ? `/galerien/${props.gallery.id}/bilder/${[...selection.value.selected][0]}/original` : null,
)

function remove() {
  removeOpen.value = false
  router.delete(`/galerien/${props.gallery.id}/bilder`, {
    data: { asset_ids: [...selection.value.selected] },
    preserveScroll: true,
    onSuccess: clear,
  })
}

function filter(favorites: boolean) {
  router.get(window.location.pathname, favorites ? { favoriten: 1 } : {}, { preserveScroll: true, preserveState: true })
}

function setSort(value: string) {
  router.patch(`/galerien/${props.gallery.id}/sets/${props.activeSetId}`, { sort_key: value }, { preserveScroll: true })
}

function setAccess(setId: string, access: string) {
  router.patch(`/galerien/${props.gallery.id}/sets/${setId}`, { access }, { preserveScroll: true, preserveState: true })
}

function setSize(value: string) {
  if (activeSet.value === null) {
    allSize.value = value
    return
  }

  router.patch(`/galerien/${props.gallery.id}/sets/${activeSet.value.id}/dichte`, { density: value }, { preserveScroll: true })
}

function retryFailed(publicId: string) {
  router.post(`/medien/${publicId}/wiederholen`, {}, { preserveScroll: true })
}

const jobs = new Map<string, { setId: string; replaces?: string }>()
let controller: AbortController | null = null
let working = false
let gone = false
let sequence = 0
const review = ref<{ files: File[]; setId: string; duplicates: { filename: string; size: number; assetId: string; published: boolean }[] } | null>(null)
const precheck = ref<{ files: File[]; setId: string; cause?: string } | null>(null)

function keyOf(file: File): string {
  return `${file.name}:${file.size}`
}

const awaitingSet = ref<File[]>([])
const dragging = ref(false)
const picker = ref<HTMLInputElement | null>(null)
let pickTarget: string | null = null

function pick(setId: string | null) {
  pickTarget = setId
  picker.value?.click()
}

function triggerUpload() {
  pick(uploadTarget(props.sets, props.activeSetId))
}

function chosen(event: Event) {
  const input = event.target as HTMLInputElement
  const files = Array.from(input.files ?? [])

  input.value = ''
  void picked(files, pickTarget)
}

const reupload = ref<HTMLInputElement | null>(null)
let reuploadRow: PendingUploadRow | null = null
const mismatched = ref<string | null>(null)

function pickAgain(upload: PendingUploadRow) {
  reuploadRow = upload
  mismatched.value = null
  reupload.value?.click()
}

function chosenAgain(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  const upload = reuploadRow

  input.value = ''
  if (!file || !upload) return

  const same = file.name === upload.filename && file.size === upload.size && Math.floor(file.lastModified / 1000) === Math.floor(upload.modifiedAt / 1000)

  if (!same) {
    mismatched.value = upload.id
    return
  }

  resent.value.set(upload.id, file)
  enqueue([file], upload.setId, new Map())
}

async function discard(id: string) {
  await abortUpload(id)
  router.reload({ only: ['pendingUploads'] })
}

async function picked(files: File[], setId: string | null) {
  if (files.length === 0) return

  const target = setId ?? (blank.value ? emptyTarget.value : uploadTarget(props.sets, props.activeSetId))

  if (target === null) {
    awaitingSet.value = files
    return
  }

  await start(files, target)
}

function chooseSet(setId: string) {
  const files = awaitingSet.value

  awaitingSet.value = []
  void start(files, setId)
}

function causeOf(error: unknown): string | undefined {
  if (error instanceof UploadError || error instanceof StorageUnavailableError) return error.message
  if (error instanceof TypeError) return t('media.connectionLost')

  console.error(error)
  return undefined
}

async function start(files: File[], setId: string) {
  precheck.value = null
  let duplicates

  try {
    duplicates = await checkDuplicates(props.gallery.id, files.map((file) => ({ filename: file.name, size: file.size })))
  } catch (error) {
    precheck.value = { files, setId, cause: causeOf(error) }
    return
  }

  if (duplicates.length === 0) enqueue(files, setId, new Map())
  else review.value = { files, setId, duplicates }
}

function enqueue(files: File[], setId: string, replacements: Map<string, string>) {
  if (gone) return

  const added = files.map((file): TrayRow => {
    const key = `${keyOf(file)}:${sequence++}`
    jobs.set(key, { setId, replaces: replacements.get(keyOf(file)) })

    return { key, file, name: file.name, size: file.size, status: 'queued', percent: 0, loaded: 0 }
  })

  if (working) tray.value.push(...added)
  else tray.value = added

  void work()
}

async function work() {
  if (working) return
  working = true

  for (let row = tray.value.find((entry) => entry.status === 'queued'); row; row = tray.value.find((entry) => entry.status === 'queued')) {
    const job = jobs.get(row.key)!
    const current = row
    controller = new AbortController()
    const { signal } = controller
    current.status = 'uploading'

    try {
      const result = await uploadFile(
        `/galerien/${props.gallery.id}/uploads`,
        current.file,
        ({ partsDone, partsTotal, bytesDone }) => {
          current.percent = partsTotal === 0 ? 0 : Math.round((partsDone / partsTotal) * 100)
          current.loaded = bytesDone
        },
        job.setId,
        job.replaces,
        signal,
      )
      current.status = 'done'

      if (result.gallerySetId !== job.setId) {
        current.redirectedTo = setNames.value.get(result.gallerySetId) ?? result.gallerySetId
      }
    } catch (error) {
      if (signal.aborted) continue

      current.status = 'error'
      current.error = causeOf(error)
    }
  }

  working = false
}

function cancelUploads() {
  controller?.abort()
  tray.value = tray.value.filter((row) => row.status === 'done' || row.status === 'error')
}

function recheck() {
  if (precheck.value === null) return

  const { files, setId } = precheck.value
  pane.value?.focus({ preventScroll: true })
  void start(files, setId)
}

function closeTray() {
  tray.value = []
  precheck.value = null
}

function retryUploads() {
  for (const row of tray.value.filter((entry) => entry.status === 'error')) {
    Object.assign(row, { status: 'queued', percent: 0, loaded: 0, error: undefined })
  }

  void work()
}

function retryUploadRow(key: string) {
  const row = tray.value.find((entry) => entry.key === key && entry.status === 'error')
  if (!row) return

  Object.assign(row, { status: 'queued', percent: 0, loaded: 0, error: undefined })
  void work()
}

function skipDuplicates() {
  const { files, setId, duplicates } = review.value!
  const names = new Set(duplicates.map((row) => `${row.filename}:${row.size}`))

  review.value = null
  enqueue(files.filter((file) => !names.has(keyOf(file))), setId, new Map())
}

function replaceDuplicates() {
  const { files, setId, duplicates } = review.value!

  review.value = null
  enqueue(files, setId, new Map(duplicates.map((row) => [`${row.filename}:${row.size}`, row.assetId])))
}

function isFileDrag(event: DragEvent) {
  return event.dataTransfer?.types.includes('Files') ?? false
}

function dragOver(event: DragEvent) {
  if (!isFileDrag(event)) return

  event.preventDefault()
  dragging.value = props.online
}

function drop(event: DragEvent) {
  if (!isFileDrag(event)) return

  event.preventDefault()
  dragging.value = false
  if (props.online) void droppedFiles(event.dataTransfer!).then((files) => picked(files, null))
}

const transferring = computed(() => tray.value.some((row) => row.status === 'uploading' || row.status === 'queued'))

function guardUnload(event: BeforeUnloadEvent) {
  event.preventDefault()
}

watch(transferring, (on) => (on ? window.addEventListener('beforeunload', guardUnload) : window.removeEventListener('beforeunload', guardUnload)))

const stopInertiaGuard = router.on('before', (event) =>
  transferring.value &&
  event.detail.visit.method === 'get' &&
  event.detail.visit.url.pathname !== window.location.pathname
    ? window.confirm(t('media.leaveWhileUploading'))
    : true,
)

onUnmounted(() => {
  gone = true
  cancelUploads()
  window.removeEventListener('beforeunload', guardUnload)
  window.removeEventListener('keydown', onKey)
  stopInertiaGuard()
})

defineExpose({ triggerUpload })
</script>

<template>
  <div
    ref="pane"
    data-photo-pane
    tabindex="-1"
    class="relative flex min-h-full shrink-0 flex-col px-8 pt-6 pb-8 max-[640px]:px-4 max-[640px]:pt-4"
    @dragover="dragOver"
    @drop="drop"
  >
    <div v-if="dragging" class="absolute inset-0 z-40 rounded-lg border-2 border-dashed border-ring bg-background/90 text-center" @dragleave="dragging = false">
      <span class="pointer-events-none sticky top-1/2 block py-8 text-body font-semibold">{{ $t('media.dropHere') }}</span>
    </div>

    <div v-if="!online" role="status" class="mb-4 flex items-center gap-4 rounded-lg bg-due-bg px-4 py-3 text-body text-due">
      <TriangleAlert aria-hidden="true" class="size-5 shrink-0" />
      <p class="m-0"><b class="font-semibold">{{ $t('galleryRecord.offlineTitle') }}</b> {{ $t('galleryRecord.offlineBody') }}</p>
    </div>

    <input ref="picker" type="file" multiple class="hidden" @change="chosen" />
    <input ref="reupload" type="file" class="hidden" @change="chosenAgain" />

    <div class="grid min-w-0 flex-1 grid-cols-[minmax(0,1fr)_256px] items-start gap-8 max-[1024px]:grid-cols-1">
      <section class="min-w-0">
        <!-- Horizontal Set bar (Board 51): Sets + counts + "+ Set" + active set visibility selector -->
        <div class="mb-4 flex flex-wrap items-center gap-4">
          <nav :aria-label="$t('galleryRecord.sets')" class="flex min-w-0 flex-wrap items-center gap-4">
            <Link
              v-if="sets.length > 1"
              :href="`/galerien/${gallery.id}/bilder`"
              :aria-current="activeSetId === null ? 'page' : undefined"
              class="inline-flex min-h-8 items-center gap-1 text-body no-underline max-[640px]:min-h-11"
              :class="activeSetId === null ? 'font-semibold text-foreground' : 'text-ink-2 hover:text-foreground'"
            >
              {{ $t('gallery.all') }}
              <span class="text-small tabular-nums text-ink-2">{{ assets.length }}</span>
            </Link>
            <Link
              v-for="set in sets"
              :key="set.id"
              :href="`/galerien/${gallery.id}/bilder/${set.id}`"
              :aria-current="activeSetId === set.id ? 'page' : undefined"
              class="inline-flex min-h-8 items-center gap-1 text-body no-underline max-[640px]:min-h-11"
              :class="activeSetId === set.id ? 'font-semibold text-foreground' : 'text-ink-2 hover:text-foreground'"
            >
              <span>{{ set.name }}</span>
              <span class="text-small tabular-nums text-ink-2">{{ set.count }}</span>
            </Link>
            <button
              type="button"
              class="inline-flex min-h-8 cursor-pointer items-center border-0 bg-transparent p-0 text-body text-ink-2 hover:text-foreground max-[640px]:min-h-11"
              @click="(event: MouseEvent) => emit('addSet', event.currentTarget as HTMLElement)"
            >
              {{ $t('galleryRecord.addSetShort') }}
            </button>
          </nav>

          <div v-if="activeSet" class="ml-auto flex flex-wrap items-center gap-2">
            <label for="active-set-visibility" class="text-small text-ink-2">
              {{ $t('galleryRecord.setVisibilityLabel') }}
            </label>
            <Select :model-value="activeSet.access" @update:model-value="(value) => setAccess(activeSet!.id, String(value))">
              <SelectTrigger id="active-set-visibility" class="w-auto min-w-40">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="guests">{{ $t('galleryRecord.setVisibility.guests') }}</SelectItem>
                <SelectItem value="internal">{{ $t('galleryRecord.setVisibility.internal') }}</SelectItem>
              </SelectContent>
            </Select>
            <GallerySetMenu
              :gallery-id="gallery.id"
              :set="{ id: activeSet.id, name: activeSet.name, access: activeSet.access }"
              :index="activeSetIndex"
              :total="sets.length"
              @edit="(opener: HTMLElement) => emit('setAction', { action: 'edit', setId: activeSet!.id, opener })"
              @move="(by: -1 | 1) => emit('setAction', { action: 'move', setId: activeSet!.id, by })"
              @remove="(opener: HTMLElement) => emit('setAction', { action: 'remove', setId: activeSet!.id, opener })"
            />
          </div>
        </div>

        <DropZone
          v-if="blank"
          :set-name="setNames.get(emptyTarget ?? '') ?? ''"
          :disabled="!online"
          @pick="pick(emptyTarget)"
        />

        <template v-else>
          <div class="mb-4 flex flex-wrap items-center gap-2">
            <div role="group" :aria-label="$t('galleryRecord.filterLabel')">
              <ChoiceGroup
                :model-value="favoriteKeys === null ? 'all' : 'favorites'"
                :options="[
                  { value: 'all', label: $t('galleryRecord.filterAll') },
                  { value: 'favorites', label: $t('galleryRecord.filterFavorites', { count: favoriteCount }) },
                ]"
                @update:model-value="(value) => filter(value === 'favorites')"
              />
            </div>

            <div class="ml-auto flex items-center gap-2">
              <template v-if="!narrow">
                <Select v-if="activeSet !== null" :model-value="activeSet.sortKey" @update:model-value="(value) => setSort(String(value))">
                  <SelectTrigger class="h-8 w-auto" :aria-label="$t('galleryRecord.sortLabel')"><SelectValue /></SelectTrigger>
                  <SelectContent>
                    <SelectItem value="taken_at">{{ $t('galleryRecord.sortTakenAt') }}</SelectItem>
                    <SelectItem value="filename">{{ $t('galleryRecord.sortFilename') }}</SelectItem>
                  </SelectContent>
                </Select>
                <div role="group" :aria-label="$t('galleryRecord.sizeLabel')">
                  <ChoiceGroup
                    :model-value="size"
                    :options="['small', 'medium', 'large'].map((value) => ({ value, label: $t(`galleryRecord.density.${value}`) }))"
                    @update:model-value="setSize"
                  />
                </div>
              </template>
            </div>
          </div>

          <div v-if="favoriteKeys !== null && sections.length === 0" class="grid justify-items-center gap-2 px-6 py-12 text-center max-[640px]:px-4 max-[640px]:py-8">
            <h2 class="m-0 text-title font-semibold">{{ $t('galleryRecord.favoritesEmptyTitle') }}</h2>
            <p class="m-0 max-w-[44ch] text-body text-ink-2">{{ $t('galleryRecord.favoritesEmptyBody') }}</p>
          </div>

          <section v-for="section in sections" :key="section.set.id" class="pb-8" :aria-label="section.set.name">
            <header v-if="activeSetId === null" class="mb-4 flex min-h-8 items-center gap-4 max-[640px]:gap-2">
              <h2 class="m-0 min-w-0 truncate text-title font-semibold">{{ section.set.name }}</h2>
              <span class="text-body tabular-nums text-ink-2">{{ section.assets.length }}</span>
              <span v-if="section.set.access === 'guests'" class="flex h-6 flex-none items-center gap-1 rounded-full bg-sunk-2 px-2 text-small font-semibold whitespace-nowrap">
                <Users aria-hidden="true" class="size-4" />
                {{ $t('galleryRecord.setAccess.guests') }}
              </span>
              <span v-if="section.pending.length > 0" class="text-small text-ink-2">{{ $t('media.pendingCount', section.pending.length) }}</span>
              <Button
                variant="ghost"
                type="button"
                class="ml-auto px-3 text-body text-foreground hover:bg-sunk max-[640px]:size-11 max-[640px]:justify-center max-[640px]:px-0"
                :aria-label="$t('galleryRecord.addImagesTo', { set: section.set.name })"
                :disabled="!online"
                @click="pick(section.set.id)"
              >
                <Plus aria-hidden="true" />
                <span class="max-[640px]:hidden">{{ $t('galleryRecord.addImages') }}</span>
              </Button>
              <GallerySetMenu
                :gallery-id="gallery.id"
                :set="{ id: section.set.id, name: section.set.name, access: section.set.access }"
                :index="section.index"
                :total="sets.length"
                @edit="(opener: HTMLElement) => emit('setAction', { action: 'edit', setId: section.set.id, opener })"
                @move="(by: -1 | 1) => emit('setAction', { action: 'move', setId: section.set.id, by })"
                @remove="(opener: HTMLElement) => emit('setAction', { action: 'remove', setId: section.set.id, opener })"
              />
            </header>

            <ul v-if="section.pending.length > 0" class="m-0 mb-2 flex list-none flex-wrap gap-2 p-0 max-[640px]:gap-1">
              <li
                v-for="upload in section.pending"
                :key="upload.id"
                class="relative flex aspect-[3/2] h-32 flex-col items-center justify-center gap-1 overflow-hidden rounded-[4px] p-2 text-center text-small"
              >
                <span class="absolute inset-0 animate-pulse bg-sunk-2 motion-reduce:animate-none" />
                <span class="relative">{{ $t(`media.${upload.stage}`) }}</span>
                <span class="relative line-clamp-2 w-full break-all">{{ upload.filename }}</span>
              </li>
            </ul>

            <div v-if="section.stalled.length > 0" class="mb-2 overflow-hidden surface-card">
              <div v-for="upload in section.stalled" :key="upload.id" class="flex items-center gap-2 border-t border-border p-2 text-small first:border-t-0 max-[640px]:flex-col max-[640px]:items-start">
                <span class="min-w-0 break-words font-semibold text-foreground max-[640px]:max-w-full">{{ upload.filename }}</span>
                <span class="min-w-0 break-words text-ink-2 max-[640px]:max-w-full">{{ $t('media.failed') }}</span>
                <span v-if="mismatched === upload.id" role="alert" class="min-w-0 break-words text-ink-2 max-[640px]:max-w-full">{{ $t('media.otherFile') }}</span>
                <Button class="ml-auto shrink-0 max-[640px]:ml-0 max-[640px]:h-11" variant="outline" type="button" :disabled="!online" :aria-label="$t('media.retryOne', { name: upload.filename })" @click="pickAgain(upload)">
                  {{ $t('media.reupload') }}
                </Button>
                <Button class="shrink-0 max-[640px]:h-11" variant="outline" type="button" :disabled="!online" :aria-label="$t('media.removeOne', { name: upload.filename })" @click="discard(upload.id)">
                  {{ $t('common.remove') }}
                </Button>
              </div>
            </div>

            <PhotoGrid
              v-if="section.assets.length > 0"
              :assets="section.assets"
              :set-name="section.set.name"
              :size="size"
              :selected="selection.selected"
              :max-rows="activeSetId === null && favoriteKeys === null && !expanded.has(section.set.id) ? 2 : undefined"
              @open="open"
              @toggle="toggle"
              @limit="(count) => (limits[section.set.id] = count)"
              @show-all="expanded.add(section.set.id)"
            />
            <DropZone
              v-else-if="activeSetId !== null && section.pending.length === 0 && section.stalled.length === 0"
              :set-name="section.set.name"
              secondary
              :disabled="!online"
              @pick="pick(section.set.id)"
            />
          </section>
        </template>

        <div v-if="failedAssets.length > 0" class="mt-6">
          <div class="mb-2 text-small font-semibold text-ink-2">
            {{ $t('media.needsAttention') }}, {{ $t('media.needsAttentionCount', failedAssets.length) }}
          </div>
          <div class="overflow-hidden surface-card">
            <div v-for="asset in failedAssets" :key="asset.publicId" class="flex items-center gap-2 border-t border-border p-2 text-small first:border-t-0 max-[640px]:flex-col max-[640px]:items-start">
              <span class="min-w-0 break-words font-semibold text-foreground max-[640px]:max-w-full">{{ asset.filename }}</span>
              <span class="min-w-0 break-words text-ink-2 max-[640px]:max-w-full">{{ asset.error }}</span>
              <Button class="ml-auto shrink-0 max-[640px]:ml-0 max-[640px]:h-11" variant="outline" type="button" @click="retryFailed(asset.publicId)">
                {{ $t('media.retryProcessing') }}
              </Button>
            </div>
          </div>
        </div>
      </section>

      <!-- Board 51 right summary aside: "So kommt es an" + "Seit gestern" -->
      <aside v-if="arrival" class="flex flex-col gap-6">
        <div class="flex flex-col gap-4">
          <h2 class="m-0 text-title font-semibold text-foreground max-[640px]:text-body">
            {{ $t('galleryRecord.summary.arrival') }}
          </h2>
          <dl class="m-0 grid grid-cols-[88px_minmax(0,1fr)] gap-x-2 gap-y-2 text-small">
            <dt class="text-ink-2">{{ $t('galleryRecord.summary.access') }}</dt>
            <dd class="m-0 text-foreground">
              {{ $t(arrival.access === 'password' ? 'galleryRecord.summary.accessPassword' : 'galleryRecord.summary.accessOpen') }}
            </dd>
            <dt class="text-ink-2">{{ $t('galleryRecord.summary.view') }}</dt>
            <dd class="m-0 text-foreground">{{ $t(`galleryRecord.viewMode.${arrival.viewMode}`) }}</dd>
            <dt class="text-ink-2">{{ $t('galleryRecord.summary.download') }}</dt>
            <dd class="m-0 text-foreground">{{ downloadSummaryText }}</dd>
            <dt class="text-ink-2">{{ $t('galleryRecord.summary.guests') }}</dt>
            <dd class="m-0 text-foreground">{{ guestSummaryText }}</dd>
          </dl>
          <Button :as="Link" variant="secondary" class="w-full justify-center max-[640px]:h-11" :href="`/galerien/${gallery.id}/einstellungen/zugang`">
            {{ $t('galleryRecord.summary.change') }}
          </Button>
        </div>

        <div class="flex flex-col gap-4">
          <h2 class="m-0 text-title font-semibold text-foreground max-[640px]:text-body">
            {{ $t('galleryRecord.summary.sinceYesterday') }}
          </h2>
          <dl class="m-0 grid grid-cols-[88px_minmax(0,1fr)] gap-x-2 gap-y-2 text-small">
            <dt class="text-ink-2">{{ $t('galleryRecord.summary.viewed') }}</dt>
            <dd class="m-0 tabular-nums text-foreground">{{ $t('galleryRecord.summary.viewedCount', { count: recent.viewed }) }}</dd>
            <dt class="text-ink-2">{{ $t('galleryRecord.summary.marked') }}</dt>
            <dd class="m-0 tabular-nums text-foreground">{{ $t('galleryRecord.imageCount', { count: recent.marked }, recent.marked) }}</dd>
            <dt class="text-ink-2">{{ $t('galleryRecord.summary.downloaded') }}</dt>
            <dd class="m-0 tabular-nums text-foreground">{{ $t('galleryRecord.imageCount', { count: recent.downloaded }, recent.downloaded) }}</dd>
          </dl>
          <Button type="button" variant="secondary" class="w-full justify-center max-[640px]:h-11" @click="emit('openQr')">
            {{ $t('galleryRecord.summary.qrForGuests') }}
          </Button>
        </div>
      </aside>
    </div>

    <UploadTray
      :rows="tray"
      :precheck="precheck"
      @cancel="cancelUploads"
      @retry="retryUploads"
      @retry-one="retryUploadRow"
      @recheck="recheck"
      @close="closeTray"
    />
    <SetPickerDialog :open="awaitingSet.length > 0" :sets="sets" @choose="chooseSet" @cancel="awaitingSet = []" />
    <DuplicateDialog :open="review !== null" :duplicates="review?.duplicates ?? []" @skip="skipDuplicates" @replace="replaceDuplicates" />

    <div
      v-if="selection.selected.size > 0"
      class="pointer-events-none sticky bottom-6 z-30 mt-auto flex justify-center pt-4 max-[640px]:bottom-[calc(3.5rem+env(safe-area-inset-bottom)+8px)] max-[640px]:-mx-2"
    >
      <SelectionBar
        :count="selection.selected.size"
        :sets="sets"
        :download-href="downloadHref"
        @move="moveTo"
        @cover="setCover"
        @remove="askRemove"
        @clear="clear"
      />
    </div>

    <AlertDialog v-model:open="removeOpen">
      <AlertDialogContent @close-auto-focus.prevent="focusBack">
        <AlertDialogHeader>
          <AlertDialogTitle>{{ $t('galleryRecord.removeImages', selection.selected.size) }}</AlertDialogTitle>
          <AlertDialogDescription v-if="publishedSelected > 0">{{ $t('galleryRecord.removeImagesPublished', publishedSelected) }}</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <Button type="button" tone="destructive" @click="remove">{{ $t('common.delete') }}</Button>
          <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <AssetLightbox
      v-if="lightbox"
      :src="lightbox.src"
      :filename="lightbox.filename"
      @close="lightboxId = null"
      @prev="step(-1)"
      @next="step(1)"
    />
  </div>
</template>
