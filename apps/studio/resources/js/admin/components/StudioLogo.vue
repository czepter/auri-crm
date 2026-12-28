<script setup lang="ts">
import { computed, ref, watch } from 'vue'

const props = withDefaults(
  defineProps<{
    name?: string | null
    logoUrl?: string | null
    size?: 'sm' | 'md'
  }>(),
  {
    name: '',
    logoUrl: null,
    size: 'md',
  },
)

const failed = ref(false)
watch(() => props.logoUrl, () => {
  failed.value = false
})

const initial = computed(() => {
  const trimmed = (props.name ?? '').trim()
  return trimmed ? trimmed.charAt(0).toUpperCase() : 'S'
})

const boxClass = computed(() =>
  props.size === 'sm' ? 'size-8 flex-none text-small' : 'size-10 flex-none text-body',
)
</script>

<template>
  <img
    v-if="logoUrl && !failed"
    data-slot="studio-logo"
    :src="logoUrl"
    alt=""
    :class="[boxClass, 'rounded-full bg-sunk object-contain']"
    @error="failed = true"
  >
  <span
    v-else
    data-slot="studio-logo"
    aria-hidden="true"
    :class="[boxClass, 'grid place-items-center rounded-full bg-foreground font-semibold text-background']"
  >
    {{ initial }}
  </span>
</template>
