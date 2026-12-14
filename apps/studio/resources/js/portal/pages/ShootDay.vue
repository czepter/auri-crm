<script setup lang="ts">
import PortalBack from '@/portal/components/PortalBack.vue'
import PortalFooter from '@/portal/components/PortalFooter.vue'
import PortalHeader from '@/portal/components/PortalHeader.vue'
import PortalLabel from '@/portal/components/PortalLabel.vue'
import PortalShell from '@/portal/components/PortalShell.vue'
import PortalWrap from '@/portal/components/PortalWrap.vue'
import { dayDate } from '@/portal/lib/dates'

defineProps<{
  day: {
    case: string
    title: string
    date: string
    callTime: string | null
    endTime: string | null
    venue: string | null
    sunset: string | null
    timeline: App.Crm.Data.TimelineEntryData[]
    crew: { name: string; phone: string | null }[]
  }
  back: string | null
}>()

const mapUrl = (address: string) => `https://www.openstreetmap.org/search?query=${encodeURIComponent(address)}`

const BAND = 'mt-8 border-t border-border pt-8'
const LINK = 'inline-flex min-h-11 items-center text-foreground'
</script>

<template>
  <PortalShell>
    <PortalHeader />

    <PortalWrap class="pb-8">
      <section class="pt-6">
        <PortalBack v-if="back" :href="back" />
        <PortalLabel class="mb-4">{{ day.case }}</PortalLabel>
        <h1 class="font-serif text-heading font-normal">{{ day.title }}</h1>
        <p class="mt-2 text-body tabular-nums text-muted-foreground">
          {{ [dayDate(day.date), [day.callTime, day.endTime].filter(Boolean).join('–')].filter(Boolean).join(' · ') }}
        </p>
        <p v-if="day.sunset" class="mt-2 text-body tabular-nums text-muted-foreground">
          {{ $t('portal.day.sunset') }} {{ day.sunset }}
        </p>
      </section>

      <section v-if="day.venue" :class="BAND">
        <PortalLabel class="mb-2">{{ $t('portal.day.address') }}</PortalLabel>
        <p class="text-body">{{ day.venue }}</p>
        <a :class="[LINK, 'text-small']" :href="mapUrl(day.venue)" target="_blank" rel="noopener noreferrer">{{ $t('portal.day.map') }}</a>
      </section>

      <section v-if="day.timeline.length" :class="BAND">
        <PortalLabel class="mb-2">{{ $t('portal.day.timeline') }}</PortalLabel>
        <ol class="m-0 list-none p-0">
          <li
            v-for="entry in day.timeline"
            :key="entry.id"
            class="grid grid-cols-[64px_1fr] gap-4 border-b border-border py-4 last:border-b-0"
            :class="entry.isTransit && 'text-muted-foreground'"
          >
            <b class="text-body font-semibold tabular-nums">{{ entry.time }}</b>
            <div class="min-w-0">
              <p class="text-body">{{ entry.title }}</p>
              <p v-if="entry.note" class="mt-1 text-small text-muted-foreground">{{ entry.note }}</p>
              <a v-if="entry.location" :class="[LINK, 'text-small underline']" :href="mapUrl(entry.location)" target="_blank" rel="noopener noreferrer">{{ entry.location }}</a>
            </div>
          </li>
        </ol>
      </section>

      <section v-if="day.crew.length" :class="BAND">
        <PortalLabel class="mb-2">{{ $t('portal.day.crew') }}</PortalLabel>
        <div v-for="(member, index) in day.crew" :key="index" class="flex flex-wrap items-center justify-between gap-x-4">
          <span class="text-body">{{ member.name }}</span>
          <a v-if="member.phone" :class="[LINK, 'text-body tabular-nums']" :href="`tel:${member.phone.replace(/[^+\d]/g, '')}`">{{ member.phone }}</a>
        </div>
      </section>
    </PortalWrap>

    <PortalFooter />
  </PortalShell>
</template>
