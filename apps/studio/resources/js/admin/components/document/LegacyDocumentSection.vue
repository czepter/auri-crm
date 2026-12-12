<script setup lang="ts">
import { computed, ref } from 'vue'
import { Button } from '@/ui/button'
import { formatEuros } from '@/lib/money'
import { dayWithWeekday } from '@/admin/lib/dates'
import { isHidden } from '@/admin/lib/deferredDelete'
import { legacyDocumentUrl } from '@/admin/lib/legacyDocument'
import LegacyDocumentDialog from '@/admin/components/document/LegacyDocumentDialog.vue'
import LegacyDocumentMenu from '@/admin/components/document/LegacyDocumentMenu.vue'

const props = defineProps<{
  archive: App.Documents.Data.LegacyDocumentData[]
  contactId?: string
  projectId?: string
  projects?: { id: string; name: string }[]
}>()

const open = ref(false)
const rows = computed(() => props.archive.filter((row) => !isHidden(legacyDocumentUrl(row.type, row.id))))
const title = (row: App.Documents.Data.LegacyDocumentData) => [row.typeLabel, row.number].filter(Boolean).join(' ')
const amount = (row: App.Documents.Data.LegacyDocumentData) => (row.amount === null ? null : formatEuros(row.type === 'credit_note' ? -row.amount : row.amount))
</script>

<template>
  <section class="mb-6" :class="{ 'mt-8': projectId }">
    <div class="mb-4 flex items-center gap-4">
      <h2 class="m-0 text-small font-semibold text-ink-2">{{ $t('legacyDocuments.title') }}</h2>
      <Button class="ml-auto" variant="outline" type="button" @click="open = true">{{ $t('legacyDocuments.create') }}</Button>
    </div>

    <div v-for="row in rows" :key="row.id" class="flex items-center gap-4 border-t border-rule py-2 first-of-type:border-t-0">
      <div class="min-w-0">
        <div class="break-words text-body font-semibold">
          <a v-if="row.hasDocument" class="no-underline hover:underline" :href="legacyDocumentUrl(row.type, row.id, '/datei')">{{ title(row) }}</a>
          <template v-else>{{ title(row) }}</template>
        </div>
        <div class="mt-px break-words text-small text-ink-2">
          {{ dayWithWeekday(row.issuedOn) }}
          <template v-if="!projectId && row.projectName"> · {{ row.projectName }}</template>
        </div>
        <div v-if="row.note" class="mt-px whitespace-pre-wrap break-words text-small text-ink-2">{{ row.note }}</div>
      </div>
      <span v-if="amount(row)" class="ml-auto whitespace-nowrap text-small text-ink-2 tabular-nums">{{ amount(row) }}</span>
      <div :class="amount(row) ? '' : 'ml-auto'"><LegacyDocumentMenu :document="row" /></div>
    </div>

    <LegacyDocumentDialog v-model:open="open" :contact-id="contactId" :project-id="projectId" :projects="projects" />
  </section>
</template>
