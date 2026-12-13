<script setup lang="ts">
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import ProjectShell from '@/admin/components/crm/ProjectShell.vue'
import QuoteList from '@/admin/components/quote/QuoteList.vue'

defineProps<{
  header: App.Crm.Screens.CaseHeaderData
  quotes: App.Quotes.Data.QuoteData[]
  payments: { number: string | null; rows: { label: string; amount: number }[] } | null
}>()
</script>

<template>
  <AdminLayout :active="header.isBooked ? 'projekte' : 'anfragen'">
    <ProjectShell :header="header" active="quotes">
      <QuoteList
        :project-id="header.id"
        :can-manage-quotes="header.canManageQuotes"
        :can-upload="header.canManageContracts"
        :quotes="quotes"
        :payments="payments"
      />
    </ProjectShell>
  </AdminLayout>
</template>
