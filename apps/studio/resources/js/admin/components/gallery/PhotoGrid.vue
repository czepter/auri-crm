<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useMediaQuery, useResizeObserver } from '@vueuse/core'
import { Check, Heart } from 'lucide-vue-next'
import { Button } from '@/ui/button'
import { photoRows, visibleRows } from '@/admin/lib/photoRows'

export interface Photo {
  id: string
  filename: string
  src: string
  width: number | null
  height: number | null
  favorites: number
  isCover: boolean
  private?: boolean
}

const props = defineProps<{
  assets: Photo[]
  setName: string
  size: string
  selected: Set<string>
  maxRows?: number
}>()

const emit = defineEmits<{
  open: [photo: Photo, event: MouseEvent]
  toggle: [photo: Photo, event: MouseEvent]
  limit: [count: number]
  showAll: []
}>()

const HEIGHTS: Record<string, number> = { small: 130, medium: 200, large: 310 }
const OVERSCAN = 600

const narrow = useMediaQuery('(max-width: 640px)')
const root = ref<HTMLElement | null>(null)
// Three refs: a scroll must not touch the width the rows are computed from.
const width = ref(0)
const viewTop = ref(0)
const viewHeight = ref(0)
const gap = computed(() => (narrow.value ? 4 : 8))
const target = computed(() => (narrow.value ? 136 : (HEIGHTS[props.size] ?? HEIGHTS.medium)))

const allRows = computed(() => photoRows(props.assets, width.value, target.value, gap.value))
const rows = computed(() => (props.maxRows ? allRows.value.slice(0, props.maxRows) : allRows.value))
const limited = computed(() => rows.value.length < allRows.value.length)
const height = computed(() => {
  const end = rows.value.at(-1)

  return end ? end.top + end.height : 0
})
// Two numbers rather than a slice: while they stay the same, a scroll renders nothing.
const first = computed(() => visibleRows(rows.value, viewTop.value, viewHeight.value, OVERSCAN)[0])
const last = computed(() => visibleRows(rows.value, viewTop.value, viewHeight.value, OVERSCAN)[1])
const visible = computed(() => rows.value.slice(first.value, last.value))

watch(
  () => (limited.value ? rows.value.at(-1)!.end : props.assets.length),
  (count) => emit('limit', count),
  { immediate: true },
)

let frame = 0

function measure() {
  frame = 0
  if (root.value === null) return

  const rect = root.value.getBoundingClientRect()
  width.value = rect.width
  viewTop.value = -rect.top
  viewHeight.value = window.innerHeight
}

function schedule() {
  frame ||= requestAnimationFrame(measure)
}

// The pane grows when an earlier section does, which moves this grid without any scroll.
useResizeObserver(() => [root.value, root.value?.closest<HTMLElement>('[data-photo-pane]')], schedule)

onMounted(() => {
  measure()
  window.addEventListener('scroll', schedule, { capture: true, passive: true })
  window.addEventListener('resize', schedule)
})

onUnmounted(() => {
  cancelAnimationFrame(frame)
  window.removeEventListener('scroll', schedule, { capture: true })
  window.removeEventListener('resize', schedule)
})
</script>

<template>
  <div>
    <div ref="root" class="relative" :style="{ height: `${height}px` }">
      <ul
        v-for="row in visible"
        :key="row.start"
        class="absolute inset-x-0 m-0 flex list-none p-0"
        :style="{ top: `${row.top}px`, height: `${row.height}px`, gap: `${gap}px` }"
      >
        <li
          v-for="(photo, i) in assets.slice(row.start, row.end)"
          :key="photo.id"
          class="group relative shrink-0 rounded-[4px] bg-sunk-2"
          :class="selected.has(photo.id) && 'ring-[3px] ring-ring ring-offset-[3px] ring-offset-background max-[640px]:ring-2 max-[640px]:ring-offset-1'"
          :style="{ width: `${row.widths[i]}px` }"
        >
          <img
            class="block size-full rounded-[4px] object-cover"
            :src="`${photo.src}?w=400&fmt=jpeg`"
            :srcset="`${photo.src}?w=400&fmt=jpeg 400w, ${photo.src}?w=800&fmt=jpeg 800w`"
            :sizes="`${row.widths[i]}px`"
            alt=""
            loading="lazy"
            decoding="async"
            draggable="false"
          />
          <button
            type="button"
            data-tile-open
            class="absolute inset-0 size-full cursor-pointer rounded-[4px] border-0 bg-transparent p-0 focus-visible:outline-2 focus-visible:-outline-offset-6 focus-visible:border-4 focus-visible:border-ring focus-visible:outline-white"
            :aria-label="$t(selected.size > 0 ? 'galleryRecord.selectImage' : 'galleryRecord.openImage', { set: setName, n: row.start + i + 1 })"
            @click="emit('open', photo, $event)"
          />
          <button
            type="button"
            role="checkbox"
            :data-check="photo.id"
            :aria-checked="selected.has(photo.id)"
            :aria-label="$t('galleryRecord.selectImage', { set: setName, n: row.start + i + 1 })"
            class="absolute top-1 left-1 grid size-8 cursor-pointer place-items-center border-0 bg-transparent p-0 group-focus-within:opacity-100 group-hover:opacity-100 focus-visible:outline-2 focus-visible:outline-white [@media(hover:none)]:opacity-100 max-[640px]:top-0 max-[640px]:left-0 max-[640px]:size-11"
            :class="selected.size > 0 ? 'opacity-100' : 'opacity-0'"
            @click="emit('toggle', photo, $event)"
          >
            <span class="grid size-6 place-items-center rounded-full border-2 border-white text-white" :class="selected.has(photo.id) ? 'bg-ring' : 'bg-black/60'">
              <Check v-if="selected.has(photo.id)" aria-hidden="true" class="size-4" />
            </span>
          </button>
          <span v-if="photo.private" class="pointer-events-none absolute top-2 right-2 grid size-8 place-items-center rounded-full bg-black/70 text-white">
            <svg aria-hidden="true" viewBox="0 0 24 24" class="size-4 fill-none stroke-current stroke-[1.5]"><path d="M7 11V8a5 5 0 0110 0v3M5 11h14v9H5z" /></svg>
            <span class="sr-only">{{ $t('galleryRecord.private') }}</span>
          </span>
          <span v-if="photo.isCover" class="pointer-events-none absolute bottom-2 left-2 flex h-6 items-center rounded-full bg-black/70 px-2 text-small font-semibold text-white">
            {{ $t('galleryRecord.cover') }}
          </span>
          <span
            v-if="photo.favorites > 0"
            role="img"
            :aria-label="$t('galleryRecord.favoriteOf', { count: photo.favorites })"
            class="pointer-events-none absolute right-2 bottom-2 flex h-6 items-center gap-1 rounded-full bg-black/70 px-2 text-small font-semibold text-white"
          >
            <Heart aria-hidden="true" class="size-3 fill-current" />{{ photo.favorites }}
          </span>
        </li>
      </ul>
    </div>

    <div v-if="limited" class="mt-4 flex items-center gap-4 before:h-px before:flex-1 before:bg-border after:h-px after:flex-1 after:bg-border">
      <Button variant="outline" type="button" class="text-body max-[640px]:h-11" @click="emit('showAll')">
        {{ $t('galleryRecord.showAll', { count: assets.length }) }}
      </Button>
    </div>
  </div>
</template>
