<script setup lang="ts">
import PortalFooter from '@/portal/components/PortalFooter.vue'
import PortalHeader from '@/portal/components/PortalHeader.vue'
import PortalShell from '@/portal/components/PortalShell.vue'
import PortalWrap from '@/portal/components/PortalWrap.vue'
import { Button } from '@/ui/button'
</script>

<template>
  <PortalShell>
    <PortalHeader />

    <PortalWrap class="flex items-center py-12">
      <div class="animate-rise motion-reduce:animate-none w-full max-w-[440px]">
        <h1 class="font-serif text-display font-normal">
          {{ $t('portal.linkGone') }}
        </h1>

        <Button class="mt-8" as="a" variant="portal" href="/anmelden">
          {{ $t('portal.signIn') }}
        </Button>
      </div>
    </PortalWrap>

    <PortalFooter />
  </PortalShell>
</template>
