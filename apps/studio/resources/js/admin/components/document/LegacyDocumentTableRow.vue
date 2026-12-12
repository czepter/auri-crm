<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { TableCell, TableRow } from '@/ui/table'
import Chip from '@/ui/page/Chip.vue'
import { formatEuros } from '@/lib/money'
import { dayWithWeekday } from '@/admin/lib/dates'
import { legacyDocumentUrl } from '@/admin/lib/legacyDocument'
import LegacyDocumentMenu from '@/admin/components/document/LegacyDocumentMenu.vue'

defineProps<{ document: App.Documents.Data.LegacyDocumentData }>()
</script>

<template>
  <TableRow>
    <TableCell tone="name">
      <span class="block max-w-[160px] truncate whitespace-nowrap" :title="document.number ?? undefined">
        <a v-if="document.hasDocument" :href="legacyDocumentUrl(document.type, document.id, '/datei')">{{ document.number ?? '—' }}</a>
        <template v-else>{{ document.number ?? '—' }}</template>
      </span>
      <span v-if="document.type === 'credit_note'" class="block text-small text-ink-2">{{ document.typeLabel }}</span>
    </TableCell>
    <TableCell>
      {{ document.contact }}
      <Link v-if="document.projectId" class="block text-small text-ink-2" :href="`/auftraege/${document.projectId}/angebote`">{{ document.projectName }}</Link>
    </TableCell>
    <TableCell class="whitespace-nowrap max-[640px]:hidden">{{ dayWithWeekday(document.issuedOn) }}</TableCell>
    <TableCell class="max-[640px]:hidden" />
    <TableCell align="right" class="whitespace-nowrap">
      <template v-if="document.amount !== null">{{ formatEuros(document.type === 'credit_note' ? -document.amount : document.amount) }}</template>
    </TableCell>
    <TableCell class="whitespace-nowrap"><Chip>{{ $t('legacyDocuments.title') }}</Chip></TableCell>
    <TableCell align="right"><LegacyDocumentMenu :document="document" /></TableCell>
  </TableRow>
</template>
