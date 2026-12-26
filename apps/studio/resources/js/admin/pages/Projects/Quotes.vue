<script setup lang="ts">
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import ProjectShell from '@/admin/components/crm/ProjectShell.vue'
import QuoteList from '@/admin/components/quote/QuoteList.vue'

defineProps<{
  header: App.Crm.Screens.CaseHeaderData
  quotes: App.Quotes.Data.QuoteData[]
  payments: InstanceType<typeof QuoteList>['$props']['payments']
}>()
</script>

<template>
  <AdminLayout :active="header.isBooked ? 'projekte' : 'anfragen'">
    <ProjectShell :header="header" active="quotes">
      <QuoteList
        :project-id="header.id"
        :can-manage-quotes="header.canManageQuotes"
        :can-upload="header.canManageContracts"
        :can-manage-payment-plan="header.canManagePaymentPlan"
        :quotes="quotes"
        :payments="payments"
      />
    </ProjectShell>
  </AdminLayout>
</template>
