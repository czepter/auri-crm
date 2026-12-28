<script setup lang="ts">
import type { HTMLAttributes } from 'vue'
import { cn } from '@/lib/utils'

const props = defineProps<{ class?: HTMLAttributes['class'] }>()
</script>

<template>
  <header
    data-slot="slide-over-header"
    :class="cn('flex flex-col gap-2 border-b border-border px-8 pt-6 pb-4 max-[640px]:border-b-0 max-[640px]:px-4 max-[640px]:pt-2 max-[640px]:pb-4', props.class)"
  >
    <slot />
  </header>
</template>
