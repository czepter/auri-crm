<script setup lang="ts">
import { computed } from 'vue'

const props = defineProps<{ text: string }>()

const parts = computed(() =>
  props.text.split(/(\{[^{}]+\})/).filter(Boolean).map((part) => {
    const name = /^\{([^{}]+)\}$/.exec(part)?.[1]

    return name === undefined ? { text: part } : { text: name, token: true }
  }),
)
</script>

<template>
  <span><template v-for="(part, i) in parts" :key="i"><span v-if="part.token" class="rounded-[var(--r-sm)] bg-muted px-1 font-semibold text-muted-foreground">{{ part.text }}</span><template v-else>{{ part.text }}</template></template></span>
</template>
