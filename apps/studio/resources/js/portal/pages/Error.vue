<script setup lang="ts">
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import PortalFooter from '@/portal/components/PortalFooter.vue'
import PortalHeader from '@/portal/components/PortalHeader.vue'
import PortalShell from '@/portal/components/PortalShell.vue'
import PortalWrap from '@/portal/components/PortalWrap.vue'
import { bookingKey } from '@/portal/lib/booking'
import { Button } from '@/ui/button'

/*
 * Rendered by bootstrap/app.php for the two closed doors on this surface.
 *
 * 403 and 404 say the same thing to a client and deliberately so: on the
 * portal, a booking that is not theirs and one that does not exist are the
 * same answer, because the difference is not this surface's to give away.
 */
const props = defineProps<{ status: number }>()

const shareAddress = computed(() => props.status === 404 && /^\/(angebot|fragebogen)\//.test(usePage().url))

const title = computed(() => {
  if (shareAddress.value) return 'portal.shareLinkInvalid'

  const path = usePage().url.split('?')[0]
  const key = /\/zahlungen\/[^/]+/.test(path) ? 'Invoice'
    : path.includes('/zahlungen') ? 'Payments'
      : path.includes('/vertrag') ? 'Contract'
        : path.includes('/angebot') ? 'Quote'
          : path.includes('/fragebogen') ? 'Questionnaire'
            : path.startsWith('/leistungen') ? 'Service'
              : path.startsWith('/galerien') ? 'Gallery'
                : path.startsWith('/projekte') ? 'Booking'
                  : null

  return key === 'Booking' ? bookingKey('notFoundBooking') : key ? `portal.notFound${key}` : 'portal.notFoundTitle'
})
</script>

<template>
  <PortalShell>
    <PortalHeader />

    <PortalWrap class="flex items-center py-12">
      <div class="animate-rise motion-reduce:animate-none w-full max-w-[620px]">
        <p class="mb-4 font-serif text-title  text-muted-foreground tabular-nums">{{ status }}</p>
        <h1 class="font-serif text-display  font-normal ">
          {{ $t(title) }}
        </h1>

        <p v-if="shareAddress" class="mt-4 text-body">{{ $t('portal.shareLinkNew') }}</p>
        <Button v-else class="mt-8" as="a" variant="portal" href="/">
          {{ $t(bookingKey('toBooking')) }}
          <svg class="fill-none stroke-current" viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6" /></svg>
        </Button>
      </div>
    </PortalWrap>

    <PortalFooter />
  </PortalShell>
</template>
