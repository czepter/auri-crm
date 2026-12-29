<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import { useElementBounding, useMediaQuery, useWindowSize } from '@vueuse/core'
import { useI18n } from 'vue-i18n'
import { router, useForm, usePage } from '@inertiajs/vue3'
import GalleryEmailSheet from '@/portal/components/GalleryEmailSheet.vue'
import GalleryGates from '@/portal/components/GalleryGates.vue'
import type { VisitOptions } from '@inertiajs/core'
import GalleryIntro from '@/portal/components/GalleryIntro.vue'
import GalleryLightbox from '@/portal/components/GalleryLightbox.vue'
import GallerySlideshow from '@/portal/components/GallerySlideshow.vue'
import GalleryPrivateSheet from '@/portal/components/GalleryPrivateSheet.vue'
import PortalBack from '@/portal/components/PortalBack.vue'
import PortalHeader from '@/portal/components/PortalHeader.vue'
import PortalImage from '@/portal/components/PortalImage.vue'
import { dayDate, daysUntil } from '@/portal/lib/dates'
import { formatEuros } from '@/lib/money'
import { introPending, introRows, markIntroSeen } from '@/portal/lib/galleryIntro'
import { ALL, countOf, HIDDEN, selections, visible, withHidden, withPrivate } from '@/portal/lib/gallerySelections'
import { markSheetSeen, setPrivate, sheetPending, toChange } from '@/portal/lib/privateAssets'
import { favoriteSelection, listSelection, listSender, privateInChunks, selectionGuard } from '@/portal/lib/selectionActions'
import { shareLink } from '@/portal/lib/share'
import { longPress, hideOnScroll } from '@/portal/lib/gestures'
import { GRID_WIDTHS, srcSet } from '@/portal/lib/images'
import { designAttrs, objectPosition, type GalleryDesign } from '@/portal/lib/galleryDesign'
import { followRedirect } from '@/portal/lib/expiredRedirect'
import { favoriteSync } from '@/portal/lib/lightbox'
import { tileStyle } from '@/portal/lib/tile'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { CopyButton } from '@/ui/copy-button'
import { HoldToConfirm } from '@/ui/hold-to-confirm'
import { Input } from '@/ui/input'
import { Label } from '@/ui/label'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
  AlertDialogTrigger,
} from '@/ui/alert-dialog'
import { albumLabel, albumOver, albumSurchargeCents } from '@/portal/lib/galleryAlbum'

type Branding = { displayName: string | null }
type Asset = { key: string; width: number | null; height: number | null; src: string; private?: boolean }
type List = {
  id: string
  listId: string
  name: string | null
  keys: string[]
  covers: string[]
  changedAt: string | null
  locked?: boolean
}
type Album = {
  count: number
  limit: number | null
  status: 'draft' | 'sent' | 'accepted'
  locked?: boolean
  deadlineOn?: string | null
  deadlinePassed?: boolean
  extraPriceCents?: number | null
  extraCount?: number
  surchargeCents?: number
  sentAt: string | null
  acceptedAt: string | null
  submittedNote?: string | null
}

const props = defineProps<{
  gallery: {
    id: string
    title: string | null
    date: string | null
    venue: string | null
    expiresAt: string | null
    url: string
  }
  // Set for the couple only; it is what mounts the portal shell.
  project: { id: string; name: string } | null
  unlocked: boolean
  // Der Kunde sieht serverseitig, was ein Gast sieht.
  preview: boolean
  design: GalleryDesign
  coverImage: { key: string | null; focal: { x: number; y: number } | null }
  offers: { downloads: boolean; original: boolean; lists: boolean; comments: boolean; hide: boolean; share: boolean }
  intro: boolean
  locked: boolean
  needsEmailVerification?: boolean
  downloadAfterPayment: boolean
  // Nur für den Kunden: die Rechnung, die den Download freigibt.
  payUrl: string | null
  // Die offene Rate, für die es noch keine Rechnung gibt.
  unbilled: { amount: number; dueOn: string } | null
  openInvoice: { amount: number; url: string } | null
  setName: string | null
  // Nur für Nicht-Kontakte, wenn ein Set hinter der Anmeldung liegt.
  signinUrl: string | null
  shareUrl: string
  assets: Asset[] | null
  // Was dieser Kunde für sich ausgeblendet hat; für Gäste immer leer.
  hiddenAssets: Asset[]
  // Everything below is null for a guest. They keep the heart, which is the
  // same thing as an unnamed list; they have no link of their own to share
  // and no gates to read.
  lists: List[] | null
  // AURIC-134: the album selection's counter and status, from the server so
  // two devices read the same number. limit null: count only.
  album: Album | null
  // A guest's own hearts, so the filter bar can count them before the
  // lightbox ever opens. Null for a client, whose hearts are a list.
  favorited: string[] | null
  gates: { viewPassword: string | null; downloadPin: string | null; emailVerification: boolean } | null
  guests: { views: number; comments: number; visible: number; total: number } | null
}>()

const base = computed(() => `/galerien/${props.gallery.id}`)
const actions = computed(() => `${base.value}/eure-auswahl`)

// One open menu at a time, keyed by asset.
const menu = ref<string | null>(null)

function closeMenu(event: Event) {
  if (menu.value && !(event.target as Element).closest('[data-list-menu]')) menu.value = null
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') menu.value = null
}

// The click that ends a long press would open the lightbox on top of the menu.
let swallowClick = false
let pressKey: string | null = null

const press = longPress(() => {
  if (pressKey) startSelecting(pressKey)
  swallowClick = true
})

function pressStart(event: PointerEvent, key: string) {
  if (event.pointerType !== 'touch' || !props.lists || selecting.value) return

  pressKey = key
  press.start(event.clientX, event.clientY)
}

function pressMove(event: PointerEvent) {
  press.move(event.clientX, event.clientY)
}

// The menu opens under the finger that is still down; its release must not tick a list.
function menuClick(event: Event) {
  if (!swallowClick) return

  swallowClick = false
  event.preventDefault()
}

function tileClick(index: number, key: string) {
  if (swallowClick) {
    swallowClick = false

    return
  }

  if (selecting.value) toggleSelect(key)
  else openAt.value = index
}

// Header: on a phone the filter bar leaves on the way down and returns on the way up.
const barHidden = ref(false)
const phone = typeof matchMedia === 'function' ? matchMedia('(max-width: 760px)') : null
const scrolled = hideOnScroll()
let frame = 0

function onScroll() {
  if (frame) return

  frame = requestAnimationFrame(() => {
    frame = 0
    const hidden = scrolled(window.scrollY)
    barHidden.value = !!phone?.matches && hidden
  })
}

onMounted(() => {
  document.addEventListener('pointerdown', closeMenu)
  window.addEventListener('pageshow', resetDownload)
  document.addEventListener('keydown', onKeydown)
  window.addEventListener('scroll', onScroll, { passive: true })
})

onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', closeMenu)
  document.removeEventListener('keydown', onKeydown)
  window.removeEventListener('scroll', onScroll)
  window.removeEventListener('pageshow', resetDownload)
  cancelAnimationFrame(frame)
  press.cancel()
})

