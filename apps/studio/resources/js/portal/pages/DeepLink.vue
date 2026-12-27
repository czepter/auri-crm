<script setup lang="ts">
import { onMounted } from 'vue'
import { router } from '@inertiajs/vue3'
import PortalShell from '@/portal/components/PortalShell.vue'

// The token lives in the fragment so no server, log or Referer ever sees it.
onMounted(() => {
  const token = location.hash.slice(1)

  history.replaceState(null, '', '/link')

  if (token) {
    router.post('/link', { token }, { replace: true })
  } else {
    router.visit('/link/abgelaufen', { replace: true })
  }
})
</script>

<template>
  <PortalShell />
</template>
