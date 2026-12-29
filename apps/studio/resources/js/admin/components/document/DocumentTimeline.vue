<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { formatEuros } from '@/lib/money'
import { dayMonth, dayWithWeekday, shortDate } from '@/admin/lib/dates'

defineProps<{ entries: App.Documents.Data.TimelineEntryData[] }>()

const { t } = useI18n()

function formatDate(entry: App.Documents.Data.TimelineEntryData): string | null {
  if (!entry.on) return null
  if (entry.kind === 'reminderPlanned') return t('timeline.plannedDate', { date: dayMonth(entry.on) })
  if (entry.kind === 'expires') return shortDate(`${entry.on.slice(0, 10)}T12:00:00`)

  return dayWithWeekday(entry.on)
}
</script>

<template>
  <ol class="m-0 flex list-none flex-col p-0">
    <li
      v-for="(entry, index) in entries"
      :key="entry.id ?? `${entry.kind}-${index}`"
      class="relative flex gap-4 pb-4 last:pb-0"
    >
      <span
        v-if="index < entries.length - 1"
        aria-hidden="true"
        class="absolute top-6 bottom-0 left-[5px] w-0.5 bg-border"
      />
      <span
        aria-hidden="true"
        class="relative z-[1] mt-1 size-3 shrink-0 rounded-full border-2"
        :class="entry.next ? 'border-control bg-background' : 'border-ring bg-ring'"
      />
      <div class="min-w-0 flex-1">
        <div class="font-semibold text-foreground">
          <Link v-if="entry.href" class="text-ring no-underline hover:underline" :href="entry.href">
            {{ $t(`timeline.${entry.kind}`) }}
          </Link>
          <template v-else>{{ $t(`timeline.${entry.kind}`, { count: entry.count ?? 1 }, entry.count ?? 1) }}</template>
          <span v-if="entry.amount" class="ml-1 tabular-nums">{{ formatEuros(entry.amount) }}</span>
        </div>
        <div v-if="entry.detail" class="text-small text-ink-2">{{ entry.detail }}</div>
        <div v-if="entry.on" class="text-small text-ink-2">{{ formatDate(entry) }}</div>
        <slot :entry="entry" />
      </div>
    </li>
  </ol>
</template>