// The lightbox, by index into `shown`. Null is closed.
const openAt = ref<number | null>(null)

const slideshow = ref<{ index: number; from: 'grid' | 'single' } | null>(null)

// G-02 (#230): which selection the grid is showing. Filtered here rather
// than on the read route — the version's asset list is already in these
// props, so a round trip would buy nothing but a wait.
const { t } = useI18n()
const active = ref(ALL)

function privateOf() {
  return new Set([...(props.assets ?? []), ...props.hiddenAssets].filter((a) => a.private).map((a) => a.key))
}

const isPrivate = ref(privateOf())

watch(() => [props.assets, props.hiddenAssets], () => (isPrivate.value = privateOf()))

const bar = computed(() =>
  withPrivate(
    withHidden(
      selections(
        props.lists?.map((l) => ({ listId: l.listId, name: l.name, keys: l.keys })) ?? null,
        props.favorited,
        { all: t('gallery.all'), heart: t('gallery.heart') },
      ),
      props.offers.hide ? props.hiddenAssets.map((a) => a.key) : [],
      t('gallery.hidden'),
    ),
    (props.assets ?? []).filter((a) => isPrivate.value.has(a.key)).map((a) => a.key),
    t('gallery.privateAction'),
  ),
)

const shown = computed(() =>
  visible(
    active.value === HIDDEN ? props.hiddenAssets : (props.assets ?? []),
    bar.value.find((s) => s.id === active.value)?.keys ?? null,
  ),
)

// Der letzte ausgeblendete Eintrag verschwindet mit seinem Reiter.
watch(bar, (entries) => {
  if (!entries.some((s) => s.id === active.value)) active.value = ALL
})

const slideshowLabel = computed(() =>
  active.value === ALL ? t('gallery.everything') : (bar.value.find((s) => s.id === active.value)?.label ?? ''),
)

function endSlideshow(index: number) {
  const from = slideshow.value?.from

  if (from === 'single') {
    openAt.value = index
    slideshow.value = null

    return
  }

  slideshow.value = null

  nextTick(() => {
    const tile = [...document.querySelectorAll<HTMLElement>('[data-key]')].find((el) => el.dataset.key === shown.value[index]?.key)

    tile?.scrollIntoView({ block: 'center' })
    tile?.focus()
  })
}

const introLines = computed(() => introRows(props.offers))
const introOpen = ref(false)

onMounted(() => {
  introOpen.value = props.unlocked && introPending(props.gallery.id, props.intro, introLines.value)
})

function introDone() {
  introOpen.value = false
  markIntroSeen(props.gallery.id)
}

const shareNote = ref<string | null>(null)

async function shareGallery() {
  const result = await shareLink(props.shareUrl, props.gallery.title)

  shareNote.value = result === 'copied' ? t('gallery.copied') : result === 'failed' ? t('gallery.copyFailed') : null
  setTimeout(() => (shareNote.value = null), 2000)
}

const tabs = ref<HTMLElement | null>(null)
const tabEls = new Map<string, HTMLElement>()
const indicator = ref<{ x: number; w: number } | null>(null)
const slide = ref(false)

function tabRef(id: string, el: unknown) {
  const node = el && '$el' in (el as object) ? (el as { $el: HTMLElement }).$el : (el as HTMLElement | null)
  node ? tabEls.set(id, node) : tabEls.delete(id)
}

watch(
  [active, bar, tabs],
  () => {
    const el = tabEls.get(active.value)
    indicator.value = el ? { x: el.offsetLeft, w: el.offsetWidth } : null
    requestAnimationFrame(() => (slide.value = true))
  },
  { flush: 'post', immediate: true },
)

const loaded = ref(new Set<string>())

function markLoaded(key: string) {
  // A function ref runs on every render; re-adding would re-render forever.
  if (loaded.value.has(key)) return

  loaded.value = new Set(loaded.value).add(key)
}

const downloading = ref(false)

function resetDownload() {
  downloading.value = false
}

// The whole gallery, not just the list: the lightbox counts and pages through every picture.
function openList(key: string) {
  active.value = ALL
  openAt.value = (props.assets ?? []).findIndex((a) => a.key === key)
}

// ---- Auswahl: mehrere Bilder auf einmal ----

const selecting = ref(false)
const selected = ref(new Set<string>())
const chosen = computed(() => [...selected.value])
const allPrivate = computed(() => chosen.value.length > 0 && chosen.value.every((key) => isPrivate.value.has(key)))
const sheetOpen = ref(false)
const emailSheetOpen = ref(false)
const listPicker = ref(false)
const toast = ref<{ text: string; undo: string[] | null } | null>(null)
let toastTimer: ReturnType<typeof setTimeout> | undefined

const guard = selectionGuard()

function startSelecting(key?: string) {
  menu.value = null
  selecting.value = true
  selected.value = new Set(key ? [key] : [])
  guard.forget()
}

function stopSelecting() {
  selecting.value = false
  listPicker.value = false
  selected.value = new Set()
  guard.forget()
}

function toggleSelect(key: string) {
  const next = new Set(selected.value)
  next.has(key) ? next.delete(key) : next.add(key)
  selected.value = next
  guard.forget()
}

function selectAll() {
  selected.value = new Set(shown.value.map((a) => a.key))
  guard.forget()
}

function showToast(text: string, undo: string[] | null = null, ms = 6000) {
  toast.value = { text, undo }
  clearTimeout(toastTimer)
  toastTimer = setTimeout(() => (toast.value = null), ms)
}

// Above whatever holds the bottom edge: the selection bar, else the tab bar.
const selectionBar = useTemplateRef<HTMLElement>('selectionBar')
const { top: barTop } = useElementBounding(selectionBar)
const { height: viewport } = useWindowSize()
const narrow = useMediaQuery('(max-width: 760px)')
const toastBottom = computed(() => {
  if (selecting.value && selectionBar.value) return `${viewport.value - barTop.value + 16}px`

  return props.project && narrow.value ? 'calc(57px + env(safe-area-inset-bottom) + 16px)' : 'calc(env(safe-area-inset-bottom) + 32px)'
})

function applyPrivate(keys: string[], on: boolean) {
  return guard.run(async () => {
    const result = await privateInChunks(keys, on, (chunk, state) => setPrivate(base.value, chunk, state))

    if (result.private) isPrivate.value = new Set(result.private)
    router.reload({ only: ['assets', 'hiddenAssets', 'guests'] })

    if (result.message) return showToast(t(result.message))

    stopSelecting()

    if (on && result.changed.length) showToast(t('gallery.privateDone', result.changed.length), result.changed)
  })
}

const privateOn = computed(() => guard.kept('private') ?? !allPrivate.value)

function onPrivate() {
  const on = guard.direction('private', () => !allPrivate.value)

  if (!on) return applyPrivate(toChange(chosen.value, isPrivate.value, false), false)
  if (sheetPending()) return void (sheetOpen.value = true)

  return applyPrivate(toChange(chosen.value, isPrivate.value, true), true)
}

function privateFromView(key: string) {
  if (isPrivate.value.has(key)) return applyPrivate([key], false)
  if (!sheetPending()) return applyPrivate([key], true)

  selected.value = new Set([key])
  sheetOpen.value = true
}

