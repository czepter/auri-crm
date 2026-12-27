<script setup lang="ts">
import { computed } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import PortalFooter from '@/portal/components/PortalFooter.vue'
import PortalHeader from '@/portal/components/PortalHeader.vue'
import PortalShell from '@/portal/components/PortalShell.vue'
import PortalWrap from '@/portal/components/PortalWrap.vue'
import { Button } from '@/ui/button'

defineProps<{ maskedEmail: string | null; address: 'du' | 'sie' | 'ihr' | null }>()

const form = useForm<{ link?: string }>({})
const status = computed(() => usePage().props.flash.status)
</script>

<template>
  <PortalShell>
    <PortalHeader />

    <PortalWrap class="flex items-center py-12">
      <div class="animate-rise motion-reduce:animate-none w-full max-w-[440px]">
        <p v-if="status" class="rounded-md bg-sunk p-6 text-body">{{ status }}</p>

        <form v-else-if="maskedEmail" class="grid gap-6" @submit.prevent="form.post('/link/neu')">
          <p class="text-body break-words">{{ $t(`portal.linkExpiredTo.${address ?? 'du'}`, { email: maskedEmail }) }}</p>
          <span v-if="form.errors.link" class="text-small text-destructive">{{ form.errors.link }}</span>

          <Button class="justify-self-start" variant="portal" type="submit" :state="form.processing ? 'loading' : 'idle'" :disabled="form.processing">
            {{ $t('portal.renewLink') }}
          </Button>
        </form>

        <template v-else>
          <h1 class="font-serif text-display font-normal">
            {{ $t('portal.linkGone') }}
          </h1>

          <Button class="mt-8" as="a" variant="portal" href="/anmelden">
            {{ $t('portal.signIn') }}
          </Button>
        </template>
      </div>
    </PortalWrap>

    <PortalFooter />
  </PortalShell>
</template>
