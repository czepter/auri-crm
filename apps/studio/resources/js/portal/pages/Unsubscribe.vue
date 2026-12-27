<script setup lang="ts">
import { onMounted } from 'vue'
import { useForm } from '@inertiajs/vue3'
import PortalFooter from '@/portal/components/PortalFooter.vue'
import PortalHeader from '@/portal/components/PortalHeader.vue'
import PortalShell from '@/portal/components/PortalShell.vue'
import PortalWrap from '@/portal/components/PortalWrap.vue'
import { Button } from '@/ui/button'

// T-11: reached from a link in a mail already delivered — see QuoteSent's
// own footer line — never from portal navigation. `contact` is the public_id
// this screen's own route is keyed on, carried only so the form below posts
// back to the same one; nothing here displays it.
const props = defineProps<{
  contact: string
  unsubscribed: boolean
}>()

const form = useForm({})

function submit() {
  form.post(`/abmelden/${props.contact}`)
}

// AURIC-149: the click in the mail is the whole unsubscribe. Posting from the
// page rather than on GET keeps link scanners, which run no script, from
// unsubscribing anyone. The button stays for a failed post.
onMounted(() => {
  if (!props.unsubscribed) submit()
})
</script>

<template>
  <PortalShell>
    <PortalHeader />

    <PortalWrap class="flex items-center py-12">
      <div class="animate-rise motion-reduce:animate-none w-full max-w-[620px]">
        <p class="mb-4 text-small  font-semibold  uppercase text-muted-foreground">{{ $t('portal.unsubscribeKicker') }}</p>
        <h1 class="font-serif text-display  font-normal ">
          {{ $t('portal.unsubscribeTitle') }}
        </h1>

        <div class="mt-6 grid max-w-[52ch] gap-2 text-body text-muted-foreground">
          <p v-if="unsubscribed" class="m-0">{{ $t('portal.unsubscribeDone') }}</p>
          <p class="m-0">{{ $t('portal.unsubscribeHint') }}</p>
        </div>

        <form v-if="!unsubscribed" class="mt-8" @submit.prevent="submit">
          <Button variant="portal" type="submit" :state="form.processing ? 'loading' : 'idle'" :disabled="form.processing">
            {{ $t('portal.unsubscribeConfirm') }}
          </Button>
        </form>
      </div>
    </PortalWrap>

    <PortalFooter />
  </PortalShell>
</template>