function confirmSheet() {
  markSheetSeen()
  sheetOpen.value = false
  applyPrivate(toChange(chosen.value, isPrivate.value, true), true)
}

function undoPrivate() {
  const keys = toast.value?.undo
  toast.value = null

  if (keys) applyPrivate(keys, false)
}

// Each picture is its own request; the hearts and lists then show what the server holds.
function favoriteSelected() {
  return guard.run(async () => {
    const hearts = props.lists?.find((l) => l.name === null)?.keys ?? []
    const on = guard.direction('favorite', () => !chosen.value.every((key) => hearts.includes(key)))
    const result = await favoriteSelection(chosen.value, hearts, on, listSender(actions.value, 'herz'))

    router.reload({ only: ['lists', 'album'] })

    if (result.failed.length) return showToast(t(result.message!))

    noteHeart(t(result.message!))
    stopSelecting()
  })
}

function addSelectedTo(list: List) {
  if (list.locked) return

  return guard.run(async () => {
    const send = listSender(actions.value, list.id)
    const result = await listSelection(chosen.value, list.keys, (key) => send(key, true))

    router.reload({ only: ['lists', 'album'] })

    if (result.message) return showToast(t(result.message))

    stopSelecting()
  })
}

// ---- the couple's own half ----

const listForm = useForm({ name: '' })

const messaging = computed(() => (usePage().props.portalNav as { messaging: boolean } | null | undefined)?.messaging === true)

function addList() {
  listForm.post(`${actions.value}/listen`, { preserveScroll: true, onSuccess: () => listForm.reset() })
}

function rename(list: List) {
  const name = window.prompt('', list.name ?? '')

  if (name) {
    router.patch(`${actions.value}/listen/${list.listId}`, { name }, { preserveScroll: true })
  }
}

function remove(list: List) {
  router.delete(`${actions.value}/listen/${list.listId}`, { preserveScroll: true })
}

const albumNote = ref(props.album?.submittedNote ?? '')

watch(() => props.album?.submittedNote, (note) => {
  albumNote.value = note ?? ''
})

const albumLocked = computed(() =>
  !!props.album && (props.album.locked ?? (props.album.status === 'sent' || props.album.status === 'accepted')),
)

const albumSurcharge = computed(() => {
  if (!props.album) return 0
  if (typeof props.album.surchargeCents === 'number') return props.album.surchargeCents

  return albumSurchargeCents({
    count: props.album.count,
    limit: props.album.limit,
    extraPriceCents: props.album.extraPriceCents ?? null,
  })
})

function sendAlbum() {
  router.post(
    `${actions.value}/listen/album/senden`,
    { submitted_note: albumNote.value.trim() || null },
    { preserveScroll: true },
  )
}

function onList(list: List, key: string) {
  return list.keys.includes(key)
}

function toggle(list: Pick<List, 'id' | 'locked'>, key: string, options: VisitOptions = {}) {
  if (list.locked) return

  router.post(
    `${actions.value}/listen/${list.id}/bild`,
    { key },
    { preserveScroll: true, preserveState: false, ...options },
  )
}

// T-08's shared branding, the same wordmark PortalFooter reads — a gallery
// guest sees the studio's name, never the internal project it belongs to.
const studioName = computed(() => (usePage().props.portalBranding as Branding | undefined)?.displayName)

const expiring = computed(() => (props.gallery.expiresAt ? daysUntil(props.gallery.expiresAt) <= 14 : false))

const form = useForm({ password: '' })

function submit() {
  form.post(`/galerien/${props.gallery.id}/passwort`)
}

const signin = computed(() => props.unlocked && props.signinUrl !== null && !props.assets?.length)

const subtitle = computed(() => {
  const parts = [props.setName, props.gallery.date && dayDate(props.gallery.date), props.gallery.venue].filter(Boolean)

  if (props.assets?.length) {
    parts.push(`${props.assets.length} Bilder`)
  }

  return parts.join(' · ')
})

// The grid deliberately stays under the proxy's allow-list.
const SIZES = '(max-width: 760px) 50vw, (max-width: 1080px) 33vw, 25vw'

// The version names its cover; a gallery published before it did falls back to the first asset.
const cover = computed(() => props.assets?.find((asset) => asset.key === props.coverImage.key) ?? props.assets?.[0] ?? null)

// A split cover puts the title beside the picture, not on it.
const overlaid = computed(() => cover.value !== null && (!props.unlocked || props.design.cover !== 'geteilt'))
const rows = computed(() => props.design.flow === 'zeilen')

// A guest's hearts are this session's; a client's are the lists.
const hearts = ref(new Set(props.favorited ?? []))

// A tap shows at once; a client's override is dropped when the visit ends,
// which is also the rollback when it failed.
const pending = ref(new Map<string, boolean>())
const bursting = ref<string | null>(null)

// The menu only earns its place once there is a second list to choose.
const hasNamedLists = computed(() => !!props.lists?.some((l) => l.name !== null))
const hasFavourites = computed(() => albumLocked.value || !!props.lists?.some((l) => l.keys.length))

function isHeart(key: string) {
  if (pending.value.has(key)) return pending.value.get(key)!

  return props.lists ? props.lists.some((l) => l.keys.includes(key)) : hearts.value.has(key)
}

// The heart alone, without the named lists: what heart() toggles.
function isFavourite(key: string) {
  if (pending.value.has(key)) return pending.value.get(key)!

  return props.lists ? !!props.lists.find((l) => l.id === 'herz')?.keys.includes(key) : hearts.value.has(key)
}

function setHeart(key: string, on: boolean) {
  const next = new Set(hearts.value)
  on ? next.add(key) : next.delete(key)
  hearts.value = next
}

const syncHeart = favoriteSync(async (key) => {
  try {
    const response = await fetch(`${base.value}/favorit`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
      },
      body: JSON.stringify({ key }),
    })

    if (await followRedirect(response)) return null

    return response.ok ? (await response.json()).favorited : null
  } catch {
    return null
  }
})

function noteHeart(text: string) {
  showToast(text, null, 2000)
}

async function heart(key: string) {
  if (!props.lists && props.needsEmailVerification) {
    slideshow.value = null
    emailSheetOpen.value = true

    return
  }

  const server = isFavourite(key)
  const want = !server

  if (want) {
    bursting.value = key
    setTimeout(() => (bursting.value = null), 180)
  }

  if (props.lists) {
    pending.value = new Map(pending.value).set(key, want)
    let saved = false
    toggle({ id: 'herz' }, key, {
      // The heart's note has to outlive the visit: a remount would drop it.
      preserveState: true,
      onSuccess: () => (saved = true),
      // Inertia's error page would cover the note that says it failed.
      onHttpException: () => false,
      onFinish: () => {
        const next = new Map(pending.value)
        next.delete(key)
        pending.value = next
        noteHeart(t(saved ? (want ? 'gallery.favoriteSaved' : 'gallery.favoriteRemoved') : want ? 'gallery.favoriteFailed' : 'gallery.favoriteRemoveFailed'))
      },
    })

    return
  }

  setHeart(key, want)

  const settled = await syncHeart(key, want, server)

  setHeart(key, settled ?? server)
  // A failed request settles on the server's state, not on null.
  noteHeart(t(settled === want ? (want ? 'gallery.favoriteSaved' : 'gallery.favoriteRemoved') : want ? 'gallery.favoriteFailed' : 'gallery.favoriteRemoveFailed'))
}

