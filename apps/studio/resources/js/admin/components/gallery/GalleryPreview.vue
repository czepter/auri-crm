<script setup lang="ts">
import { computed, ref } from 'vue'
import { columnsOf, COLOURS, complete, FONTS } from '@/admin/lib/galleryDesign'

const props = withDefaults(defineProps<{
  design: Record<string, string>
  offers: { downloads: boolean; lists: boolean; comments: boolean }
  title: string
  url: string
  assetCount?: number
  canShare?: boolean
  photos?: { cover: string; focal: { x: number; y: number } | null; rest: string[] } | null
  initialDevice?: 'phone' | 'desktop'
}>(), {
  assetCount: 0,
  canShare: false,
  initialDevice: 'phone',
})

const device = ref<'phone' | 'desktop'>(props.initialDevice)
const phone = computed(() => device.value === 'phone')

const look = computed(() => complete(props.design))
const scheme = computed(() => COLOURS[look.value.colour] ?? COLOURS.hell)
const font = computed(() => FONTS[look.value.type] ?? FONTS.sans)

const RATIOS = [1.5, 0.75, 1.33, 1.5, 0.67, 1.78, 1, 1.5, 0.8, 1.33, 1.5, 1.2]
const ROW_HEIGHT = { klein: 44, mittel: 64, gross: 96 } as Record<string, number>
const GAP = { eng: 4, weit: 12 } as Record<string, number>

const columns = computed(() => columnsOf(look.value.size, phone.value))
const gap = computed(() => GAP[look.value.spacing] ?? 4)
const rows = computed(() => look.value.flow === 'zeilen')

const tiles = computed(() =>
  RATIOS.slice(0, phone.value ? 9 : 12).map((ratio, index) => ({
    ratio,
    src: props.photos?.rest.length ? props.photos.rest[index % props.photos.rest.length] : null,
    fill: `color-mix(in oklab, ${scheme.value.line} ${[100, 78, 124][index % 3]}%, ${scheme.value.bg})`,
    marked: props.offers.lists && index === 1,
  })),
)

const titleStyle = computed(() => ({ fontFamily: font.value.family, fontWeight: font.value.weight }))
const coverOverlayStyle = computed(() => ({
  background: `linear-gradient(0deg, ${scheme.value.bg} 0%, transparent 18%), linear-gradient(rgba(12,10,9,.42), rgba(12,10,9,.42))`,
}))

const deviceBtnClass = (active: boolean) => [
  'inline-flex min-h-8 cursor-pointer items-center rounded-lg border px-3 py-1 text-small transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring max-[640px]:min-h-11',
  active
    ? 'border-foreground bg-paper font-semibold text-foreground'
    : 'border-border bg-transparent font-normal text-ink-2 hover:bg-sunk hover:text-foreground',
]
</script>

