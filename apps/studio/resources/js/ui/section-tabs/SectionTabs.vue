<script setup lang="ts">
import type { HTMLAttributes } from 'vue'
import { Link } from '@inertiajs/vue3'
import { useResizeObserver, useScroll } from '@vueuse/core'
import { computed, nextTick, onMounted, useTemplateRef } from 'vue'
import { cn } from '@/lib/utils'

export interface SectionTab {
  key: string
  label: string
  href?: string
  count?: number | null
  disabled?: boolean
  controls?: string
}

const props = defineProps<{
  tabs: SectionTab[]
  modelValue?: string
  active?: string
  ariaLabel?: string
  class?: HTMLAttributes['class']
}>()

const emit = defineEmits<{
  'update:modelValue': [value: string]
}>()

const currentKey = computed(() => props.active ?? props.modelValue)
const isNav = computed(() => props.tabs.some((tab) => tab.href !== undefined))

const track = useTemplateRef<HTMLElement>('track')
const { arrivedState: edge, measure } = useScroll(track)
useResizeObserver(track, () => measure())

const maskImage = computed(() => {
  if (edge.left && edge.right) return undefined
  const fade = (arrived: boolean) => (arrived ? '#000' : 'transparent')
  return `linear-gradient(to right, ${fade(edge.left)}, #000 24px, #000 calc(100% - 24px), ${fade(edge.right)})`
})

onMounted(() => {
  const scrollActive = () => {
    const el = track.value?.querySelector('[aria-current="page"], [aria-selected="true"]')
    if (el && typeof el.scrollIntoView === 'function') {
      el.scrollIntoView({ inline: 'center', block: 'nearest', behavior: 'instant' })
    }
  }
  if (typeof document !== 'undefined' && document.fonts?.ready) {
    document.fonts.ready.then(scrollActive)
  }
})

function select(key: string) {
  emit('update:modelValue', key)
}

function onKeydown(event: KeyboardEvent, index: number) {
  const enabledIndices = props.tabs
    .map((tab, i) => (tab.disabled ? -1 : i))
    .filter((i) => i >= 0)
  if (!enabledIndices.length) return

  const pos = enabledIndices.indexOf(index)
  let nextIdx: number | null = null

  if (event.key === 'ArrowRight') {
    nextIdx = enabledIndices[(pos + 1) % enabledIndices.length]
  } else if (event.key === 'ArrowLeft') {
    nextIdx = enabledIndices[(pos - 1 + enabledIndices.length) % enabledIndices.length]
  } else if (event.key === 'Home') {
    nextIdx = enabledIndices[0]
  } else if (event.key === 'End') {
    nextIdx = enabledIndices[enabledIndices.length - 1]
  }

  if (nextIdx === null) return
  event.preventDefault()

  const target = props.tabs[nextIdx]
  if (!target) return
  select(target.key)
  nextTick(() => {
    const buttons = track.value?.querySelectorAll<HTMLButtonElement>('[role="tab"]')
    buttons?.[nextIdx]?.focus()
  })
}

function tabClass(isActive: boolean) {
  return [
    'relative inline-flex min-h-10 max-[640px]:min-h-11 shrink-0 cursor-pointer items-center gap-2 border-0 bg-transparent px-0 text-body whitespace-nowrap no-underline transition-colors duration-[120ms] ease-out disabled:cursor-default disabled:opacity-50',
    isActive
      ? 'font-semibold text-foreground after:absolute after:inset-x-0 after:bottom-0 after:h-[2px] after:bg-ring'
      : 'font-normal text-muted-foreground hover:text-foreground',
  ]
}
</script>

<template>
  <nav
    v-if="isNav"
    ref="track"
    data-slot="section-tabs"
    :aria-label="ariaLabel"
    :style="maskImage ? { maskImage } : undefined"
    :class="cn('relative flex max-w-full items-center gap-6 overflow-x-auto border-b border-border [scrollbar-width:none] [&::-webkit-scrollbar]:hidden', props.class)"
  >
    <Link
      v-for="tab in tabs"
      :key="tab.key"
      :href="tab.href!"
      :aria-current="tab.key === currentKey ? 'page' : undefined"
      :class="tabClass(tab.key === currentKey)"
    >
      <span>{{ tab.label }}</span>
      <span v-if="tab.count" class="text-small tabular-nums text-muted-foreground">{{ tab.count }}</span>
    </Link>
  </nav>

  <div
    v-else
    ref="track"
    data-slot="section-tabs"
    role="tablist"
    :aria-label="ariaLabel"
    :style="maskImage ? { maskImage } : undefined"
    :class="cn('relative flex max-w-full items-center gap-6 overflow-x-auto border-b border-border [scrollbar-width:none] [&::-webkit-scrollbar]:hidden', props.class)"
  >
    <button
      v-for="(tab, index) in tabs"
      :key="tab.key"
      type="button"
      role="tab"
      :aria-selected="tab.key === currentKey"
      :aria-controls="tab.controls"
      :tabindex="tab.key === currentKey ? 0 : -1"
      :disabled="tab.disabled"
      :class="tabClass(tab.key === currentKey)"
      @click="select(tab.key)"
      @keydown="onKeydown($event, index)"
    >
      <span>{{ tab.label }}</span>
      <span v-if="tab.count" class="text-small tabular-nums text-muted-foreground">{{ tab.count }}</span>
    </button>
  </div>
</template>