/* gallery.css, inlined where the same shape recurs on this screen. The sheet
   scopes every rule under [data-theme="gallery"], so nothing here can be
   shared with the portal's own .field / .hint / .err of the same name. */
const INPUT = [
  '[&_input]:w-full [&_input]:rounded-md [&_input]:border [&_input]:border-input',
  '[&_input]:bg-muted [&_input]:px-4 [&_input]:py-3',
  '[&_input]:text-body [&_input]: [&_input]:font-normal [&_input]:text-foreground',
  '[&_input::placeholder]:text-faint',
].join(' ')
/* On a photograph a box is a foreign object, so the gate's own field is a line. */
const COVER_INPUT = [
  '[&_input]:rounded-none [&_input]:border-0 [&_input]:border-b',
  '[&_input]:border-[rgba(242,237,233,.65)] [&_input]:bg-transparent [&_input]:px-1 [&_input]:py-2',
  '[&_input]:text-center [&_input]:text-title [&_input]: [&_input]:text-white',
  '[&_input:focus]:border-action [&_input:focus]:outline-none',
].join(' ')
</script>

<template>
  <!-- data-theme lives on an ancestor, never on the page wrapper itself —
       gallery.css's rules are all `[data-theme="gallery"] .foo` descendant
       selectors, matching the mockup's own <html data-theme="gallery">. -->
  <!-- data-theme stays: tokens.css declares the gallery palette under it,
       and this element is the theme root that has to paint its own
       background — the portal's <html> is themed "portal" (gallery.css). -->
  <div class="block min-h-screen bg-background text-foreground" :class="project && 'max-[760px]:pb-[calc(56px+env(safe-area-inset-bottom))]'" v-bind="designAttrs(design)">
    <div v-if="preview" data-tokens class="sticky top-0 z-30 flex items-center justify-between gap-4 bg-foreground px-4 text-small font-semibold text-background">
      {{ $t('gallery.previewBar') }}
      <a class="inline-flex min-h-11 items-center text-inherit underline" :href="base">{{ $t('common.close') }}</a>
    </div>

    <header
      :data-gcover="unlocked ? design.cover : 'zentriert'"
      class="relative grid place-items-center overflow-hidden before:absolute before:inset-0 before:z-1 before:content-['']"
      :class="[
        overlaid ? 'text-white' : 'text-foreground',
        unlocked ? 'min-h-[34svh]' : 'min-h-[100svh] max-[760px]:min-h-[82svh]',
        overlaid
          ? 'before:bg-[linear-gradient(rgba(12,10,9,.55),rgba(12,10,9,.55)),radial-gradient(115%_85%_at_50%_46%,rgba(12,10,9,.58)_0%,rgba(12,10,9,.80)_62%,rgba(12,10,9,.93)_100%)]'
          : 'before:bg-none',
      ]"
    >
      <img
        v-if="cover"
        :src="`${cover.src}?w=2400&fmt=jpeg`"
        alt=""
        class="absolute inset-0 size-full object-cover"
        :style="{ objectPosition: objectPosition(coverImage.focal) }"
      />

      <div v-if="project" data-tokens>
        <PortalHeader over />
      </div>

      <!-- data-tokens: the gate's title is a bare h1, and tokens.css sets one
           unlayered — 24px in the app's own sans, which beats any utility. -->
      <div data-tokens class="relative z-3 w-[min(560px,100%)] px-8 py-12 text-center">
        <span v-if="!project" class="mb-4 inline-block text-small  font-semibold  whitespace-nowrap uppercase text-inherit no-underline" :class="overlaid && 'rounded-full bg-[rgba(12,10,9,.72)] px-4 py-2'">
          {{ studioName }}
        </span>
        <h1
          class="font-[family-name:var(--font-display)] text-display  font-semibold  text-inherit"
        >
          {{ gallery.title }}
        </h1>
        <p v-if="subtitle" class="mt-4 text-body  font-normal text-inherit" :class="overlaid ? 'inline-block rounded-full bg-[rgba(12,10,9,.72)] px-4 py-2' : 'opacity-80'">
          {{ subtitle }}
        </p>
        <br v-if="subtitle && gallery.expiresAt && overlaid" />
        <p v-if="gallery.expiresAt" class="mt-2 text-body  font-normal" :class="[overlaid || expiring ? 'inline-block rounded-full px-4 py-2' : '', expiring ? 'bg-due-bg font-semibold text-due' : overlaid ? 'bg-[rgba(12,10,9,.72)] text-inherit' : 'text-inherit opacity-80']">
          {{ $t('gallery.onlineUntil', { date: dayDate(gallery.expiresAt) }) }}
        </p>
        <p v-if="downloadAfterPayment" class="mt-2 text-body  font-normal text-inherit opacity-80">
          {{ unbilled ? `${$t('gallery.downloadAfterPayment')} · ${formatEuros(unbilled.amount)} · ${$t('portal.dueOn', { date: dayDate(unbilled.dueOn) })}` : $t('gallery.downloadAfterPayment') }}
        </p>

        <template v-if="signin">
          <p class="mt-4 text-body font-normal text-inherit">{{ $t('gallery.signinToSee') }}</p>
          <Button class="mt-8" as="a" variant="portal" :href="signinUrl">{{ $t('gallery.signin') }}</Button>
        </template>

        <template v-if="!unlocked">
          <div class="mx-auto mt-12 mb-8 h-px w-12 bg-[rgba(242,237,233,.45)]" />

          <form @submit.prevent="submit">
            <Label
              class="mt-8 block text-left"
              :class="['mx-auto w-[min(340px,100%)] text-center', COVER_INPUT]"
            >
              <span class="mb-2 block text-small  font-semibold  uppercase text-faint">{{ $t('gallery.passwordLabel') }}</span>
              <Input v-model="form.password" type="password" autocomplete="off" required />
            </Label>

            <Button class="mt-4 ml-0 w-full justify-center px-4 py-3 text-body" type="submit" :disabled="form.processing">
              {{ $t('gallery.passwordOpen') }}
            </Button>
          </form>

          <p class="text-small  font-normal text-muted-foreground mt-2">{{ $t('gallery.passwordWhere') }}</p>

          <div
            v-if="form.errors.password"
            class="mt-4 rounded-md border border-[#40251A] bg-late-bg px-4 py-3 text-left text-small  font-normal text-[#E7B190]"
          >
            <b>{{ form.errors.password }}</b>
          </div>
        </template>
      </div>

      <a
        v-if="assets?.length && !unlocked"
        class="absolute bottom-8 left-1/2 z-2 flex -translate-x-1/2 flex-col items-center gap-2 rounded-full bg-[rgba(12,10,9,.72)] px-4 py-3 text-body  font-semibold  uppercase text-white [text-shadow:0_1px_12px_rgba(0,0,0,.7)] no-underline [&_svg]:size-4 [&_svg]:fill-none [&_svg]:stroke-current [&_svg]:stroke-[1.4]"
        href="#raster"
      >
        {{ $t('gallery.scrollCue') }}
        <svg viewBox="0 0 24 24"><path d="M12 5v14M6 13l6 6 6-6" /></svg>
      </a>
    </header>

    <template v-if="unlocked">
      <div v-if="openInvoice" class="mx-auto max-w-[1240px] px-8 pt-4 max-[760px]:px-4">
        <a
          data-testid="invoice-banner"
          class="flex items-center rounded-md border border-border px-4 py-3 text-body font-semibold text-foreground no-underline hover:border-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-solid focus-visible:outline-ring"
          :href="openInvoice.url"
        >
          {{ $t('gallery.invoiceOpenBanner', { amount: formatEuros(openInvoice.amount) }) }}
        </a>
      </div>

      <div
        class="sticky top-0 z-10 mx-auto flex max-w-[1240px] items-center justify-between gap-8 border-b border-border bg-[var(--bg)] px-8 py-4 max-[760px]:flex-wrap max-[760px]:gap-4 max-[760px]:px-4 transition-transform duration-300 ease-[cubic-bezier(.23,1,.32,1)] motion-reduce:transition-none"
        :class="barHidden && 'max-[760px]:-translate-y-full'"
      >
        <PortalBack v-if="project" class="min-[761px]:hidden" :href="`/projekte/${project.id}`" />
        <!-- tokens.css .who decides everything but the size and the colour -->
        <span
          class="m-0 pr-4 text-body  font-semibold  text-muted-foreground max-[760px]:hidden [&_b]:font-semibold [&_b]:text-foreground"
        >
          <b>{{ gallery.title }}</b>
          <template v-if="gallery.expiresAt"> · {{ $t('gallery.onlineUntil', { date: dayDate(gallery.expiresAt) }) }}</template>
        </span>
        <span
          v-if="bar.length > 1 && !signin"
          ref="tabs"
          class="relative mx-auto flex min-w-0 items-center gap-2 overflow-x-auto [scrollbar-width:none] max-[760px]:order-last max-[760px]:mx-0 max-[760px]:w-full [&::-webkit-scrollbar]:hidden"
        >
          <span
            v-if="indicator"
            aria-hidden="true"
            class="pointer-events-none absolute inset-y-0 left-0 rounded-[var(--r-pill)] bg-foreground motion-reduce:transition-none"
            :class="slide && 'transition-[transform,width] duration-300 ease-[cubic-bezier(.23,1,.32,1)]'"
            :style="{ width: `${indicator.w}px`, transform: `translateX(${indicator.x}px)` }"
          />
          <Button
            v-for="selection in bar"
            :key="selection.id"
            :ref="(el: unknown) => tabRef(selection.id, el)"
            :data-active="active === selection.id"
            class="relative min-h-11 data-[active=true]:bg-transparent"
            type="button"
            variant="portal-filter"
            @click="active = selection.id"
          >
            {{ selection.label }}
            <span class="tabular-nums opacity-55">{{ countOf(selection, assets?.length ?? 0) }}</span>
          </Button>
        </span>

        <span v-if="offers.lists && album" data-testid="album-counter" class="text-body font-semibold tabular-nums whitespace-nowrap">{{ albumLabel(album, t) }}</span>

        <Button v-if="needsEmailVerification && (offers.lists || offers.comments)" data-testid="bar-request-email" class="min-h-11 max-[760px]:ml-auto max-[760px]:shrink-0" variant="portal-ghost" type="button" @click="emailSheetOpen = true">
          {{ $t('gallery.emailConfirmAction') }}
        </Button>

        <Button v-if="lists && shown.length" class="min-h-11 max-[760px]:ml-auto max-[760px]:shrink-0" variant="portal-ghost" type="button" @click="startSelecting()">
          {{ $t('gallery.select') }}
        </Button>

        <Button v-if="shown.length" class="min-h-11 max-[760px]:ml-auto max-[760px]:shrink-0" variant="portal-ghost" type="button" @click="slideshow = { index: 0, from: 'grid' }">
          <svg viewBox="0 0 24 24" class="fill-current"><path d="M8 5v14l11-7z" /></svg>
          {{ $t('gallery.slideshow') }}
        </Button>

        <Button v-if="offers.share" class="max-[760px]:ml-auto max-[760px]:shrink-0" variant="portal-ghost" type="button" @click="shareGallery">
          {{ shareNote ?? $t('gallery.share') }}
        </Button>

        <Button v-if="offers.downloads" class="max-[760px]:ml-auto max-[760px]:shrink-0" as="a" variant="portal" :state="downloading ? 'loading' : undefined" :href="`/galerien/${gallery.id}/download`" @click="downloading = true">
          <svg viewBox="0 0 24 24"><path d="M12 4v12M6 11l6 6 6-6M5 20h14" /></svg>
          {{ $t('gallery.download') }}
        </Button>
        <Button v-else-if="payUrl" class="max-[760px]:ml-auto max-[760px]:shrink-0 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-solid focus-visible:outline-ring" as="a" variant="portal" :href="payUrl">
          {{ $t('gallery.payInvoice') }}
        </Button>
      </div>

      <p v-if="signinUrl && assets?.length" class="mx-auto max-w-[1240px] px-8 pt-8 text-body font-normal text-muted-foreground max-[760px]:px-4">
        {{ $t('gallery.signinForMore') }}
        <a class="text-foreground underline" :href="signinUrl">{{ $t('gallery.signin') }}</a>
      </p>

      <p v-if="lists && guests && isPrivate.size" class="m-0 mx-auto flex max-w-[1240px] flex-wrap items-center gap-x-4 px-8 pt-4 text-small text-muted-foreground max-[760px]:px-4">
        {{ $t('gallery.guestsSee', { visible: guests.visible, total: guests.total }) }}
        <a class="inline-flex min-h-11 items-center font-semibold text-action" :href="`${base}?vorschau=gaeste`">{{ $t('gallery.guestPreview') }}</a>
      </p>

      <!-- Justified rows: basis and grow follow the aspect ratio, so every row
           fills the width at one height. `columns` left ragged holes at the
           column ends. tileStyle caps how far the last row may stretch. -->
      <TransitionGroup
        v-if="shown.length"
        id="raster"
        data-tokens
        tag="main"
        name="tile"
        class="mx-auto max-w-[1240px] px-8 pt-12 pb-12 max-[760px]:px-4 max-[760px]:pt-4 max-[760px]:pb-8"
        :class="rows ? 'flex flex-wrap justify-center max-[760px]:grid max-[760px]:grid-cols-2' : 'block'"
      >
        <span
          v-for="(asset, index) in shown"
          :key="asset.key"
          :data-loaded="loaded.has(asset.key)"
          :data-key="asset.key"
          tabindex="0"
          class="group relative block select-none overflow-hidden focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-solid focus-visible:outline-ring [-webkit-touch-callout:none] rounded-[10px] bg-muted max-[760px]:rounded-md [&_img]:block [&_img]:size-full [&_img]:object-cover"
          :class="[selecting ? 'cursor-pointer' : 'cursor-zoom-in', rows && 'max-[760px]:[aspect-ratio:1!important] max-[760px]:[flex:none!important] max-[760px]:[max-width:none!important]']"
          :style="tileStyle(asset)"
          :role="selecting ? 'checkbox' : 'button'"
          :aria-checked="selecting ? selected.has(asset.key) : undefined"
          :aria-label="$t(selecting ? 'gallery.selectImage' : 'gallery.position', { at: index + 1, of: shown.length })"
          @click="tileClick(index, asset.key)"
          @keydown.enter.self.prevent="tileClick(index, asset.key)"
          @keydown.space.self.prevent="tileClick(index, asset.key)"
          @pointerdown="pressStart($event, asset.key)"
          @pointermove="pressMove"
          @pointerup="press.cancel"
          @pointercancel="press.cancel"
          @contextmenu="lists && $event.preventDefault()"
        >
          <span aria-hidden="true" class="pointer-events-none absolute inset-0 animate-pulse bg-foreground/5 transition-opacity duration-300 group-data-[loaded=true]:animate-none group-data-[loaded=true]:opacity-0 motion-reduce:animate-none" />

          <!-- The list menu replaces the single heart as soon as a client is
               signed in; a guest never sees it. -->
          <span v-if="isPrivate.has(asset.key)" aria-hidden="true" class="pointer-events-none absolute inset-0 z-2 bg-background/50" />
          <span v-if="isPrivate.has(asset.key)" class="absolute top-2 left-2 z-3 grid size-8 place-items-center rounded-full bg-[rgba(12,10,9,.72)] text-white [&_svg]:size-4 [&_svg]:fill-none [&_svg]:stroke-current [&_svg]:stroke-[1.5]">
            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M7 11V8a5 5 0 0110 0v3M5 11h14v9H5z" /></svg>
            <span class="sr-only">{{ $t('gallery.private') }}</span>
          </span>
          <span
            v-if="selecting"
            aria-hidden="true"
            class="pointer-events-none absolute top-2 right-2 z-4 grid size-8 place-items-center rounded-full border-2 border-white text-white [&_svg]:size-4 [&_svg]:fill-none [&_svg]:stroke-current [&_svg]:stroke-2"
            :class="selected.has(asset.key) ? 'bg-action' : 'bg-[rgba(12,10,9,.4)]'"
          >
            <svg v-if="selected.has(asset.key)" viewBox="0 0 24 24"><path d="M5 12l5 5 9-10" /></svg>
          </span>

          <button
            v-if="!selecting && offers.lists && hasNamedLists"
            class="absolute top-2.5 right-2.5 z-4 grid size-11 cursor-pointer place-items-center rounded-full border-0 bg-[rgba(12,10,9,.55)] text-white backdrop-blur-[8px] [&_svg]:size-5 [&_svg]:stroke-current [&_svg]:stroke-[1.5]"
            :class="isHeart(asset.key) ? '[&_svg]:fill-current' : '[&_svg]:fill-none'"
            data-list-menu
            type="button"
            :aria-label="$t('gallery.listImage', { at: index + 1, of: shown.length })"
            :aria-expanded="menu === asset.key"
            @click.stop="menu = menu === asset.key ? null : asset.key"
          >
            <svg viewBox="0 0 24 24"><path d="M12 20s-7-4.4-7-9.5A4.5 4.5 0 0112 8a4.5 4.5 0 017 2.5c0 5.1-7 9.5-7 9.5z" /></svg>
          </button>

          <button
            v-else-if="!selecting && offers.lists"
            class="absolute top-2.5 right-2.5 z-4 grid size-11 cursor-pointer place-items-center rounded-full border-0 bg-[rgba(12,10,9,.55)] text-white backdrop-blur-[8px] [&_svg]:size-5 [&_svg]:stroke-current [&_svg]:stroke-[1.5] [&_svg]:transition-transform [&_svg]:duration-150 motion-reduce:[&_svg]:transition-none"
            :class="[isHeart(asset.key) ? '[&_svg]:fill-current' : '[&_svg]:fill-none', bursting === asset.key && '[&_svg]:scale-125']"
            type="button"
            :aria-label="$t('gallery.favoriteImage', { at: index + 1, of: shown.length })"
            :aria-pressed="isHeart(asset.key)"
            @click.stop="heart(asset.key)"
          >
            <svg viewBox="0 0 24 24"><path d="M12 20s-7-4.4-7-9.5A4.5 4.5 0 0112 8a4.5 4.5 0 017 2.5c0 5.1-7 9.5-7 9.5z" /></svg>
          </button>

          <span v-if="menu === asset.key" data-list-menu class="absolute top-12 right-2.5 z-5 w-[216px] rounded-md border border-line-hover bg-muted p-2" @click.stop="menuClick">
            <label v-for="list in lists" :key="list.id" class="flex cursor-pointer items-center gap-2 rounded-[var(--r-sm)] px-2 py-2 text-small  font-semibold text-foreground hover:bg-[rgba(255,255,255,.06)]">
              <Checkbox
                :model-value="onList(list, asset.key)"
                :disabled="list.locked"
                @update:model-value="toggle(list, asset.key)"
              />
              {{ list.name ?? $t('gallery.heart') }}
              <span class="ml-auto text-small tabular-nums text-muted-foreground">{{ list.keys.length }}</span>
            </label>
          </span>

          <PortalImage
            :src="`${asset.src}?w=800&fmt=jpeg`"
            :srcset="srcSet(asset.src, 'jpeg', GRID_WIDTHS)"
            :sizes="SIZES"
            :sources="[
              { type: 'image/avif', srcset: srcSet(asset.src, 'avif', GRID_WIDTHS) },
              { type: 'image/webp', srcset: srcSet(asset.src, 'webp', GRID_WIDTHS) },
            ]"
            :width="asset.width ?? undefined"
            :height="asset.height ?? undefined"
            loading="lazy"
            class="tile-img opacity-0 group-data-[loaded=true]:opacity-100"
            @load="markLoaded(asset.key)"
            @error="markLoaded(asset.key)"
          />
        </span>
      </TransitionGroup>

      <!-- Unlocked over a gallery nobody has published yet: a real state,
           and the studio's link is already out there, so it says so. -->
      <p v-if="!shown.length && !signin" class="text-small  font-normal text-muted-foreground mt-2 px-8 py-12">
        {{ locked ? $t('gallery.locked') : assets?.length ? $t('gallery.listEmpty') : $t('gallery.imagesPending') }}
      </p>

      <GalleryLightbox
        v-model="openAt"
        :gallery-id="gallery.id"
        :title="gallery.title"
        :assets="shown"
        :lists="lists"
        :offers="offers"
        :share-url="shareUrl"
        :unhiding="active === HIDDEN"
        :hearted="isFavourite"
        :private-keys="lists ? isPrivate : null"
        :needs-email-verification="needsEmailVerification"
        :paused="sheetOpen || emailSheetOpen"
        @favorite="heart"
        @private="privateFromView"
        @request-email="emailSheetOpen = true"
        @slideshow="(i) => { openAt = null; slideshow = { index: i, from: 'single' } }"
      />

      <GallerySlideshow
        v-if="slideshow"
        v-model:index="slideshow.index"
        :assets="shown"
        :title="gallery.title"
        :label="slideshowLabel"
        :favorites="offers.lists"
        :hearted="isFavourite"
        :paused="emailSheetOpen || sheetOpen"
        @favorite="heart"
        @end="endSlideshow"
      />

      <GalleryIntro v-if="introOpen" :rows="introLines" @done="introDone" />

      <!-- The couple's own half of their gallery, under the pictures. A
           guest never receives any of it. -->
      <section
        v-if="offers.lists && lists"
        class="mx-auto grid max-w-[1240px] grid-cols-[minmax(0,1fr)] gap-12 border-t border-border px-8 py-12 max-[760px]:px-4 min-[1100px]:grid-cols-[minmax(0,1fr)_320px] [&>div:not(:first-child)]:mt-12"
      >
        <div v-if="hasFavourites">
          <p class="mb-4 text-small  font-semibold  uppercase text-faint">{{ $t('gallery.listsTitle') }}</p>

          <div v-for="(list, index) in lists" :key="list.listId" :class="index > 0 && 'mt-8'">
            <div
              class="mb-4 flex flex-wrap items-baseline gap-4 [&_b]:text-body [&_b]: [&_b]:font-semibold [&_b]:text-foreground [&_button]:cursor-pointer [&_button]:border-0 [&_button]:bg-none [&_button]:p-0 [&_button]:text-small [&_button]: [&_button]:font-normal [&_button]:text-muted-foreground [&_button:hover]:text-foreground"
            >
              <b>{{ list.name ?? $t('gallery.heart') }}</b>
              <span class="text-small  font-normal text-muted-foreground flex-1">
                {{ $t('gallery.ofCount', { picked: list.keys.length, total: assets?.length ?? 0 }) }}
              </span>
              <template v-if="list.name !== null && list.id !== 'album'">
                <button type="button" @click="rename(list)">{{ $t('gallery.renameList') }}</button>
                <HoldToConfirm variant="ghost" class="hover:text-destructive!" @confirm="remove(list)">
                  {{ $t('common.remove') }}
                </HoldToConfirm>
              </template>
            </div>

            <div v-if="list.id === 'album' && album" class="mb-4 flex flex-col gap-2 text-small text-muted-foreground">
              <div v-if="album.deadlineOn || album.extraPriceCents != null" class="flex flex-wrap items-center gap-4">
                <span v-if="album.deadlinePassed && album.status === 'draft'" data-testid="album-deadline-expired" class="font-semibold text-due">
                  {{ $t('gallery.albumDeadlineExpired') }}
                </span>
                <span v-else-if="album.deadlineOn">
                  {{ $t('gallery.albumDeadline', { date: dayDate(album.deadlineOn) }) }}
                </span>
                <span v-if="album.extraPriceCents != null && albumSurcharge === 0 && album.limit !== null">
                  {{ $t('gallery.albumExtraPrice', { price: formatEuros(album.extraPriceCents) }) }}
                </span>
              </div>

              <div class="flex flex-wrap items-center gap-4">
                <template v-if="albumLocked">
                  <span v-if="album.status === 'accepted' && album.acceptedAt">{{ $t('gallery.albumAccepted', { date: dayDate(album.acceptedAt) }) }}</span>
                  <span v-else-if="album.sentAt">{{ $t('gallery.albumSent', { date: dayDate(album.sentAt) }) }}</span>
                  <span data-testid="album-locked">{{ $t('gallery.albumLocked') }}</span>
                  <span v-if="albumSurcharge > 0 && albumOver(album) > 0" data-testid="album-surcharge" class="font-semibold text-foreground">
                    {{ $t('gallery.albumSurcharge', { count: albumOver(album), amount: formatEuros(albumSurcharge) }, albumOver(album)) }}
                  </span>
                  <Button v-if="messaging" as="a" variant="portal-ghost" href="/nachrichten">{{ $t('gallery.albumRequestChange') }}</Button>
                </template>
                <template v-else>
                  <span v-if="albumSurcharge > 0 && albumOver(album) > 0" data-testid="album-surcharge" class="font-semibold text-due">
                    {{ $t('gallery.albumSurcharge', { count: albumOver(album), amount: formatEuros(albumSurcharge) }, albumOver(album)) }}
                  </span>
                  <span v-else-if="albumOver(album)" class="text-due">{{ $t('gallery.albumOver', { over: albumOver(album) }) }}</span>
                  <AlertDialog v-if="album.status === 'draft' && album.count">
                    <AlertDialogTrigger as-child>
                      <Button variant="portal" type="button">{{ $t('gallery.albumSend') }}</Button>
                    </AlertDialogTrigger>
                    <AlertDialogContent>
                      <AlertDialogHeader>
                        <AlertDialogTitle>{{ $t('gallery.albumSendTitle', { count: album.count }) }}</AlertDialogTitle>
                        <AlertDialogDescription>
                          {{ $t('gallery.albumSendBody') }}
                          <template v-if="albumSurcharge > 0 && albumOver(album) > 0">
                            {{ ' ' }}{{ $t('gallery.albumSurcharge', { count: albumOver(album), amount: formatEuros(albumSurcharge) }, albumOver(album)) }}
                          </template>
                        </AlertDialogDescription>
                      </AlertDialogHeader>
                      <div class="flex flex-col gap-2 py-2">
                        <Label for="album-submitted-note">{{ $t('gallery.albumNoteLabel') }}</Label>
                        <Input id="album-submitted-note" v-model="albumNote" type="text" maxlength="2000" />
                      </div>
                      <AlertDialogFooter>
                        <AlertDialogCancel>{{ $t('gallery.albumSendCancel') }}</AlertDialogCancel>
                        <AlertDialogAction @click="sendAlbum">{{ $t('gallery.albumSendAction', { count: album.count }) }}</AlertDialogAction>
                      </AlertDialogFooter>
                    </AlertDialogContent>
                  </AlertDialog>
                </template>
              </div>

              <p v-if="albumLocked && album.submittedNote" class="m-0 text-small text-foreground">
                {{ album.submittedNote }}
              </p>
            </div>

            <div
              v-if="list.covers.length"
              class="grid grid-cols-[repeat(auto-fill,minmax(84px,1fr))] gap-2 [&_button]:aspect-square [&_button]:cursor-zoom-in [&_button]:overflow-hidden [&_button]:rounded-[var(--r-sm)] [&_button]:border-0 [&_button]:bg-none [&_button]:p-0 [&_img]:block [&_img]:size-full [&_img]:object-cover"
            >
              <button
                v-for="(src, index) in list.covers"
                :key="src"
                type="button"
                @click="openList(list.keys[index])"
              >
                <img :src="`${src}?w=400&fmt=jpeg`" alt="" loading="lazy" />
              </button>
            </div>
            <p v-else class="text-small  font-normal text-muted-foreground mt-2">{{ $t('gallery.listEmpty') }}</p>
          </div>

          <form class="mt-8 grid gap-4 min-[761px]:flex min-[761px]:items-end" @submit.prevent="addList">
            <Label class="block flex-1">
              <span class="mb-2 block text-small  text-foreground">{{ $t('gallery.newListName') }}</span>
              <Input v-model="listForm.name" type="text" />
            </Label>
            <Button class="min-h-11 w-full justify-center disabled:opacity-60 min-[761px]:w-auto" type="submit" variant="portal-ghost" :disabled="!listForm.name">{{ $t('gallery.newList') }}</Button>
          </form>
        </div>

        <div>
          <p class="mb-4 text-small  font-semibold  uppercase text-faint">{{ $t('gallery.shareTitle') }}</p>
          <div
            class="flex items-center gap-4 rounded-md border border-border p-4 [&_button]:cursor-pointer [&_button]:border-0 [&_button]:bg-none [&_button]:p-0 [&_button]:text-small [&_button]: [&_button]:font-semibold [&_button]:text-action [&_code]:min-w-0 [&_code]:flex-1 [&_code]:overflow-hidden [&_code]:text-small [&_code]:text-ellipsis [&_code]:whitespace-nowrap [&_code]:text-muted-foreground"
          >
            <code>{{ gallery.url }}</code>
            <CopyButton :value="gallery.url" variant="ghost" />
          </div>

          <GalleryGates v-if="gates" :gates="gates" :messaging="messaging" />

          <p v-if="guests" class="mt-4 text-small  tabular-nums text-muted-foreground">
            {{ $t('gallery.guestsLine', { views: $t('gallery.views', guests.views), comments: $t('gallery.comments', guests.comments) }) }}
          </p>
        </div>
      </section>

      <footer
        class="mx-auto flex max-w-[1240px] flex-wrap justify-between gap-8 border-t border-border px-8 pt-12 pb-12 max-[760px]:px-4 text-small text-muted-foreground"
      >
        <span>{{ studioName }}</span>
        <a href="/impressum">{{ $t('portal.footerImpressum') }}</a>
      </footer>

      <header v-if="selecting" data-tokens class="fixed inset-x-0 top-0 z-30 flex items-center justify-between gap-4 border-b border-border bg-[var(--bg)] px-4 py-2">
        <button class="min-h-11 min-w-11 cursor-pointer border-0 bg-transparent p-0 text-body font-semibold text-foreground" type="button" @click="stopSelecting">{{ $t('common.cancel') }}</button>
        <span class="text-body font-semibold tabular-nums text-foreground">{{ $t('gallery.selectedCount', chosen.length) }}</span>
        <button class="min-h-11 min-w-11 cursor-pointer border-0 bg-transparent p-0 text-body font-semibold text-action" type="button" @click="selectAll">{{ $t('gallery.all') }}</button>
      </header>

      <div
        v-if="selecting"
        ref="selectionBar"
        data-tokens
        class="fixed inset-x-0 z-30 border-t border-border bg-[var(--bg)]"
        :class="project ? 'bottom-[calc(57px+env(safe-area-inset-bottom))] min-[761px]:bottom-0 min-[761px]:pb-[env(safe-area-inset-bottom)]' : 'bottom-0 pb-[env(safe-area-inset-bottom)]'"
      >
        <div v-if="listPicker" class="flex flex-col border-b border-border px-4 py-2">
          <button
            v-for="list in lists?.filter((l) => l.name !== null)"
            :key="list.id"
            class="min-h-11 cursor-pointer border-0 bg-transparent p-0 text-left text-body text-foreground disabled:cursor-default disabled:opacity-40"
            type="button"
            :disabled="list.locked"
            @click="addSelectedTo(list)"
          >
            {{ list.name }}
          </button>
        </div>

        <div class="flex items-stretch justify-around px-2 py-2 [&_button]:flex [&_button]:min-h-11 [&_button]:min-w-11 [&_button]:flex-1 [&_button]:cursor-pointer [&_button]:flex-col [&_button]:items-center [&_button]:justify-center [&_button]:gap-1 [&_button]:border-0 [&_button]:bg-transparent [&_button]:p-0 [&_button]:text-small [&_button]:font-semibold [&_button]:text-foreground [&_button:disabled]:opacity-40 [&_svg]:size-5 [&_svg]:fill-none [&_svg]:stroke-current [&_svg]:stroke-[1.5]">
          <button v-if="offers.lists" type="button" :disabled="!chosen.length" @click="favoriteSelected">
            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 20s-7-4.4-7-9.5A4.5 4.5 0 0112 8a4.5 4.5 0 017 2.5c0 5.1-7 9.5-7 9.5z" /></svg>
            {{ $t('gallery.favorite') }}
          </button>
          <button v-if="offers.lists && hasNamedLists" type="button" :disabled="!chosen.length" :aria-expanded="listPicker" @click="listPicker = !listPicker">
            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M5 7h14M5 12h14M5 17h9" /></svg>
            {{ $t('gallery.toList') }}
          </button>
          <button type="button" :disabled="!chosen.length" @click="onPrivate">
            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M7 11V8a5 5 0 0110 0v3M5 11h14v9H5z" /></svg>
            {{ privateOn ? $t('gallery.privateAction') : $t('gallery.makeVisible') }}
          </button>
        </div>
      </div>

      <GalleryPrivateSheet v-if="sheetOpen" :count="toChange(chosen, isPrivate, true).length" @confirm="confirmSheet" @cancel="sheetOpen = false" />
      <GalleryEmailSheet v-if="emailSheetOpen" :gallery-id="gallery.id" @close="emailSheetOpen = false" />

      <!-- Die Live-Region steht vor ihrem Text; erst dann sagt ein Screenreader ihn an. -->
      <div role="status" aria-live="polite" data-tokens class="pointer-events-none fixed inset-x-0 z-60 flex justify-center px-4" :style="{ bottom: toastBottom }">
        <p
          v-if="toast"
          class="pointer-events-auto m-0 flex max-w-[560px] items-center gap-4 rounded-3xl bg-[rgba(12,10,9,.9)] py-2 pl-4 text-small font-semibold text-white"
          :class="toast.undo ? 'pr-2' : 'pr-4'"
        >
          {{ toast.text }}
          <button v-if="toast.undo" class="min-h-11 min-w-11 shrink-0 cursor-pointer rounded-full border-0 bg-transparent px-4 text-small font-semibold text-action" type="button" @click="undoPrivate">{{ $t('common.undo') }}</button>
        </p>
      </div>
    </template>
  </div>
</template>

<style scoped>
.tile-img {
  filter: blur(12px);
  transform: scale(1.04);
  transition:
    opacity 650ms cubic-bezier(0.23, 1, 0.32, 1),
    filter 650ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 1.2s cubic-bezier(0.22, 0.61, 0.36, 1);
}

[data-loaded='true'] .tile-img {
  filter: none;
  transform: none;
}

[data-loaded='true']:hover .tile-img {
  transform: scale(1.03);
}

.tile-move {
  transition: transform 400ms cubic-bezier(0.23, 1, 0.32, 1);
}

.tile-enter-active {
  transition:
    opacity 200ms cubic-bezier(0.23, 1, 0.32, 1),
    scale 200ms cubic-bezier(0.23, 1, 0.32, 1);
}

.tile-enter-from {
  opacity: 0;
  scale: 0.97;
}

@media (prefers-reduced-motion: reduce) {
  .tile-img,
  .tile-move,
  .tile-enter-active {
    transition: none;
  }

  .tile-img {
    filter: none;
    transform: none;
  }
}
</style>
