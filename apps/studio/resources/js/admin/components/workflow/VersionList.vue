<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { X } from 'lucide-vue-next'
import { Button } from '@/ui/button'

export interface VersionRow {
  version: number
  status: 'draft' | 'published' | 'archived'
  publishedAt: string | null
  runningCount: number
}

defineProps<{ versions: VersionRow[] }>()
defineEmits<{ close: [] }>()

const { t } = useI18n()

const line = (row: VersionRow) =>
  [
    t('workflowEditor.versions.row', { n: row.version }),
    row.status === 'published' && row.publishedAt
      ? t('workflowEditor.versions.published', { date: new Date(row.publishedAt).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' }) })
      : t(`workflowEditor.versions.${row.status}`),
    row.runningCount ? t('workflowEditor.versions.running', { n: row.runningCount }, row.runningCount) : '',
  ]
    .filter(Boolean)
    .join(' · ')
</script>

<template>
  <aside class="flex w-80 shrink-0 flex-col gap-4 overflow-auto border-l border-rule p-4" :aria-label="$t('workflowEditor.versionsButton')">
    <div class="flex items-center justify-between gap-2">
      <h2 class="m-0 text-body font-semibold">{{ $t('workflowEditor.versionsButton') }}</h2>
      <Button variant="ghost" size="icon" type="button" :aria-label="$t('common.close')" @click="$emit('close')"><X /></Button>
    </div>
    <ul class="m-0 flex list-none flex-col gap-2 p-0">
      <li v-for="row in versions" :key="row.version" class="text-small">{{ line(row) }}</li>
    </ul>
  </aside>
</template>
