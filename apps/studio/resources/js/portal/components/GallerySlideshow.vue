<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { srcSet, STAGE_WIDTHS } from '@/portal/lib/images'
import { CONTROLS_MS, SLIDE_MS, slideshowIntent, stepIndex, swipeIntent } from '@/portal/lib/lightbox'

type Asset = { key: string; width: number | null; height: number | null; src: string }

const props = defineProps<{
  title: string | null
  assets: Asset[]
  label: string
  favorites: boolean
  hearted: (key: string) => boolean
  paused?: boolean
}>()

const emit = defineEmits<{ end: [index: number]; favorite: [key: string] }>()

const index = defineModel<number>('index', { required: true })
const { t } = useI18n()

const TICK_MS = 100
const FOCUS = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-solid focus-visible:outline-ring'
const ROUND = 'grid cursor-pointer place-items-center rounded-full border-0 [&_svg]:flex-none [&_svg]:stroke-current [&_svg]:[stroke-linecap:round] [&_svg]:[stroke-linejoin:round]'
const PILL = 'inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-full border bg-transparent px-4 py-2 text-small font-semibold [&_svg]:size-4 [&_svg]:flex-none [&_svg]:stroke-current [&_svg]:[stroke-linecap:round] [&_svg]:[stroke-linejoin:round]'

const root = ref<HTMLElement | null>(null)
const playing = ref(true)
const elapsed = ref(0)
const controls = ref(true)

const current = computed(() => props.assets[index.value] ?? null)
const percent = computed(() => Math.round((elapsed.value / SLIDE_MS) * 100))
const position = computed(() => {
  const params = { title: props.title, at: index.value + 1, of: props.assets.length }

  return props.title ? t('gallery.slideshowPosition', params) : t('gallery.position', params)
})

function go(by: number) {
  index.value = stepIndex(index.value, by, props.assets.length)
  elapsed.value = 0
}

function tick() {
  if (!playing.value || props.paused) return

  elapsed.value += TICK_MS

  if (elapsed.value >= SLIDE_MS) go(1)
}

let hideTimer: ReturnType<typeof setTimeout> | undefined

function reveal() {
  controls.value = true
  clearTimeout(hideTimer)
  hideTimer = setTimeout(() => (controls.value = false), CONTROLS_MS)
}

// A tap on hidden controls only wakes them; the click that follows must not land on one.
let swallow = false
let swipeFrom: { x: number; y: number } | null = null

function down(event: PointerEvent) {
  swallow = !controls.value
  swipeFrom = event.pointerType === 'touch' ? { x: event.clientX, y: event.clientY } : null
  reveal()
}

function up(event: PointerEvent) {
  if (!swipeFrom) return

  const intent = swipeIntent(event.clientX - swipeFrom.x, event.clientY - swipeFrom.y)
  swipeFrom = null

  if (intent) go(intent === 'next' ? 1 : -1)
}

function swallowClick(event: Event) {
  if (!swallow) return

  swallow = false
  event.stopPropagation()
  event.preventDefault()
}

function end() {
  emit('end', index.value)
}

function favorite() {
  if (props.favorites && current.value) emit('favorite', current.value.key)
}

