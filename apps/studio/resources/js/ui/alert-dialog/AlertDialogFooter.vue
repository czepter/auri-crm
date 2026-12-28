<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { cn } from "@/lib/utils"

const props = defineProps<{ class?: HTMLAttributes["class"] }>()
</script>

<template>
  <div
    data-slot="alert-dialog-footer"
    :class="cn(
      'flex items-center justify-end gap-2 px-[var(--s5)] pb-[var(--s5)] max-[640px]:flex-col-reverse max-[640px]:items-stretch',
      props.class,
    )"
  >
    <slot />
  </div>
</template>
