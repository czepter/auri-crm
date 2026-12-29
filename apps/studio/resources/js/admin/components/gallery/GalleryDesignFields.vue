<script setup lang="ts">
import { computed, ref } from 'vue'
import { Button } from '@/ui/button'
import GalleryFocalDialog from '@/admin/components/gallery/GalleryFocalDialog.vue'
import {
  COLOUR_KEYS, COLOURS, COVERS, FLOWS, FONTS, SIZES, SPACINGS, STYLES, TYPES,
  styleOf, withStyle, type GalleryDesign,
} from '@/admin/lib/galleryDesign'

const props = defineProps<{
  modelValue: GalleryDesign
  cover?: { src: string; focal: { x: number; y: number } | null } | null
}>()

const emit = defineEmits<{
  'update:modelValue': [design: GalleryDesign]
  focal: [focal: { x: number; y: number }]
}>()

const style = computed(() => styleOf(props.modelValue))
const focusing = ref(false)

function set(key: keyof GalleryDesign, value: string) {
  emit('update:modelValue', { ...props.modelValue, [key]: value })
}

const ROW = 'grid grid-cols-[120px_minmax(0,1fr)] items-start gap-4 max-[640px]:grid-cols-1 max-[640px]:gap-2'
const LABEL = 'pt-2 text-body text-foreground max-[640px]:pt-0 max-[640px]:font-semibold'

const segClass = (active: boolean) => [
  'inline-flex min-h-10 max-[640px]:min-h-11 cursor-pointer items-center justify-center rounded-lg border px-4 py-2 text-body transition-colors duration-[120ms] ease-out focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring',
  active
    ? 'border-foreground bg-paper font-semibold text-foreground ring-1 ring-foreground'
    : 'border-border bg-paper font-normal text-foreground hover:bg-sunk',
]
</script>

<template>
  <div class="flex flex-col gap-6">
    <!-- Titelbild -->
    <div :class="ROW">
      <span id="design-cover-label" :class="LABEL">{{ $t('galleryDesign.cover') }}</span>
      <div class="flex flex-col gap-2">
        <div role="radiogroup" aria-labelledby="design-cover-label" class="flex flex-wrap gap-2">
          <button
            v-for="option in COVERS"
            :key="option"
            type="button"
            role="radio"
            :aria-checked="modelValue.cover === option"
            :class="segClass(modelValue.cover === option)"
            @click="set('cover', option)"
          >
            {{ $t(`galleryDesign.cover_${option}`) }}
          </button>
        </div>
        <div v-if="cover">
          <Button type="button" variant="ghost" @click="focusing = true">{{ $t('galleryDesign.focus') }}</Button>
          <GalleryFocalDialog
            v-model:open="focusing"
            :focal="cover.focal"
            :src="`${cover.src}?w=1200&fmt=jpeg`"
            @save="emit('focal', $event)"
          />
        </div>
      </div>
    </div>

    <!-- Stil -->
    <div :class="ROW">
      <span id="design-style-label" :class="LABEL">{{ $t('galleryDesign.style') }}</span>
      <div role="radiogroup" aria-labelledby="design-style-label" class="flex flex-wrap gap-2">
        <button
          v-for="option in STYLES"
          :key="option.key"
          type="button"
          role="radio"
          :aria-checked="style === option.key"
          :class="segClass(style === option.key)"
          @click="emit('update:modelValue', withStyle(modelValue, option.key))"
        >
          {{ $t(`galleryDesign.style_${option.key}`) }}
        </button>
        <button
          type="button"
          role="radio"
          :aria-checked="style === 'eigene'"
          :disabled="style !== 'eigene'"
          :class="[segClass(style === 'eigene'), style !== 'eigene' && 'cursor-default opacity-60']"
        >
          {{ $t('galleryDesign.style_eigene') }}
        </button>
      </div>
    </div>

    <!-- Schrift -->
    <div :class="ROW">
      <span id="design-type-label" :class="LABEL">{{ $t('galleryDesign.type') }}</span>
      <div role="radiogroup" aria-labelledby="design-type-label" class="flex flex-wrap gap-2">
        <button
          v-for="option in TYPES"
          :key="option"
          type="button"
          role="radio"
          :aria-checked="modelValue.type === option"
          :class="segClass(modelValue.type === option)"
          :style="{ fontFamily: FONTS[option]?.family }"
          @click="set('type', option)"
        >
          {{ $t(`galleryDesign.type_${option}`) }}
        </button>
      </div>
    </div>

    <!-- Farbe -->
    <div :class="ROW">
      <span id="design-colour-label" :class="LABEL">
        {{ $t('galleryDesign.colour') }}
      </span>
      <div class="flex flex-col gap-2">
        <div role="radiogroup" aria-labelledby="design-colour-label" class="flex flex-wrap items-center gap-2 pt-1">
          <button
            v-for="option in COLOUR_KEYS"
            :key="option"
            type="button"
            role="radio"
            :aria-label="$t(`galleryDesign.colour_${option}`)"
            :title="$t(`galleryDesign.colour_${option}`)"
            :aria-checked="modelValue.colour === option"
            class="size-8 cursor-pointer rounded-full border border-line-hover p-0 transition-transform focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring max-[640px]:size-10"
            :class="modelValue.colour === option && 'outline-2 outline-offset-2 outline-foreground'"
            :style="{ background: COLOURS[option].bg }"
            @click="set('colour', option)"
          />
        </div>
        <span class="text-small text-ink-2">{{ $t(`galleryDesign.colour_${modelValue.colour}`) }}</span>
      </div>
    </div>

    <!-- Bildgröße -->
    <div :class="ROW">
      <span id="design-size-label" :class="LABEL">{{ $t('galleryDesign.size') }}</span>
      <div role="radiogroup" aria-labelledby="design-size-label" class="flex flex-wrap gap-2">
        <button
          v-for="option in SIZES"
          :key="option"
          type="button"
          role="radio"
          :aria-checked="modelValue.size === option"
          :class="segClass(modelValue.size === option)"
          @click="set('size', option)"
        >
          {{ $t(`galleryDesign.size_${option}`) }}
        </button>
      </div>
    </div>

    <!-- Abstand -->
    <div :class="ROW">
      <span id="design-spacing-label" :class="LABEL">{{ $t('galleryDesign.spacing') }}</span>
      <div role="radiogroup" aria-labelledby="design-spacing-label" class="flex flex-wrap gap-2">
        <button
          v-for="option in SPACINGS"
          :key="option"
          type="button"
          role="radio"
          :aria-checked="modelValue.spacing === option"
          :class="segClass(modelValue.spacing === option)"
          @click="set('spacing', option)"
        >
          {{ $t(`galleryDesign.spacing_${option}`) }}
        </button>
      </div>
    </div>

    <!-- Anordnung -->
    <div :class="ROW">
      <span id="design-flow-label" :class="LABEL">{{ $t('galleryDesign.flow') }}</span>
      <div role="radiogroup" aria-labelledby="design-flow-label" class="flex flex-wrap gap-2">
        <button
          v-for="option in FLOWS"
          :key="option"
          type="button"
          role="radio"
          :aria-checked="modelValue.flow === option"
          :class="segClass(modelValue.flow === option)"
          @click="set('flow', option)"
        >
          {{ $t(`galleryDesign.flow_${option}`) }}
        </button>
      </div>
    </div>
  </div>
</template>
