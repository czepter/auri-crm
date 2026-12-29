<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { srcSet, STAGE_WIDTHS } from '@/portal/lib/images'
import { followRedirect } from '@/portal/lib/expiredRedirect'
import { albumOf, keyIntent, stepIndex, swipeIntent } from '@/portal/lib/lightbox'
import { shareLink } from '@/portal/lib/share'
import { useI18n } from 'vue-i18n'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { Input } from '@/ui/input'

type Asset = { key: string; width: number | null; height: number | null; src: string }
type Comment = { key: string; body: string; author: string; own: boolean; studio?: boolean; createdAt: string }
type List = { id: string; name: string | null; keys: string[]; limit?: number | null; locked?: boolean }

const props = defineProps<{
  galleryId: string
  title: string | null
  assets: Asset[]
  // G-01 (#229): two roles, one screen. A guest gets the heart; a signed-in
  // client gets their lists — null is the guest.
  lists: List[] | null
  offers: { downloads: boolean; original: boolean; lists: boolean; comments: boolean; hide: boolean; share: boolean }
  shareUrl: string
  // Ausgeblendete Bilder zeigt nur der eigene Eintrag der Leiste; dort heißt die Aktion Einblenden.
  unhiding: boolean
  hearted: (key: string) => boolean
  // AURIC-133: nur der Kunde stellt privat; null ist der Gast.
  privateKeys?: Set<string> | null
  needsEmailVerification?: boolean
  // Ein Dialog darüber (Privat-Sheet) hat die Tasten.
  paused?: boolean
}>()

const emit = defineEmits<{ favorite: [key: string]; private: [key: string]; slideshow: [index: number]; requestEmail: [] }>()

const open = defineModel<number | null>({ required: true })
const { t } = useI18n()
const shareNote = ref<string | null>(null)

const comments = ref<Comment[]>([])
const draft = ref('')
const authorName = ref(typeof localStorage !== 'undefined' ? (localStorage.getItem('gallery_guest_name') ?? '') : '')
const commentError = ref<string | null>(null)
const listsOpen = ref(false)
const sending = ref(false)
const sent = ref(false)
const stageLoaded = ref(false)
const lastIndex = ref(0)
const root = ref<HTMLElement | null>(null)
const listsRoot = ref<HTMLElement | null>(null)
const strip = ref<HTMLElement | null>(null)

const needsName = computed(() => props.lists === null)

// Keeps the last picture on screen while the overlay fades out.
const at = computed(() => open.value ?? lastIndex.value)
const asset = computed(() => props.assets[at.value] ?? null)
const forAsset = computed(() => comments.value.filter((c) => c.key === asset.value?.key))
const base = computed(() => `/galerien/${props.galleryId}`)

const album = computed(() => albumOf(props.lists))
const namedLists = computed(() => (props.lists ?? []).filter((l) => l.name !== null))
const onAlbum = computed(() => (asset.value && album.value ? album.value.keys.includes(asset.value.key) : false))
const onNamedList = computed(() => (asset.value ? namedLists.value.some((l) => l.keys.includes(asset.value!.key)) : false))
const listButton = computed<'album' | 'menu' | null>(() => {
  if (props.lists === null || !props.offers.lists) return null
  if (album.value) return 'album'

  return namedLists.value.length ? 'menu' : null
})
const privateOffered = computed(() => props.privateKeys != null)

function isPrivate(item: Asset) {
  return props.privateKeys?.has(item.key) ?? false
}

const FOCUS = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-solid focus-visible:outline-ring'
const TOGGLE = `inline-flex min-h-13 min-w-0 flex-[0_1_200px] cursor-pointer items-center justify-center gap-2 rounded-md border bg-transparent p-0 text-small font-semibold hover:text-foreground [&_svg]:size-5 [&_svg]:stroke-[1.5] [&_svg]:flex-none [&_svg]:stroke-current [&_svg]:[stroke-linecap:round] [&_svg]:[stroke-linejoin:round] ${FOCUS}`
const PRESSED = 'border-action text-action [&_svg]:fill-current'
const IDLE = 'border-border text-muted-foreground [&_svg]:fill-none'

