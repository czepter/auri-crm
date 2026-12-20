<script setup lang="ts">
import { computed } from 'vue'

// braces: the overlay behind an input, whose glyphs must line up with the typed text one for one.
const props = defineProps<{ text: string; braces?: boolean }>()

const parts = computed(() =>
  props.text.split(/(\{[^{}]+\})/).filter(Boolean).map((part) => {
    const name = /^\{([^{}]+)\}$/.exec(part)?.[1]

    return name === undefined ? { text: part } : { text: name, token: true }
  }),
)
</script>

<template>
  <span><template v-for="(part, i) in parts" :key="i"><span v-if="part.token && braces" class="rounded-[var(--r-sm)] bg-muted text-muted-foreground"><span class="text-transparent">{</span>{{ part.text }}<span class="text-transparent">}</span></span><span v-else-if="part.token" class="rounded-[var(--r-sm)] bg-muted px-1 font-semibold text-muted-foreground">{{ part.text }}</span><template v-else>{{ part.text }}</template></template></span>
</template>
