<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { Button } from '@/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { formatEuros } from '@/lib/money'
import { dayWithWeekday } from '@/admin/lib/dates'
import { isHidden } from '@/admin/lib/deferredDelete'
import { legacyDocumentUrl } from '@/admin/lib/legacyDocument'
import LegacyDocumentDialog from '@/admin/components/document/LegacyDocumentDialog.vue'
import LegacyDocumentMenu from '@/admin/components/document/LegacyDocumentMenu.vue'

const props = defineProps<{
  uploads: App.Documents.Data.LegacyDocumentData[]
  imports: App.Payments.Data.InvoiceRowData[]
  contactId: string
  projects?: { id: string; name: string }[]
}>()

const open = ref(false)
const type = ref<'contract' | 'other'>('contract')
const rows = computed(() => props.uploads.filter((row) => !isHidden(legacyDocumentUrl(row.type, row.id))))
const title = (row: App.Documents.Data.LegacyDocumentData) => [row.typeLabel, row.number].filter(Boolean).join(' ')

function choose(value: 'contract' | 'other') {
  type.value = value
  open.value = true
}
</script>

<template>
  <section class="mb-6">
    <div class="mb-4 flex items-center gap-4">
      <h2 class="m-0 text-small font-semibold text-ink-2">{{ $t('uploads.title') }}</h2>
      <DropdownMenu>
        <DropdownMenuTrigger as-child>
          <Button class="ml-auto" variant="outline" type="button">{{ $t('uploads.submit') }}</Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuItem as-child>
            <Link :href="`/rechnungen/hochladen?kontakt=${contactId}`">{{ $t('uploads.types.invoice') }}</Link>
          </DropdownMenuItem>
          <DropdownMenuItem @select="choose('contract')">{{ $t('uploads.types.contract') }}</DropdownMenuItem>
          <DropdownMenuItem @select="choose('other')">{{ $t('uploads.types.other') }}</DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </div>

    <div v-for="invoice in imports" :key="invoice.id" class="flex items-center gap-4 border-t border-rule py-2 first-of-type:border-t-0">
      <div class="min-w-0">
        <div class="break-words text-body font-semibold">
          <Link class="no-underline hover:underline" :href="`/rechnungen/${invoice.id}`">{{ $t('uploads.types.invoice') }} {{ invoice.number }}</Link>
        </div>
        <div class="mt-px break-words text-small text-ink-2">
          {{ dayWithWeekday(invoice.issuedOn) }}
          <template v-if="invoice.projectName"> · {{ invoice.projectName }}</template>
        </div>
      </div>
      <span class="ml-auto whitespace-nowrap text-small text-ink-2 tabular-nums">{{ formatEuros(invoice.amount) }}</span>
    </div>

    <div v-for="row in rows" :key="row.id" class="flex items-center gap-4 border-t border-rule py-2 first-of-type:border-t-0">
      <div class="min-w-0">
        <div class="break-words text-body font-semibold">
          <a v-if="row.hasDocument" class="no-underline hover:underline" :href="legacyDocumentUrl(row.type, row.id, '/datei')">{{ title(row) }}</a>
          <template v-else>{{ title(row) }}</template>
        </div>
        <div class="mt-px break-words text-small text-ink-2">
          {{ dayWithWeekday(row.issuedOn) }}
          <template v-if="row.projectName"> · {{ row.projectName }}</template>
        </div>
        <div v-if="row.note" class="mt-px whitespace-pre-wrap break-words text-small text-ink-2">{{ row.note }}</div>
      </div>
      <span v-if="row.amount !== null" class="ml-auto whitespace-nowrap text-small text-ink-2 tabular-nums">{{ formatEuros(row.amount) }}</span>
      <div :class="row.amount !== null ? '' : 'ml-auto'"><LegacyDocumentMenu :document="row" /></div>
    </div>

    <LegacyDocumentDialog v-model:open="open" :type="type" :contact-id="contactId" :projects="projects" />
  </section>
</template>
