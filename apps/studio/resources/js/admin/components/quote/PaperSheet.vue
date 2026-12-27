<script setup lang="ts">
import { computed, ref } from 'vue'
import { useElementSize } from '@vueuse/core'

// A4 at 96 dpi; the margins mirror the @page rule DocumentRenderer prints with.
const SHEET_WIDTH = 794
const SHEET_HEIGHT = 1123
const PAD = 16

const props = defineProps<{ html: string; fit: boolean }>()

const frame = ref<HTMLElement | null>(null)
const { width: available } = useElementSize(frame)

const scale = computed(() =>
  props.fit && available.value > 0 ? Math.min(1, Math.floor(available.value) / SHEET_WIDTH) : 1,
)

const area = computed(() => {
  const { x, y } = props.html.includes('doc-layout-') ? { x: 0, y: 38 } : { x: 76, y: 76 }

  return { x, y, width: SHEET_WIDTH - 2 * x, height: SHEET_HEIGHT - 2 * y }
})

const sheet = computed(() => {
  const { width, height } = area.value
  const style = `<style>
    html { overflow: hidden; background: #fff; }
    body { margin: 0; width: ${width}px; height: ${height}px; column-width: ${width}px; column-gap: 0; column-fill: auto; }
    .doc-pagebreak { break-after: column; }
    /* Browsers set this for print only; it is what repeats head and foot on every page. */
    thead, tfoot, tr { break-inside: avoid; }
  </style>`

  return props.html.includes('</head>') ? props.html.replace('</head>', `${style}</head>`) : style + props.html
})

const pages = ref(1)

function paginate(event: Event, index: number) {
  const iframe = event.target as HTMLIFrameElement
  const doc = iframe.contentDocument
  if (!doc) return

  const show = () => {
    // fonts.ready can outlive its srcdoc; a detached document measures 0.
    if (iframe.contentDocument !== doc) return

    const root = doc.documentElement
    if (index === 0) pages.value = Math.max(1, Math.round(root.scrollWidth / area.value.width))
    root.scrollLeft = index * area.value.width
  }

  show()
  doc.fonts?.ready.then(show)
}
</script>

<template>
  <div ref="frame" class="mt-6 shrink-0 overflow-x-auto overflow-y-hidden bg-sunk [scrollbar-width:none]" :style="{ padding: `${PAD}px` }">
    <div class="mx-auto flex w-max flex-col gap-4">
      <div
        v-for="page in pages"
        :key="page"
        class="overflow-hidden ring-1 ring-rule"
        :style="{ width: `${SHEET_WIDTH * scale}px`, height: `${SHEET_HEIGHT * scale}px` }"
      >
        <div
          class="relative origin-top-left bg-white"
          :style="{ width: `${SHEET_WIDTH}px`, height: `${SHEET_HEIGHT}px`, transform: `scale(${scale})` }"
        >
          <!-- No allow-scripts: a <script> in the staff-authored HTML never runs.
               allow-same-origin only lets this component measure and scroll. -->
          <iframe
            class="absolute"
            :srcdoc="sheet"
            sandbox="allow-same-origin"
            :title="pages > 1 ? `${$t('quotes.preview')} ${page}` : $t('quotes.preview')"
            :aria-hidden="page > 1 || undefined"
            :tabindex="page > 1 ? -1 : undefined"
            :style="{
              left: `${area.x}px`,
              top: `${area.y}px`,
              width: `${area.width}px`,
              height: `${area.height}px`,
            }"
            @load="paginate($event, page - 1)"
          ></iframe>
        </div>
      </div>
    </div>
  </div>
</template>