function thumbLabel(item: Asset, index: number) {
  return [t('gallery.thumb', { n: index + 1 }), props.hearted(item.key) && t('gallery.favorite'), isPrivate(item) && t('gallery.private')]
    .filter(Boolean)
    .join(', ')
}

async function load() {
  const response = await fetch(`${base.value}/beteiligung`, { headers: { Accept: 'application/json' } })

  if (!response.ok) return

  const body = await response.json()
  comments.value = body.comments
}

// One CSRF-bearing POST helper; Inertia's router is for page visits, and
// none of these change the page.
async function post(path: string, payload: Record<string, string>) {
  const response = await fetch(base.value + path, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
    },
    body: JSON.stringify(payload),
  })

  await followRedirect(response)

  return response
}

// The same checkbox set the grid tile opens, so a picture lands on a list
// from wherever the client happens to be looking at it.
function toggleList(list: List) {
  if (!asset.value || list.locked) return

  router.post(
    `${base.value}/eure-auswahl/listen/${list.id}/bild`,
    { key: asset.value.key },
    { preserveScroll: true, preserveState: true },
  )
}

function togglePrivate() {
  if (asset.value) emit('private', asset.value.key)
}

async function sendComment() {
  if (!asset.value || sending.value || draft.value.trim() === '') return
  if (needsName.value && authorName.value.trim() === '') return

  sending.value = true
  commentError.value = null

  try {
    const payload: Record<string, string> = { key: asset.value.key, body: draft.value }
    if (needsName.value) payload.name = authorName.value.trim()

    const response = await post('/kommentar', payload)

    if (!response.ok) {
      commentError.value = response.status === 403
        ? t('gallery.commentEmailRequired')
        : response.status === 429
          ? t('gallery.commentRateLimited')
          : t('gallery.commentFailed')
      return
    }

    if (needsName.value && typeof localStorage !== 'undefined') {
      localStorage.setItem('gallery_guest_name', authorName.value.trim())
    }

    const { comment } = await response.json()
    comments.value = [...comments.value, comment]
    draft.value = ''
    sent.value = true
    setTimeout(() => (sent.value = false), 2000)
  } catch {
    commentError.value = t('gallery.commentFailed')
  } finally {
    sending.value = false
  }
}

async function hide() {
  if (!asset.value) return

  const response = await post('/ausblenden', { key: asset.value.key })

  if (response.ok) router.reload({ only: ['assets', 'hiddenAssets'] })
}

async function share() {
  const result = await shareLink(props.shareUrl, props.title)

  shareNote.value = result === 'copied' ? t('gallery.copied') : result === 'failed' ? t('gallery.copyFailed') : null
  setTimeout(() => (shareNote.value = null), 2000)
}

// Nach dem Ausblenden rückt die Liste zusammen; die Ansicht bleibt auf einem Bild.
watch(
  () => props.assets.length,
  (length) => {
    if (open.value === null) return

    if (length === 0) open.value = null
    else if (open.value >= length) open.value = length - 1
  },
)

function step(by: number) {
  if (open.value === null) return

  open.value = stepIndex(open.value, by, props.assets.length)
  listsOpen.value = false
}

function trapFocus(event: KeyboardEvent) {
  const items = [...(root.value?.querySelectorAll<HTMLElement>('a[href], button, input') ?? [])]
  const first = items[0]
  const last = items[items.length - 1]

  if (!first || !root.value) return

  const active = document.activeElement

  if (!root.value.contains(active) || (event.shiftKey && active === first)) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && active === last) {
    event.preventDefault()
    first.focus()
  }
}

let swipeFrom: { x: number; y: number } | null = null

function swipeStart(event: PointerEvent) {
  swipeFrom = event.pointerType === 'touch' ? { x: event.clientX, y: event.clientY } : null
}

function swipeEnd(event: PointerEvent) {
  if (!swipeFrom) return

  const intent = swipeIntent(event.clientX - swipeFrom.x, event.clientY - swipeFrom.y)
  swipeFrom = null

  if (intent) step(intent === 'next' ? 1 : -1)
}

