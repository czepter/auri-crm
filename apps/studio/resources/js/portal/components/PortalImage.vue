<script setup lang="ts">
import { ref } from 'vue'
import { cn } from '@/lib/utils'

defineOptions({ inheritAttrs: false })

defineProps<{
  src: string
  alt?: string
  srcset?: string
  sizes?: string
  sources?: { type: string; srcset: string }[]
}>()

const emit = defineEmits<{ load: []; error: [] }>()

const failed = ref(false)
// A new key remounts the <img>, which is what makes the browser request again.
const attempt = ref(0)

function onError() {
  failed.value = true
  emit('error')
}

function retry() {
  failed.value = false
  attempt.value += 1
}

function seen(el: unknown) {
  if (el instanceof HTMLImageElement && el.complete && el.naturalWidth) emit('load')
}
</script>

<template>
  <span
    v-if="failed"
    :class="cn('grid size-full place-content-center justify-items-center gap-2 bg-muted p-4 text-center text-small text-muted-foreground', $attrs.class as string)"
  >
    <span>{{ $t('gallery.imageFailed') }}</span>
    <button type="button" class="cursor-pointer text-action" @click.stop.prevent="retry">{{ $t('gallery.imageRetry') }}</button>
  </span>
  <picture v-else :key="attempt">
    <source v-for="source in sources" :key="source.type" :type="source.type" :srcset="source.srcset" :sizes="sizes" />
    <img v-bind="$attrs" :src="src" :srcset="srcset" :sizes="sizes" :alt="alt ?? ''" :ref="seen" @load="emit('load')" @error="onError" />
  </picture>
</template>
