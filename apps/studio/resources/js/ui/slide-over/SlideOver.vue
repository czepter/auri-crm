<script setup lang="ts">
import type { DialogRootEmits, DialogRootProps } from 'reka-ui'
import { DialogRoot, useForwardPropsEmits } from 'reka-ui'
import { provide, ref, watch } from 'vue'
import { SLIDE_OVER_OPENER } from './context'

const props = withDefaults(defineProps<DialogRootProps>(), {
  modal: true,
})
const emits = defineEmits<DialogRootEmits>()

const forwarded = useForwardPropsEmits(props, emits)

const opener = ref<HTMLElement | null>(null)
provide(SLIDE_OVER_OPENER, opener)

function captureOpener() {
  if (typeof document === 'undefined') return
  const active = document.activeElement
  opener.value = active instanceof HTMLElement && active !== document.body ? active : null
}

watch(
  () => props.open,
  (isOpen, wasOpen) => {
    if (isOpen && !wasOpen) captureOpener()
  },
  { flush: 'sync', immediate: true },
)

function onUpdateOpen(value: boolean) {
  if (value && !opener.value) captureOpener()
  emits('update:open', value)
}
</script>

<template>
  <DialogRoot
    data-slot="slide-over"
    v-bind="forwarded"
    @update:open="onUpdateOpen"
  >
    <slot />
  </DialogRoot>
</template>
