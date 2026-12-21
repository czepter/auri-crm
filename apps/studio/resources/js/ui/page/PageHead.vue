<script setup lang="ts">
/*
 * crm.css .hrow with the screen's name in it — the head every admin list
 * opens with. Six screens wrote the same two class lists out; the actions go
 * in the slot and push themselves right, as they did when .hrow was a rule.
 */
import { Link } from '@inertiajs/vue3'
import HelpButton from './HelpButton.vue'

defineProps<{ title: string; kicker?: string; kickerHref?: string }>()
</script>

<template>
    <div class="px-6 pt-4 max-[640px]:px-4 max-[640px]:pt-4">
        <div
            v-if="kicker"
            class="mb-1 text-small  font-semibold text-ink-2 [overflow-wrap:anywhere]"
        >
            <Link v-if="kickerHref" class="text-inherit no-underline hover:text-foreground max-sm:inline-flex max-sm:min-h-11 max-sm:items-center" :href="kickerHref">{{ kicker }}</Link>
            <template v-else>{{ kicker }}</template>
        </div>
        <div class="flex items-center gap-2 max-[640px]:flex-wrap">
            <h1
                class="m-0 text-title  font-semibold  max-[640px]:w-full"
            >
                <slot name="title">{{ title }}</slot>
            </h1>
            <slot />
            <HelpButton :class="$slots.default ? undefined : 'ml-auto'" />
        </div>
    </div>
</template>
