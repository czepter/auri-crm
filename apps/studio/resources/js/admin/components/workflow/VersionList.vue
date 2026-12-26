<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { usePage } from '@inertiajs/vue3'
import { X } from 'lucide-vue-next'
import { Button } from '@/ui/button'
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle, AlertDialogTrigger } from '@/ui/alert-dialog'
import { restoreWorkflowVersion } from '@/admin/lib/workflowRestore'
import { shortDate } from '@/admin/lib/dates'

export interface VersionRow {
  version: number
  status: 'draft' | 'published' | 'archived'
  publishedAt: string | null
  runningCount: number
  restoredFrom: number | null
}

const props = defineProps<{ workflowId: string; versions: VersionRow[] }>()
defineEmits<{ close: [] }>()

const { t } = useI18n()
const page = usePage()

const line = (row: VersionRow) =>
  [
    t('workflowEditor.versions.row', { n: row.version }),
    row.status === 'published' && row.publishedAt
      ? t('workflowEditor.versions.published', { date: shortDate(row.publishedAt, page.props.studioTimezone) })
      : t(`workflowEditor.versions.${row.status}`),
    row.restoredFrom ? t('workflowEditor.versions.restoredFrom', { n: row.restoredFrom }) : '',
    row.runningCount ? t('workflowEditor.versions.running', { n: row.runningCount }, row.runningCount) : '',
  ]
    .filter(Boolean)
    .join(' · ')
</script>

<template>
  <aside class="flex flex-col gap-4 overflow-auto p-4" :aria-label="$t('workflowEditor.versionsButton')">
    <div class="flex items-center justify-between gap-2">
      <h2 class="m-0 text-body font-semibold">{{ $t('workflowEditor.versionsButton') }}</h2>
      <Button variant="ghost" size="icon" type="button" class="max-sm:size-11" :aria-label="$t('common.close')" @click="$emit('close')"><X /></Button>
    </div>
    <ul class="m-0 flex list-none flex-col gap-2 p-0">
      <li v-for="row in versions" :key="row.version" class="flex items-center justify-between gap-2 text-small">
        <span>{{ line(row) }}</span>
        <AlertDialog v-if="row.status === 'archived'">
          <AlertDialogTrigger as-child>
            <Button class="max-sm:h-11" variant="secondary" type="button">{{ $t('workflowEditor.versions.restore') }}</Button>
          </AlertDialogTrigger>
          <AlertDialogContent>
            <AlertDialogHeader>
              <AlertDialogTitle>{{ $t('workflowEditor.versions.restoreTitle', { n: row.version }) }}</AlertDialogTitle>
              <AlertDialogDescription>{{ $t('workflowEditor.versions.restoreBody', { n: row.version }) }}</AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
              <AlertDialogAction class="max-sm:h-11" @click="restoreWorkflowVersion(props.workflowId, row.version, t('workflowEditor.versions.restored', { n: row.version }))">{{ $t('workflowEditor.versions.restore') }}</AlertDialogAction>
              <AlertDialogCancel class="max-sm:h-11">{{ $t('common.cancel') }}</AlertDialogCancel>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>
      </li>
    </ul>
  </aside>
</template>
