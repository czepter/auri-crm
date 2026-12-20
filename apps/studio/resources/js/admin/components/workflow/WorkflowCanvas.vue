<script setup lang="ts">
import { computed, onMounted, ref, useTemplateRef } from 'vue'
import { useEventListener, useMutationObserver, useResizeObserver } from '@vueuse/core'
import { Maximize, Minus, Plus } from 'lucide-vue-next'
import { centerOn, fitView, initialView, revealShift, stepZoom, ZOOM_MAX, ZOOM_MIN, zoomAt, type Box, type Size, type View } from '@/lib/workflow/viewport'
import { Button } from '@/ui/button'

const props = defineProps<{ panelOpen: boolean }>()
const emit = defineEmits<{ background: [] }>()

// Panel width 560 plus its 24 px inset and 16 px of air beside the card.
const PANEL_SPACE = 600
const PAN_STEP = 48
const MAP: Size = { w: 160, h: 100 }
const FREE = 'button, a, input, textarea, select, [data-node-id], [data-canvas-overlay], [role="menu"]'

const viewport = useTemplateRef<HTMLElement>('viewport')
const stage = useTemplateRef<HTMLElement>('stage')
const view = ref<View>({ x: 0, y: 0, z: 1 })
const size = ref<Size>({ w: 0, h: 0 })
const content = ref<Size>({ w: 1, h: 1 })
const cards = ref<Box[]>([])
const gliding = ref(false)
const panning = ref(false)
const percent = computed(() => Math.round(view.value.z * 100))

function offsetIn(el: HTMLElement, root: HTMLElement): Box {
  let left = 0
  let top = 0
  for (let at: HTMLElement | null = el; at && at !== root; at = at.offsetParent as HTMLElement | null) {
    left += at.offsetLeft
    top += at.offsetTop
  }
  return { left, top, right: left + el.offsetWidth, bottom: top + el.offsetHeight }
}

function measure() {
  const el = stage.value
  if (!el) return
  content.value = { w: el.offsetWidth || 1, h: el.offsetHeight || 1 }
  cards.value = [...el.querySelectorAll<HTMLElement>('[data-node-id]')].map((card) => offsetIn(card, el))
}

useResizeObserver(viewport, ([entry]) => (size.value = { w: entry!.contentRect.width, h: entry!.contentRect.height }))
useResizeObserver(stage, measure)
useMutationObserver(stage, measure, { childList: true, subtree: true })

onMounted(() => {
  const el = viewport.value!
  size.value = { w: el.clientWidth, h: el.clientHeight }
  measure()
  view.value = initialView(content.value, size.value)
})

const set = (next: View) => {
  gliding.value = false
  view.value = next
}
function glide(next: View) {
  if (next.x === view.value.x && next.y === view.value.y && next.z === view.value.z) return
  gliding.value = true
  view.value = next
}

const zoomBy = (direction: 1 | -1) => glide(zoomAt(view.value, stepZoom(view.value.z, direction), size.value.w / 2, size.value.h / 2))
const fit = () => glide(fitView(content.value, size.value))

function revealElement(el: Element) {
  const v = viewport.value!.getBoundingClientRect()
  const r = el.getBoundingClientRect()
  const rect = { left: r.left - v.left, top: r.top - v.top, right: r.right - v.left, bottom: r.bottom - v.top }
  const { dx, dy } = revealShift(rect, { left: 0, top: 0, right: size.value.w - (props.panelOpen ? PANEL_SPACE : 0), bottom: size.value.h })
  if (dx || dy) glide({ ...view.value, x: view.value.x + dx, y: view.value.y + dy })
}

function reveal(id: string) {
  const card = stage.value?.querySelector(`[data-node-id="${CSS.escape(id)}"]`)
  if (card) revealElement(card)
}

function onFocusIn(event: FocusEvent) {
  const card = (event.target as Element).closest('[data-node-id]')
  if (card) revealElement(card)
}

let drag: { id: number; x: number; y: number; moved: boolean } | null = null

function onPointerDown(event: PointerEvent) {
  if (event.button !== 0 || (event.target as Element).closest(FREE)) return
  drag = { id: event.pointerId, x: event.clientX, y: event.clientY, moved: false }
  viewport.value!.setPointerCapture(event.pointerId)
}

function onPointerMove(event: PointerEvent) {
  if (!drag || event.pointerId !== drag.id) return
  const dx = event.clientX - drag.x
  const dy = event.clientY - drag.y
  if (!drag.moved && Math.hypot(dx, dy) < 4) return
  drag = { ...drag, x: event.clientX, y: event.clientY, moved: true }
  panning.value = true
  set({ ...view.value, x: view.value.x + dx, y: view.value.y + dy })
}

function onPointerUp(event: PointerEvent) {
  if (!drag || event.pointerId !== drag.id) return
  if (!drag.moved) emit('background')
  drag = null
  panning.value = false
}

function onDoubleClick(event: MouseEvent) {
  if (!(event.target as Element).closest(FREE)) fit()
}

function onWheel(event: WheelEvent) {
  if ((event.target as Element).closest('[data-canvas-overlay]')) return
  event.preventDefault()
  const unit = event.deltaMode === 1 ? 16 : 1
  if (event.ctrlKey || event.metaKey) {
    const r = viewport.value!.getBoundingClientRect()
    const delta = Math.max(-50, Math.min(50, event.deltaY * unit))
    set(zoomAt(view.value, view.value.z * Math.exp(-delta * 0.005), event.clientX - r.left, event.clientY - r.top))
  } else set({ ...view.value, x: view.value.x - event.deltaX * unit, y: view.value.y - event.deltaY * unit })
}

