<script setup lang="ts">
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import ProjectHistory from '@/admin/components/crm/ProjectHistory.vue'
import ProjectShell from '@/admin/components/crm/ProjectShell.vue'

defineProps<{
  header: App.Crm.Screens.CaseHeaderData
  thread: App.Crm.Data.ThreadEntryData[]
}>()
</script>

<template>
  <AdminLayout :active="header.isBooked ? 'projekte' : 'anfragen'">
    <ProjectShell :header="header" active="overview">
      <template #rail><div /></template>
      <ProjectHistory class="mt-4" :project-id="header.id" :refresh="thread" />
    </ProjectShell>
  </AdminLayout>
</template>