<template>
  <div class="flex flex-col gap-4">
    <div class="flex items-center justify-between gap-2">
      <div class="flex items-center gap-2">
        <button
          type="button"
          data-device="phone"
          :aria-pressed="phone"
          :class="deviceBtnClass(phone)"
          @click="device = 'phone'"
        >
          {{ $t('galleryDesign.phone') }}
        </button>
        <button
          type="button"
          data-device="desktop"
          :aria-pressed="!phone"
          :class="deviceBtnClass(!phone)"
          @click="device = 'desktop'"
        >
          {{ $t('galleryDesign.desktop') }}
        </button>
      </div>
    </div>

    <div
      class="mx-auto w-full overflow-hidden transition-[max-width] duration-200"
      :class="phone
        ? 'max-w-[360px] rounded-[32px] border-[8px] border-[#171b22] bg-background dark:border-[#343b46]'
        : 'max-w-full rounded-xl border border-line-hover bg-background'"
    >
      <div v-if="!phone" class="flex h-8 items-center gap-2 border-b border-border bg-sunk-2 px-2">
        <span class="flex flex-none gap-1">
          <span v-for="dot in 3" :key="dot" class="size-2 rounded-full bg-line-hover" />
        </span>
        <span class="flex min-w-0 flex-1 justify-center">
          <span class="max-w-full truncate rounded-full border border-border bg-background px-3 py-1 text-small text-ink-2">
            {{ url }}
          </span>
        </span>
        <span class="w-8 flex-none" />
      </div>

      <div
        data-preview-canvas
        class="overflow-hidden"
        :class="phone ? 'min-h-[600px]' : 'min-h-[420px]'"
        :style="{ background: scheme.bg, color: scheme.ink }"
      >
        <div
          v-if="look.cover !== 'geteilt'"
          data-preview-cover
          class="relative flex flex-col overflow-hidden py-6"
          :class="[
            phone ? 'min-h-[260px]' : 'min-h-[196px]',
            look.cover === 'zentriert' && 'justify-center',
            look.cover === 'links' && 'justify-end',
            look.cover === 'rahmen' && 'm-4 justify-end rounded-xl',
          ]"
          :style="{ background: scheme.hero }"
        >
          <img
            v-if="photos"
            :src="photos.cover"
            alt=""
            class="absolute inset-0 size-full object-cover"
            :style="{ objectPosition: photos.focal ? `${photos.focal.x}% ${photos.focal.y}%` : '50% 38%' }"
          >
          <div class="absolute inset-0" :style="coverOverlayStyle" />
          <div
            data-preview-cover-text
            class="relative px-6 pb-4"
            :class="look.cover === 'links' ? 'text-left' : 'text-center'"
          >
            <div data-preview-title class="break-words text-title text-white" :style="titleStyle">
              {{ title }}
            </div>
            <div class="mt-1 text-small text-white/80">
              {{ $t('galleryRecord.imageCount', { count: assetCount }, assetCount) }}
            </div>
          </div>
          <div data-preview-scroll-cue class="relative mt-2 flex items-center justify-center gap-1 text-small font-semibold uppercase text-white/85">
            <span>{{ $t('gallery.scrollCue') }}</span>
            <svg aria-hidden="true" class="size-3 fill-none stroke-current stroke-[1.6]" viewBox="0 0 24 24">
              <path d="M12 5v14M6 13l6 6 6-6" />
            </svg>
          </div>
        </div>

        <div
          v-else
          data-preview-cover
          class="flex items-stretch"
          :class="phone ? 'min-h-[260px] flex-col' : 'min-h-[196px]'"
        >
          <div class="flex-none overflow-hidden" :class="phone ? 'h-[140px]' : 'w-[48%]'" :style="{ background: scheme.hero }">
            <img
              v-if="photos"
              :src="photos.cover"
              alt=""
              class="size-full object-cover"
              :style="{ objectPosition: photos.focal ? `${photos.focal.x}% ${photos.focal.y}%` : '50% 38%' }"
            >
          </div>
          <div data-preview-cover-text class="flex min-w-0 flex-1 flex-col justify-center px-6 py-4">
            <div data-preview-title class="break-words text-title" :style="titleStyle">
              {{ title }}
            </div>
            <div class="mt-1 text-small" :style="{ color: scheme.muted }">
              {{ $t('galleryRecord.imageCount', { count: assetCount }, assetCount) }}
            </div>
            <div data-preview-scroll-cue class="mt-4 inline-flex items-center gap-1 text-small font-semibold uppercase" :style="{ color: scheme.muted }">
              <span>{{ $t('gallery.scrollCue') }}</span>
              <svg aria-hidden="true" class="size-3 fill-none stroke-current stroke-[1.6]" viewBox="0 0 24 24">
                <path d="M12 5v14M6 13l6 6 6-6" />
              </svg>
            </div>
          </div>
        </div>

        <div
          data-preview-bar
          class="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-2"
          :style="{ borderColor: scheme.line }"
        >
          <span v-if="!phone" class="min-w-0 truncate text-small font-semibold" :style="{ color: scheme.ink }">
            {{ title }}
          </span>
          <span class="flex items-center gap-4 text-small" :style="{ color: scheme.muted }">
            <span v-if="assetCount > 0">{{ $t('gallery.slideshow') }}</span>
            <span v-if="canShare">{{ $t('galleryRecord.permission.share') }}</span>
          </span>
          <span
            v-if="offers.downloads && assetCount > 0"
            class="inline-flex items-center gap-1 rounded-md px-3 py-1 text-small font-semibold"
            :style="{ background: scheme.ink, color: scheme.bg }"
          >
            {{ $t('gallery.download') }}
          </span>
        </div>

        <div
          v-if="rows"
          data-preview-grid
          class="flex flex-wrap p-3"
          :style="{ gap: `${gap}px` }"
        >
          <div
            v-for="(tile, index) in tiles"
            :key="index"
            class="relative rounded-[3px]"
            :style="{
              height: `${ROW_HEIGHT[look.size] ?? 64}px`,
              flex: `${tile.ratio * 100} 1 ${tile.ratio * (ROW_HEIGHT[look.size] ?? 64)}px`,
              background: tile.fill,
            }"
          >
            <img v-if="tile.src" :src="tile.src" alt="" class="size-full rounded-[3px] object-cover" loading="lazy">
            <span v-if="tile.marked" class="absolute top-1.5 right-1.5 size-3 rounded-full bg-black/50" />
          </div>
        </div>
        <div
          v-else
          data-preview-grid
          class="p-3"
          :style="{ columnCount: columns, columnGap: `${gap}px` }"
        >
          <div
            v-for="(tile, index) in tiles"
            :key="index"
            class="relative break-inside-avoid rounded-[3px]"
            :style="{ aspectRatio: String(tile.ratio), marginBottom: `${gap}px`, background: tile.fill }"
          >
            <img v-if="tile.src" :src="tile.src" alt="" class="size-full rounded-[3px] object-cover" loading="lazy">
            <span v-if="tile.marked" class="absolute top-1.5 right-1.5 size-3 rounded-full bg-black/50" />
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