function onKey(event: KeyboardEvent) {
  if (props.paused) return
  if (open.value === null) return

  if (event.key === 'Tab') return trapFocus(event)

  // Not every keydown target is an element — one dispatched on the window
  // has no matches() — and an arrow key inside a field belongs to the field.
  const target = event.target as Element | null
  const typing = typeof target?.matches === 'function' && target.matches('input, textarea, select')
  const intent = keyIntent(event.key, typing, event.ctrlKey || event.metaKey || event.altKey)

  if (intent === 'close') {
    if (listsOpen.value) listsOpen.value = false
    else open.value = null
  }
  if (intent === 'prev') step(-1)
  if (intent === 'next') step(1)
  if (intent === 'favorite' && props.offers.lists && asset.value) {
    if (props.needsEmailVerification && props.lists === null) emit('requestEmail')
    else emit('favorite', asset.value.key)
  }
  if (intent === 'list' && listButton.value === 'album' && !album.value!.locked) toggleList(album.value!)
  if (intent === 'list' && listButton.value === 'menu') listsOpen.value = !listsOpen.value
  if (intent === 'private' && privateOffered.value) togglePrivate()
}

function preload(index: number) {
  const neighbour = props.assets[index]

  if (!neighbour) return

  const image = new Image()
  image.sizes = '72vw'
  image.srcset = srcSet(neighbour.src, 'jpeg', STAGE_WIDTHS)
  image.src = `${neighbour.src}?w=1600&fmt=jpeg`
}

function onOutside(event: PointerEvent) {
  if (!listsRoot.value?.contains(event.target as Node)) listsOpen.value = false
}

watch(listsOpen, (value) => {
  if (value) window.addEventListener('pointerdown', onOutside)
  else window.removeEventListener('pointerdown', onOutside)
})

let returnFocus: HTMLElement | null = null
let bodyOverflow = ''

async function shown(index: number) {
  stageLoaded.value = false
  preload(stepIndex(index, 1, props.assets.length))
  preload(stepIndex(index, -1, props.assets.length))

  await nextTick()

  strip.value?.children[index]?.scrollIntoView({
    inline: 'center',
    block: 'nearest',
    behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
  })
}

watch(open, async (value, previous) => {
  if (value !== null) {
    lastIndex.value = value
    shown(value)
  }

  if (value !== null && previous === null) {
    returnFocus = document.activeElement as HTMLElement | null
    bodyOverflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    await nextTick()
    root.value?.focus()
  }

  if (value === null && previous !== null) {
    document.body.style.overflow = bodyOverflow
    listsOpen.value = false
    returnFocus?.focus()
  }

  // sendComment reads the asset key at send time, so a draft that outlives
  // the picture it was typed under would file against the next one.
  draft.value = ''
  sent.value = false
  commentError.value = null

  // Fetched once the first picture opens rather than on page load: a visitor
  // who only scrolls the grid never asks for either.
  if (value !== null && previous === null) load()
})

onMounted(() => window.addEventListener('keydown', onKey))
onUnmounted(() => {
  window.removeEventListener('keydown', onKey)
  window.removeEventListener('pointerdown', onOutside)

  if (open.value !== null) document.body.style.overflow = bodyOverflow
})

function time(iso: string) {
  return new Date(iso).toLocaleString('de-DE', {
    day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
  })
}
</script>

