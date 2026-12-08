<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { formatEuros } from '@/lib/money'
import { dayWithWeekday } from '@/admin/lib/dates'

defineProps<{ entries: App.Documents.Data.TimelineEntryData[] }>()
</script>

<template>
  <ol class="m-0 flex list-none flex-col gap-4 p-0">
    <li v-for="(entry, index) in entries" :key="entry.id ?? index" class="flex gap-2">
      <span class="mt-2 size-2 shrink-0 rounded-full border border-foreground" :class="!entry.next && 'bg-foreground'" />
      <div class="min-w-0 flex-1">
        <div class="font-semibold">
          <Link v-if="entry.href" class="underline" :href="entry.href">{{ $t(`timeline.${entry.kind}`) }}</Link>
          <template v-else>{{ $t(`timeline.${entry.kind}`, { count: entry.count ?? 1 }, entry.count ?? 1) }}</template>
          <span v-if="entry.amount" class="tabular-nums">{{ formatEuros(entry.amount) }}</span>
        </div>
        <div v-if="entry.detail" class="text-small text-ink-2">{{ entry.detail }}</div>
        <div v-if="entry.on" class="text-small text-ink-2">{{ dayWithWeekday(entry.on) }}</div>
        <slot :entry="entry" />
      </div>
    </li>
  </ol>
</template>
