<script setup lang="ts">
/* An empty group is not a heading with a zero beside it — it is absent. */
defineProps<{ title: string; count: number }>()
</script>

<template>
    <h2 v-if="count" class="m-0 flex items-baseline px-3 pb-2 [a+&]:pt-4">
        <b class="text-small  font-semibold ">
            {{ title }}
        </b>
        <span
            class="ml-auto text-small  tabular-nums text-ink-2"
        >
            {{ count }}
        </span>
    </h2>
</template>
