<script setup lang="ts">
import type { ComboboxLabelProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { ComboboxLabel } from "reka-ui"
import { cn } from "@/lib/utils"

const props = defineProps<ComboboxLabelProps & { class?: HTMLAttributes["class"] }>()

const delegatedProps = reactiveOmit(props, "class")
</script>

<template>
  <!-- same micro-label the select's group heading uses -->
  <ComboboxLabel
    data-slot="combobox-label"
    v-bind="delegatedProps"
    :class="cn('px-3 py-2 text-small font-semibold  text-faint', props.class)"
  >
    <slot />
  </ComboboxLabel>
</template>
