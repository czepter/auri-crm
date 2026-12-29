<script setup lang="ts">
import { computed } from 'vue'

const props = defineProps<{
  steps: { key: string; label: string; pipeline: string; state: string }[]
}>()

const at = computed(() => props.steps.findIndex((step) => step.state === 'current'))
const showSegmentLabels = computed(() => props.steps.length <= 5)
</script>

<template>
  <div v-if="steps.length">
    <ol
      class="m-0 grid list-none gap-2 p-0"
      :style="{ gridTemplateColumns: `repeat(${steps.length}, minmax(0, 1fr))` }"
      :aria-label="$t('project.track')"
    >
      <li
        v-for="(step, index) in steps"
        :key="`${step.pipeline}-${step.key}`"
        class="min-w-0 border-t-4 pt-2 text-small"
        :class="[
          step.state === 'done' || index === at ? 'border-ring' : 'border-line-hover',
          index === at ? 'font-semibold text-foreground' : 'text-ink-2',
        ]"
        :title="step.label"
        :aria-current="index === at ? 'step' : undefined"
      >
        <span v-if="showSegmentLabels" class="block truncate max-[640px]:hidden">{{ step.label }}</span>
        <span class="sr-only">{{ step.label }}</span>
      </li>
    </ol>
    <p
      v-if="at >= 0"
      class="m-0 mt-2 flex items-baseline gap-2 truncate text-small"
      :class="showSegmentLabels && 'hidden max-[640px]:flex'"
    >
      <span class="truncate font-semibold text-foreground">{{ steps[at].label }}</span>
      <span class="flex-none text-ink-2">{{ $t('project.trackStep', { at: at + 1, total: steps.length }) }}</span>
    </p>
  </div>
</template>
