<script setup lang="ts">
import type { DialogTitleProps } from 'reka-ui'
import type { HTMLAttributes } from 'vue'
import { reactiveOmit } from '@vueuse/core'
import { DialogTitle } from 'reka-ui'
import { cn } from '@/lib/utils'

const props = defineProps<DialogTitleProps & { class?: HTMLAttributes['class'] }>()
const delegatedProps = reactiveOmit(props, 'class')
</script>

<template>
  <DialogTitle
    data-slot="slide-over-title"
    v-bind="delegatedProps"
    :class="cn('m-0 mr-12 text-title font-semibold text-foreground max-[640px]:mr-0', props.class)"
  >
    <slot />
  </DialogTitle>
</template>
