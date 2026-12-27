<script setup lang="ts">
import { computed } from 'vue'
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

const props = defineProps<{ workflowId: string; versions: VersionRow[]; base: string | null; dirty: boolean }>()
const emit = defineEmits<{ close: []; error: [errors: Record<string, string>] }>()

const { t } = useI18n()
const page = usePage()

const draft = computed(() => props.versions.find((v) => v.status === 'draft')?.version ?? null)
const next = computed(() => draft.value ?? Math.max(0, ...props.versions.map((v) => v.version)) + 1)
const restoreText = (n: number) =>
  [
    t('workflowEditor.versions.restoreBody', { n, next: next.value }),
    draft.value === null ? '' : t('workflowEditor.versions.restoreReplaces', { n: draft.value }),
    props.dirty ? t('workflowEditor.versions.restoreUnsaved') : '',
  ]
    .filter(Boolean)
    .join(' ')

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
              <AlertDialogDescription>{{ restoreText(row.version) }}</AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
              <AlertDialogAction class="max-sm:h-11" @click="restoreWorkflowVersion(props.workflowId, row.version, base, t('workflowEditor.versions.restoredDraft', { n: row.version, next }), (errors) => emit('error', errors))">{{ $t('workflowEditor.versions.restore') }}</AlertDialogAction>
              <AlertDialogCancel class="max-sm:h-11">{{ $t('common.cancel') }}</AlertDialogCancel>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>
      </li>
    </ul>
  </aside>
</template>