function trapFocus(event: KeyboardEvent) {
  const items = [...(root.value?.querySelectorAll<HTMLElement>('button') ?? [])]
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

function onKey(event: KeyboardEvent) {
  if (props.paused) return

  const target = event.target as HTMLElement | null

  if (target && (target.matches?.('input, textarea, select') || target.isContentEditable)) return

  reveal()

  if (event.key === 'Tab') return trapFocus(event)
  if (event.ctrlKey || event.metaKey || event.altKey) return

  const intent = slideshowIntent(event.key)

  // On a focused button Space is that button's own click.
  if (!intent || (intent === 'toggle' && (event.target as Element | null)?.closest?.('button'))) return

  event.preventDefault()

  if (intent === 'end') end()
  if (intent === 'prev') go(-1)
  if (intent === 'next') go(1)
  if (intent === 'toggle') playing.value = !playing.value
  if (intent === 'favorite') favorite()
}

function preload(at: number) {
  const next = props.assets[stepIndex(at, 1, props.assets.length)]

  if (!next) return

  const image = new Image()
  image.sizes = '100vw'
  image.srcset = srcSet(next.src, 'jpeg', STAGE_WIDTHS)
  image.src = `${next.src}?w=1600&fmt=jpeg`
}

watch(index, preload, { immediate: true })
watch(() => props.paused, (paused) => {
  if (paused && document.fullscreenElement === root.value) {
    document.exitFullscreen?.()?.catch(() => {})
  }
})

let entered = false

// The browser takes Escape for itself while fullscreen; leaving that way ends the show.
function onFullscreen() {
  if (document.fullscreenElement === root.value) entered = true
  else if (entered) end()
}

let interval: ReturnType<typeof setInterval> | undefined

onMounted(() => {
  root.value?.focus()
  interval = setInterval(tick, TICK_MS)
  reveal()
  window.addEventListener('keydown', onKey)
  document.addEventListener('fullscreenchange', onFullscreen)
  root.value?.requestFullscreen?.()?.catch(() => {})
})

onUnmounted(() => {
  clearInterval(interval)
  clearTimeout(hideTimer)
  window.removeEventListener('keydown', onKey)
  document.removeEventListener('fullscreenchange', onFullscreen)
  entered = false

  if (document.fullscreenElement) document.exitFullscreen?.()?.catch(() => {})
})
</script>

<template>
  <div
    ref="root"
    data-tokens
    role="dialog"
    aria-modal="true"
    :aria-label="$t('gallery.slideshow')"
    tabindex="-1"
    class="fixed inset-0 z-50 overflow-hidden bg-black text-white outline-none"
    :class="!controls && 'cursor-none'"
    @pointermove="reveal"
    @pointerdown.capture="down"
    @pointerup="up"
    @pointercancel="swipeFrom = null"
    @click.capture="swallowClick"
  >
    <TransitionGroup
      tag="div"
      class="absolute inset-0"
      enter-active-class="transition-opacity duration-[600ms] motion-reduce:transition-none"
      leave-active-class="transition-opacity duration-[600ms] motion-reduce:transition-none"
      enter-from-class="opacity-0"
      leave-to-class="opacity-0"
    >
      <img
        v-for="slide in current ? [current] : []"
        :key="slide.key"
        :src="`${slide.src}?w=1600&fmt=jpeg`"
        :srcset="srcSet(slide.src, 'jpeg', STAGE_WIDTHS)"
        sizes="100vw"
        alt=""
        class="absolute inset-0 block size-full object-contain"
      />
    </TransitionGroup>

    <div
      class="absolute inset-x-0 top-0 z-1 flex items-start justify-between gap-4 bg-[linear-gradient(rgba(0,0,0,.7),transparent)] px-8 py-4 transition-opacity duration-300 motion-reduce:transition-none"
      :class="controls ? 'opacity-100' : 'pointer-events-none opacity-0'"
    >
      <span aria-live="polite" aria-atomic="true" class="text-small font-normal tabular-nums">{{ position }}</span>
      <button type="button" :class="[PILL, 'border-white/40 text-white hover:border-white', FOCUS]" @click="end">
        <svg viewBox="0 0 24 24" class="fill-none stroke-2"><path d="M6 6l12 12M18 6L6 18" /></svg>
        {{ $t('gallery.endSlideshow') }}
      </button>
    </div>

    <div
      class="absolute inset-x-0 bottom-0 z-1 bg-[linear-gradient(transparent,rgba(0,0,0,.7))] transition-opacity duration-300 motion-reduce:transition-none"
      :class="controls ? 'opacity-100' : 'pointer-events-none opacity-0'"
    >
      <div
        role="progressbar"
        :aria-label="$t('gallery.slideProgress')"
        aria-valuemin="0"
        aria-valuemax="100"
        :aria-valuenow="percent"
        class="h-1 bg-white/20"
      >
        <div class="h-full bg-white" :style="{ width: `${percent}%` }" />
      </div>

      <div class="grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-4 px-8 py-4">
        <span class="text-small font-normal text-white/70">{{ $t('gallery.slideInterval', { label }) }}</span>

        <div class="flex items-center gap-4">
          <button
            type="button"
            :class="[ROUND, 'size-13 bg-white/15 text-white hover:bg-white/25 [&_svg]:size-6 [&_svg]:fill-none [&_svg]:stroke-[1.6]', FOCUS]"
            :aria-label="$t('gallery.previous')"
            @click="go(-1)"
          >
            <svg viewBox="0 0 24 24"><path d="M15 6l-6 6 6 6" /></svg>
          </button>
          <button
            type="button"
            :class="[ROUND, 'size-18 bg-white text-black hover:bg-white/85 [&_svg]:size-8 [&_svg]:fill-current [&_svg]:stroke-none', FOCUS]"
            :aria-label="playing ? $t('gallery.pause') : $t('gallery.play')"
            @click="playing = !playing"
          >
            <svg v-if="playing" viewBox="0 0 24 24"><path d="M7 5h3.5v14H7zM13.5 5H17v14h-3.5z" /></svg>
            <svg v-else viewBox="0 0 24 24"><path d="M8 5v14l11-7z" /></svg>
          </button>
          <button
            type="button"
            :class="[ROUND, 'size-13 bg-white/15 text-white hover:bg-white/25 [&_svg]:size-6 [&_svg]:fill-none [&_svg]:stroke-[1.6]', FOCUS]"
            :aria-label="$t('gallery.next')"
            @click="go(1)"
          >
            <svg viewBox="0 0 24 24"><path d="M9 6l6 6-6 6" /></svg>
          </button>
        </div>

        <button
          v-if="favorites && current"
          type="button"
          :class="[PILL, 'justify-self-end', hearted(current.key) ? 'border-action text-action [&_svg]:fill-current' : 'border-white/40 text-white hover:border-white [&_svg]:fill-none', FOCUS]"
          :aria-pressed="hearted(current.key)"
          @click="favorite"
        >
          <svg viewBox="0 0 24 24" class="stroke-[1.5]"><path d="M12 20s-7-4.4-7-9.5A4.5 4.5 0 0112 8a4.5 4.5 0 017 2.5c0 5.1-7 9.5-7 9.5z" /></svg>
          {{ $t('gallery.favorite') }}
        </button>
      </div>
    </div>
  </div>
</template>
