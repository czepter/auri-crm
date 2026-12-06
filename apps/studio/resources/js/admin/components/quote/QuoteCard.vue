<script setup lang="ts">
// flat: die Karte steckt schon in einer Karte (Angebotspositionen in
// "Positionen") — dann keinen zweiten Rahmen, nur die Zeile.
defineProps<{ title: string; summary?: string; flat?: boolean }>()
const open = defineModel<boolean>('open', { required: true })
</script>

<template>
  <div :class="flat ? '' : 'surface-card'">
    <div class="flex items-center">
    <slot name="handle" />
    <button
      type="button"
      class="flex min-w-0 flex-1 cursor-pointer items-center gap-2 py-4 text-left"
      :class="flat ? 'pl-4 pr-1' : 'px-4'"
      :aria-expanded="open"
      @click="open = !open"
    >
      <span class="flex-1 truncate text-body font-semibold ">{{ title }}</span>
      <span v-if="!open" class="flex min-w-0 items-center gap-2 text-small text-ink-2">
        <slot name="summary">{{ summary }}</slot>
      </span>
      <svg
        class="size-4 flex-none text-ink-2 transition-transform duration-150"
        :class="{ 'rotate-180': open }"
        viewBox="0 0 24 24"
      ><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" /></svg>
    </button>
    </div>

    <div v-if="open" class="border-t border-rule px-4 py-4">
      <slot />
    </div>
  </div>
</template>
