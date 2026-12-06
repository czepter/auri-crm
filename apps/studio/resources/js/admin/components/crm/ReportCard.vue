<script setup lang="ts">
defineProps<{ title: string; sub?: string }>()
</script>

<template>
  <div class="flex flex-col gap-4 surface-card p-6 max-[640px]:p-4">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div class="flex flex-col gap-1">
        <span class="text-body  font-semibold  text-foreground">{{ title }}</span>
        <span v-if="sub" class="text-small  text-muted-foreground">{{ sub }}</span>
      </div>
      <slot name="head" />
    </div>
    <slot />
  </div>
</template>
