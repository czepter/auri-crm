<script setup lang="ts">
import { computed } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import PortalField from '@/portal/components/PortalField.vue'
import PortalFooter from '@/portal/components/PortalFooter.vue'
import PortalHeader from '@/portal/components/PortalHeader.vue'
import PortalShell from '@/portal/components/PortalShell.vue'
import PortalWrap from '@/portal/components/PortalWrap.vue'
import { Button } from '@/ui/button'
import { Input } from '@/ui/input'

const props = defineProps<{
  // AURIC-122: where the link should land, already checked by the server.
  returnTo: string | null
  // Set for one visit after a dead link: the address is known, so it is not asked for.
  renewToken: string | null
}>()

const form = useForm({ email: '', ziel: props.returnTo })
const renewal = useForm({ ziel: props.returnTo })
const status = computed(() => usePage().props.flash.status)
const toPictures = computed(() => props.returnTo?.startsWith('/galerien/') ?? false)

function submit() {
  form.post('/anmelden', { onSuccess: () => form.reset() })
}

function renew() {
  renewal.post(`/zugang/${props.renewToken}/neu`)
}
</script>

<template>
  <PortalShell>
    <!-- Nobody is signed in, so portalNav is null and the bar carries the
         wordmark alone. -->
    <PortalHeader />

    <PortalWrap class="flex items-center py-12">
      <div class="animate-rise motion-reduce:animate-none w-full max-w-[440px]">
        <h1 class="font-serif text-display  font-normal ">
          {{ $t('portal.signInTitle') }}
        </h1>

        <!-- The same sentence whatever was typed: known address, unknown
             address or one that has asked too often. -->
        <p v-if="status" class="mt-8 rounded-md bg-sunk p-6 text-body ">{{ status }}</p>

        <form v-else-if="renewToken" class="mt-8 grid gap-6" @submit.prevent="renew">
          <p class="text-body text-muted-foreground">{{ $t(toPictures ? 'portal.linkExpiredPictures' : 'portal.linkExpired') }}</p>

          <Button class="justify-self-start" variant="portal" type="submit" :state="renewal.processing ? 'loading' : 'idle'" :disabled="renewal.processing">
            {{ $t('portal.renewLink') }}
          </Button>
        </form>

        <form v-else class="mt-8 grid gap-6" @submit.prevent="submit">
          <PortalField :label="$t('portal.email')">
            <Input v-model="form.email" type="email" autocomplete="email" required />
            <span v-if="form.errors.email" class="mt-2 block text-small  text-destructive">{{ form.errors.email }}</span>
          </PortalField>

          <Button class="justify-self-start" variant="portal" type="submit" :state="form.processing ? 'loading' : 'idle'" :disabled="form.processing">
            {{ $t('portal.sendLink') }}
          </Button>
        </form>
      </div>
    </PortalWrap>

    <!-- § 5 TMG: reachable from the one screen a client can see before signing in. -->
    <PortalFooter />
  </PortalShell>
</template>