<template>
  <!-- data-tokens: the svg reset in tokens.css is unlayered and would beat
       every stroke-width here. Switched off, the reset's own defaults are
       spelled out per class below. -->
  <Transition
    enter-active-class="transition-opacity duration-200 motion-reduce:transition-none"
    leave-active-class="transition-opacity duration-150 motion-reduce:transition-none"
    enter-from-class="opacity-0"
    leave-to-class="opacity-0"
  >
  <div
    v-if="open !== null && asset"
    ref="root"
    data-tokens
    role="dialog"
    aria-modal="true"
    tabindex="-1"
    class="fixed inset-0 z-50 flex flex-col bg-background outline-none"
  >
    <header class="flex flex-wrap items-center justify-between gap-4 px-8 py-4">
      <button
        type="button"
        class="inline-flex min-h-11 cursor-pointer items-center gap-2 border-0 bg-none p-0 text-small font-semibold text-muted-foreground no-underline hover:text-foreground [&_svg]:size-4 [&_svg]:stroke-[1.6] [&_svg]:flex-none [&_svg]:fill-none [&_svg]:stroke-current [&_svg]:[stroke-linecap:round] [&_svg]:[stroke-linejoin:round]"
        :class="FOCUS"
        @click="open = null"
      >
        <svg viewBox="0 0 24 24"><path d="M15 6l-6 6 6 6" /></svg>
        {{ $t('gallery.toGallery') }}
      </button>
      <span aria-live="polite" aria-atomic="true" class="text-small font-normal tabular-nums text-muted-foreground">{{ $t('gallery.position', { at: at + 1, of: assets.length }) }}</span>
      <div class="flex flex-wrap items-center gap-2">
        <button
          type="button"
          class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-full border border-line-hover bg-transparent px-4 py-2 text-small font-semibold text-foreground hover:border-foreground [&_svg]:size-4 [&_svg]:flex-none [&_svg]:fill-current"
          :class="FOCUS"
          @click="emit('slideshow', at)"
        >
          <svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z" /></svg>
          {{ $t('gallery.slideshow') }}
        </button>
        <span
          v-if="album"
          class="inline-flex min-h-11 items-center rounded-full border border-border px-4 py-2 text-small font-semibold tabular-nums text-muted-foreground"
        >
          {{ $t('gallery.albumCount', { count: album.keys.length, limit: album.limit }) }}
        </span>
      </div>
    </header>

    <div
      class="grid min-h-0 flex-1 grid-cols-[minmax(0,1fr)_300px] grid-rows-[minmax(0,1fr)] gap-8 px-8 max-[860px]:grid-cols-[minmax(0,1fr)] max-[860px]:grid-rows-[minmax(0,1fr)_auto]"
    >
      <div class="flex min-h-0 flex-col gap-4">
      <!-- mt-4 is tokens.css .stage's own margin, which this stage never asked
           for and has always had: two files spell the same name. -->
      <div
        class="relative mt-4 grid min-h-0 flex-1 touch-pan-y grid-cols-[minmax(0,1fr)] grid-rows-[minmax(0,1fr)] place-items-center [&>img]:col-start-1 [&>img]:row-start-1 [&>img]:block [&>img]:size-full [&>img]:object-contain"
        @pointerdown="swipeStart"
        @pointerup="swipeEnd"
        @pointercancel="swipeFrom = null"
      >
        <button
          type="button"
          class="absolute top-1/2 z-1 grid size-13 -translate-y-1/2 cursor-pointer place-items-center rounded-full border-0 bg-[rgba(255,255,255,.14)] text-foreground hover:bg-[rgba(255,255,255,.24)] [&_svg]:size-6 [&_svg]:stroke-[1.6] [&_svg]:flex-none [&_svg]:fill-none [&_svg]:stroke-current [&_svg]:[stroke-linecap:round] [&_svg]:[stroke-linejoin:round] left-0"
          :class="FOCUS"
          :title="$t('gallery.previous')"
          :aria-label="$t('gallery.previous')"
          @click="step(-1)"
        >
          <svg viewBox="0 0 24 24"><path d="M15 6l-6 6 6 6" /></svg>
        </button>
        <img :src="`${asset.src}?w=400&fmt=jpeg`" alt="" class="blur-sm" aria-hidden="true" />
        <img
          :key="asset.key"
          :src="`${asset.src}?w=1600&fmt=jpeg`"
          :srcset="srcSet(asset.src, 'jpeg', STAGE_WIDTHS)"
          sizes="72vw"
          alt=""
          class="relative transition-opacity duration-300 motion-reduce:transition-none"
          :class="stageLoaded ? 'opacity-100' : 'opacity-0'"
          @load="stageLoaded = true"
        />
        <button
          type="button"
          class="absolute top-1/2 z-1 grid size-13 -translate-y-1/2 cursor-pointer place-items-center rounded-full border-0 bg-[rgba(255,255,255,.14)] text-foreground hover:bg-[rgba(255,255,255,.24)] [&_svg]:size-6 [&_svg]:stroke-[1.6] [&_svg]:flex-none [&_svg]:fill-none [&_svg]:stroke-current [&_svg]:[stroke-linecap:round] [&_svg]:[stroke-linejoin:round] right-0"
          :class="FOCUS"
          :title="$t('gallery.next')"
          :aria-label="$t('gallery.next')"
          @click="step(1)"
        >
          <svg viewBox="0 0 24 24"><path d="M9 6l6 6-6 6" /></svg>
        </button>
      </div>

      <div class="flex justify-center gap-4">
        <button
          v-if="offers.lists"
          type="button"
          :class="[TOGGLE, hearted(asset.key) ? PRESSED : IDLE]"
          :aria-pressed="hearted(asset.key)"
          @click="needsEmailVerification && lists === null ? emit('requestEmail') : emit('favorite', asset.key)"
        >
          <svg viewBox="0 0 24 24"><path d="M12 20s-7-4.4-7-9.5A4.5 4.5 0 0112 8a4.5 4.5 0 017 2.5c0 5.1-7 9.5-7 9.5z" /></svg>
          {{ $t('gallery.favorite') }}
        </button>

        <button
          v-if="listButton === 'album'"
          type="button"
          :class="[TOGGLE, onAlbum ? PRESSED : IDLE]"
          :aria-pressed="onAlbum"
          :disabled="album!.locked"
          @click="toggleList(album!)"
        >
          <svg viewBox="0 0 24 24"><path d="M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01" /></svg>
          {{ onAlbum ? $t('gallery.inAlbum') : $t('gallery.toAlbum') }}
        </button>

        <div v-else-if="listButton === 'menu'" ref="listsRoot" class="relative flex min-w-0 flex-[0_1_200px]">
          <button
            type="button"
            :class="[TOGGLE, 'flex-1', onNamedList ? PRESSED : IDLE]"
            :aria-pressed="onNamedList"
            :aria-expanded="listsOpen"
            aria-haspopup="true"
            @click="listsOpen = !listsOpen"
          >
            <svg viewBox="0 0 24 24"><path d="M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01" /></svg>
            {{ $t('gallery.toList') }}
          </button>

          <div v-if="listsOpen" class="absolute bottom-full left-0 z-5 mb-2 w-[216px] rounded-md border border-line-hover bg-muted p-2">
            <label v-for="list in namedLists" :key="list.id" class="flex cursor-pointer items-center gap-2 rounded-[var(--r-sm)] px-2 py-2 text-small font-semibold text-foreground hover:bg-[rgba(255,255,255,.06)]">
              <Checkbox
                :model-value="list.keys.includes(asset.key)"
                :disabled="list.locked"
                @update:model-value="toggleList(list)"
              />
              {{ list.name }}
              <span class="ml-auto text-small tabular-nums text-muted-foreground">{{ list.keys.length }}</span>
            </label>
          </div>
        </div>

        <button
          v-if="privateOffered"
          type="button"
          :class="[TOGGLE, isPrivate(asset) ? PRESSED : IDLE]"
          :aria-pressed="isPrivate(asset)"
          @click="togglePrivate"
        >
          <svg viewBox="0 0 24 24"><path d="M4 4l16 16M10 6.2A9 9 0 0121 12a9 9 0 01-3 3.5M6.5 7.5A9 9 0 003 12c1.5 3.5 5 6 9 6 1.1 0 2.1-.2 3-.5" /></svg>
          {{ $t('gallery.privateAction') }}
        </button>
      </div>
      </div>

      <!-- At phone width this becomes a drawer under the picture: the
           actions stay in thumb reach without covering the photograph. -->
      <aside
        class="flex min-h-0 flex-col gap-4 py-4 max-[860px]:max-h-[38svh] max-[860px]:border-t max-[860px]:border-border max-[860px]:pt-4"
      >
        <div class="flex flex-wrap items-start gap-8">
          <a v-if="offers.downloads && offers.original" class="inline-flex cursor-pointer items-center gap-2 border-0 bg-none p-0 text-small font-semibold text-muted-foreground no-underline hover:text-foreground [&_svg]:size-4 [&_svg]:stroke-[1.5] [&_svg]:flex-none [&_svg]:fill-none [&_svg]:stroke-current [&_svg]:[stroke-linecap:round] [&_svg]:[stroke-linejoin:round]" :class="FOCUS" :href="`${base}/download/bild?key=${encodeURIComponent(asset.key)}`" download>
            <svg viewBox="0 0 24 24"><path d="M12 4v12M6 11l6 6 6-6M5 20h14" /></svg>
            {{ $t('gallery.download') }}
          </a>

          <button
            v-if="offers.hide"
            type="button"
            class="inline-flex cursor-pointer items-center gap-2 border-0 bg-none p-0 text-small font-semibold text-muted-foreground no-underline hover:text-foreground [&_svg]:size-4 [&_svg]:stroke-[1.5] [&_svg]:flex-none [&_svg]:fill-none [&_svg]:stroke-current [&_svg]:[stroke-linecap:round] [&_svg]:[stroke-linejoin:round]"
            :class="FOCUS"
            @click="hide"
          >
            <svg viewBox="0 0 24 24"><path d="M4 4l16 16M10 6.2A9 9 0 0121 12a9 9 0 01-3 3.5M6.5 7.5A9 9 0 003 12c1.5 3.5 5 6 9 6 1.1 0 2.1-.2 3-.5" /></svg>
            {{ unhiding ? $t('gallery.unhide') : $t('gallery.hide') }}
          </button>

          <button
            v-if="offers.share"
            type="button"
            class="inline-flex cursor-pointer items-center gap-2 border-0 bg-none p-0 text-small font-semibold text-muted-foreground no-underline hover:text-foreground [&_svg]:size-4 [&_svg]:stroke-[1.5] [&_svg]:flex-none [&_svg]:fill-none [&_svg]:stroke-current [&_svg]:[stroke-linecap:round] [&_svg]:[stroke-linejoin:round]"
            :class="FOCUS"
            @click="share"
          >
            <svg viewBox="0 0 24 24"><path d="M12 15V4M7 9l5-5 5 5M5 13v7h14v-7" /></svg>
            {{ shareNote ?? $t('gallery.share') }}
          </button>
        </div>

        <TransitionGroup
          v-if="offers.comments"
          tag="div"
          enter-active-class="transition-opacity duration-300 motion-reduce:transition-none"
          enter-from-class="opacity-0"
          class="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto"
        >
          <div v-for="(comment, index) in forAsset" :key="`${comment.createdAt}-${index}`">
            <!-- tokens.css .who decides the face here too — gallery.css only lays the row out. -->
            <div
              class="mb-1 flex flex-wrap items-baseline gap-2 pr-4 text-small  font-semibold  [&_b]:text-small [&_b]: [&_span]:text-small [&_span]: [&_span]:font-normal [&_span]:tabular-nums [&_span]:text-faint"
              :class="comment.own || comment.studio ? '[&_b]:font-semibold [&_b]:text-foreground' : '[&_b]:font-semibold [&_b]:text-muted-foreground!'"
            >
              <b>{{ comment.author }}</b>
              <em v-if="comment.studio" data-studio-badge class="rounded-[var(--r-sm)] border border-border px-2 text-small font-semibold not-italic text-foreground">{{ $t('gallery.studioBadge') }}</em>
              <span>{{ time(comment.createdAt) }}</span>
            </div>
            <p class="m-0 text-small  font-normal text-foreground">{{ comment.body }}</p>
          </div>
          <p v-if="!forAsset.length" key="empty" class="mt-2 text-small  font-normal text-muted-foreground">
            {{ $t('gallery.noComments') }}
          </p>
        </TransitionGroup>

        <div v-if="offers.comments && needsEmailVerification && lists === null" class="flex flex-col gap-2">
          <Button
            data-testid="request-email"
            class="min-h-11 w-full justify-center"
            type="button"
            variant="portal-ghost"
            @click="emit('requestEmail')"
          >
            {{ $t('gallery.emailConfirmAction') }}
          </Button>
        </div>
        <template v-else-if="offers.comments">
        <form class="flex flex-col gap-2" @submit.prevent="sendComment">
          <Input
            v-if="needsName"
            v-model="authorName"
            data-testid="comment-name"
            :readonly="sending"
            type="text"
            autocomplete="name"
            maxlength="120"
            :aria-label="$t('gallery.commentNameLabel')"
            :placeholder="$t('gallery.commentNamePlaceholder')"
          />
          <div class="relative">
            <Input
              v-model="draft"
              :readonly="sending"
              :aria-busy="sending"
              class="pr-12 transition-opacity"
              :class="sending && 'opacity-60'"
              type="text"
              :aria-label="$t('gallery.commentLabel')"
              :placeholder="$t('gallery.commentPlaceholder')"
            />
            <button
              type="submit"
              :class="FOCUS"
              class="absolute top-1/2 right-2 grid size-7 -translate-y-1/2 cursor-pointer place-items-center rounded-full border-0 bg-foreground text-background hover:bg-action disabled:cursor-default disabled:opacity-40 disabled:hover:bg-foreground [&_svg]:size-4 [&_svg]:fill-none [&_svg]:stroke-current [&_svg]:stroke-2 [&_svg]:[stroke-linecap:round] [&_svg]:[stroke-linejoin:round]"
              :aria-label="$t('gallery.send')"
              :disabled="sending || draft.trim() === '' || (needsName && authorName.trim() === '')"
            >
              <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 19V5M5 12l7-7 7 7" /></svg>
            </button>
          </div>
        </form>
        <p v-if="commentError" role="alert" class="text-small text-destructive">{{ commentError }}</p>
        <p v-else role="status" class="text-small text-muted-foreground">{{ sent ? $t('gallery.commentSent') : '' }}</p>
        </template>
      </aside>
    </div>

    <nav
      ref="strip"
      class="flex gap-2 overflow-x-auto px-8 py-4 [&_button]:relative [&_button]:size-16 [&_button]:flex-none [&_button]:cursor-pointer [&_button]:overflow-hidden [&_button]:rounded-[var(--r-sm)] [&_button]:border-0 [&_button]:bg-none [&_button]:p-0 [&_button]:opacity-45 [&_img]:block [&_img]:size-full [&_img]:object-cover"
    >
      <button
        v-for="(thumb, index) in assets"
        :key="thumb.key"
        type="button"
        :class="[FOCUS, index === at ? 'opacity-100! ring-2 ring-action' : isPrivate(thumb) && 'opacity-25!']"
        :aria-label="thumbLabel(thumb, index)"
        :aria-current="index === at ? 'true' : undefined"
        @click="open = index"
      >
        <img :src="`${thumb.src}?w=400&fmt=jpeg`" alt="" loading="lazy" />
        <svg v-if="hearted(thumb.key)" aria-hidden="true" viewBox="0 0 24 24" class="absolute right-1 bottom-1 size-4 fill-current stroke-none text-action"><path d="M12 20s-7-4.4-7-9.5A4.5 4.5 0 0112 8a4.5 4.5 0 017 2.5c0 5.1-7 9.5-7 9.5z" /></svg>
        <svg v-if="isPrivate(thumb)" aria-hidden="true" viewBox="0 0 24 24" class="absolute top-1 left-1 size-4 fill-none stroke-foreground stroke-2"><path d="M4 4l16 16M10 6.2A9 9 0 0121 12a9 9 0 01-3 3.5M6.5 7.5A9 9 0 003 12c1.5 3.5 5 6 9 6 1.1 0 2.1-.2 3-.5" /></svg>
      </button>
    </nav>
  </div>
  </Transition>
</template>