useEventListener(window, 'keydown', (event: KeyboardEvent) => {
  if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey) return
  if (event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable="true"], [role="menu"], [role="dialog"], [role="alertdialog"], [role="listbox"], aside')) return
  const pan = { ArrowLeft: [PAN_STEP, 0], ArrowRight: [-PAN_STEP, 0], ArrowUp: [0, PAN_STEP], ArrowDown: [0, -PAN_STEP] }[event.key]
  if (pan) set({ ...view.value, x: view.value.x + pan[0]!, y: view.value.y + pan[1]! })
  else if (event.key === '+' || event.key === '=') zoomBy(1)
  else if (event.key === '-') zoomBy(-1)
  else if (event.key === '0') glide(zoomAt(view.value, 1, size.value.w / 2, size.value.h / 2))
  else return
  event.preventDefault()
})

const mapScale = computed(() => Math.min(MAP.w / content.value.w, MAP.h / content.value.h))
const frame = computed(() => ({ x: -view.value.x / view.value.z, y: -view.value.y / view.value.z, w: size.value.w / view.value.z, h: size.value.h / view.value.z }))
let mapDrag: number | null = null

function mapTo(event: PointerEvent, move: (next: View) => void) {
  const r = (event.currentTarget as Element).getBoundingClientRect()
  const s = mapScale.value
  const cx = (event.clientX - r.left - (MAP.w - content.value.w * s) / 2) / s
  const cy = (event.clientY - r.top - (MAP.h - content.value.h * s) / 2) / s
  move(centerOn(view.value, cx, cy, size.value))
}

function onMapDown(event: PointerEvent) {
  mapDrag = event.pointerId
  ;(event.currentTarget as Element).setPointerCapture(event.pointerId)
  mapTo(event, glide)
}
const onMapMove = (event: PointerEvent) => mapDrag === event.pointerId && mapTo(event, set)
const onMapUp = () => (mapDrag = null)

defineExpose({ reveal })
</script>

<template>
  <main
    ref="viewport"
    class="relative min-w-0 flex-1 touch-none overflow-clip bg-sunk bg-[radial-gradient(var(--line-hover)_1px,transparent_1px)]"
    :class="panning ? 'cursor-grabbing' : 'cursor-grab'"
    :style="{ backgroundSize: `${16 * view.z}px ${16 * view.z}px`, backgroundPosition: `${view.x}px ${view.y}px` }"
    @pointerdown="onPointerDown"
    @pointermove="onPointerMove"
    @pointerup="onPointerUp"
    @pointercancel="onPointerUp"
    @dblclick="onDoubleClick"
    @wheel="onWheel"
    @focusin="onFocusIn"
  >
    <div
      ref="stage"
      data-canvas-stage
      class="absolute left-0 top-0 w-max origin-top-left select-none px-4 py-8"
      :class="gliding ? 'motion-safe:transition-transform motion-safe:duration-200' : ''"
      :style="{ transform: `translate(${view.x}px, ${view.y}px) scale(${view.z})` }"
      @transitionend.self="gliding = false"
    >
      <slot />
    </div>

    <div v-if="panelOpen" data-canvas-overlay class="pointer-events-none absolute bottom-6 right-6 top-6 flex w-[560px] cursor-auto flex-col *:pointer-events-auto *:min-h-0 *:rounded-[var(--r)] *:border *:border-rule *:bg-background">
      <slot name="panel" />
    </div>

    <div data-canvas-overlay data-canvas-toolbar class="absolute bottom-6 left-6 inline-flex cursor-auto items-center gap-1 rounded-[var(--r)] border border-rule bg-background p-1">
      <slot name="tools" />
      <span class="h-4 w-px bg-line-hover" aria-hidden="true" />
      <Button variant="ghost" size="icon" type="button" :disabled="view.z <= ZOOM_MIN" :aria-label="$t('workflowEditor.zoomOut')" @click="zoomBy(-1)"><Minus /></Button>
      <span class="w-12 text-center text-small tabular-nums" aria-live="polite">{{ percent }} %</span>
      <Button variant="ghost" size="icon" type="button" :disabled="view.z >= ZOOM_MAX" :aria-label="$t('workflowEditor.zoomIn')" @click="zoomBy(1)"><Plus /></Button>
      <Button variant="ghost" size="icon" type="button" :aria-label="$t('workflowEditor.fit')" :title="$t('workflowEditor.fit')" @click="fit"><Maximize /></Button>
    </div>

    <svg
      data-canvas-overlay
      class="absolute bottom-6 cursor-pointer rounded-[var(--r)] border border-rule bg-background"
      :class="panelOpen ? 'right-[608px]' : 'right-6'"
      :width="MAP.w"
      :height="MAP.h"
      :viewBox="`0 0 ${content.w} ${content.h}`"
      aria-hidden="true"
      @pointerdown="onMapDown"
      @pointermove="onMapMove"
      @pointerup="onMapUp"
      @pointercancel="onMapUp"
    >
      <rect v-for="(card, i) in cards" :key="i" :x="card.left" :y="card.top" :width="card.right - card.left" :height="card.bottom - card.top" rx="8" class="fill-line-hover" />
      <rect :x="frame.x" :y="frame.y" :width="frame.w" :height="frame.h" fill="none" vector-effect="non-scaling-stroke" stroke-width="2" class="stroke-action" />
    </svg>
  </main>
</template>
