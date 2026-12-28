<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import type { AlertVariants } from "."
import { computed } from "vue"
import { cn } from "@/lib/utils"
import { alertVariants } from "."

const props = defineProps<{
  class?: HTMLAttributes["class"]
  variant?: AlertVariants["variant"]
  role?: "alert" | "status" | "note"
}>()

const resolvedRole = computed(() => {
  if (props.role) return props.role
  if (props.variant === "neutral" || props.variant === "success" || props.variant === "warning" || props.variant === "info") {
    return "status"
  }
  return "alert"
})
</script>

<template>
  <div
    data-slot="alert"
    :class="cn(alertVariants({ variant }), props.class)"
    :role="resolvedRole"
  >
    <slot />
  </div>
</template>
