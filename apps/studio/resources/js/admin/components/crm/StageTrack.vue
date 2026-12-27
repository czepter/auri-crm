<script setup lang="ts">
/*
 * The way from inquiry to delivery in one row, in the head of every project
 * tab. ReadStageTrack decides the steps and where the project stands.
 *
 * Only the current step is named; thirteen names in a column this wide ran
 * into each other, and naming the next one beside it read as two current
 * phases.
 */
import { computed } from "vue"

const props = defineProps<{
    steps: { key: string; label: string; pipeline: string; state: string }[]
}>()

const at = computed(() => props.steps.findIndex((step) => step.state === "current"))
</script>

<template>
    <div>
        <ol class="m-0 flex list-none items-center gap-1 p-0" :aria-label="$t('project.track')">
            <template v-for="(step, index) in steps" :key="`${step.pipeline}-${step.key}`">
                <li
                    v-if="index > 0 && step.pipeline !== steps[index - 1].pipeline"
                    aria-hidden="true"
                    class="mx-1 h-3 w-px flex-none bg-rule"
                />
                <li
                    class="h-1.5 flex-none rounded-full"
                    :class="index === at ? 'w-6 bg-action' : ['w-1.5', step.state === 'done' ? 'bg-action' : 'bg-rule']"
                    :title="step.label"
                    :aria-current="index === at ? 'step' : undefined"
                >
                    <span class="sr-only">{{ step.label }}</span>
                </li>
            </template>
        </ol>
        <p v-if="at >= 0" class="mt-2 truncate text-small">
            <span class="font-semibold text-foreground">{{ steps[at].label }}</span>
            <span class="text-faint"> · {{ $t('project.trackStep', { at: at + 1, total: steps.length }) }}</span>
        </p>
    </div>
</template>
