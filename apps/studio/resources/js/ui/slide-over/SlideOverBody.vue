<script setup lang="ts">
import type { HTMLAttributes } from 'vue'
import { cn } from '@/lib/utils'

const props = defineProps<{ class?: HTMLAttributes['class'] }>()
</script>

<template>
  <div
    data-slot="slide-over-body"
    :class="cn('flex min-h-0 flex-1 flex-col gap-6 overflow-y-auto px-8 py-6 max-[640px]:gap-4 max-[640px]:px-4 max-[640px]:py-4', props.class)"
  >
    <slot />
  </div>
</template>
