<script setup lang="ts">
/*
 * #419. Die Rechnung als Seite, gebaut wie Quotes/Show.vue und mit denselben
 * ROW-Klassen: was im PDF in der Summenkette steht, steht hier in derselben
 * Reihenfolge. Die Zahlen kommen fertig formatiert vom Server — aus
 * demselben InvoiceDocument, aus dem die fünf Drucklayouts lesen.
 */
import { router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import InvoiceSheet, { type InvoicePage } from '@/portal/components/InvoiceSheet.vue'
import PortalDot from '@/portal/components/PortalDot.vue'
import PortalBack from '@/portal/components/PortalBack.vue'
import PortalFooter from '@/portal/components/PortalFooter.vue'
import PortalHeader from '@/portal/components/PortalHeader.vue'
import PortalShell from '@/portal/components/PortalShell.vue'
import PortalWrap from '@/portal/components/PortalWrap.vue'
import { dayDate } from '@/portal/lib/dates'
import { formatEuros } from '@/lib/money'
import { Button } from '@/ui/button'

const props = defineProps<{
  contact: { name: string }
  showSwitcher: boolean
  /** Absent behind a mail link, which shows the invoice and nothing of the project. */
  project?: { id: string; name: string } | null
  paymentStatus?: 'success' | 'processing' | 'cancelled' | null
  invoice: InvoicePage & {
    id: string
    number: string | null
    status: string
    statusLabel: string
    hasDocument: boolean
    creditNotes: { id: string; number: string; amount: number; refundAmount?: number; issuedOn: string; hasDocument: boolean }[]
  }
  payInstallmentId: string | null
  paymentProcessing?: boolean
  /** Set on the page a mail link opens, which has no way into the rest of the project. */
  linkedBase?: string
}>()

const documentBase = computed(() => props.linkedBase ?? `/projekte/${props.project?.id}/zahlungen/${props.invoice.id}`)
const pdfUrl = computed(() => `${documentBase.value}/${props.linkedBase ? 'pdf' : 'rechnung'}`)

const paying = ref(false)

function payNow() {
  paying.value = true
  router.post(`/projekte/${props.project?.id}/zahlungen/${props.payInstallmentId}/jetzt-zahlen`, {}, {
    onFinish: () => (paying.value = false),
  })
}
</script>

<template>
  <PortalShell>
    <PortalHeader :switcher="project ? { label: project.name, toAll: showSwitcher } : null" />

    <PortalWrap class="pb-12">
      <section class="pt-[var(--band)]">
        <PortalBack v-if="project && !linkedBase" :href="`/projekte/${project.id}/zahlungen`" />
        <p v-if="project" class="animate-rise motion-reduce:animate-none mb-4 text-small font-semibold uppercase break-words text-muted-foreground">{{ project.name }}</p>
        <h1 class="animate-rise [animation-delay:140ms] motion-reduce:animate-none font-serif text-display font-normal [overflow-wrap:anywhere]">
          {{ $t('portal.invoiceTitle', { number: invoice.number }) }}
        </h1>
      </section>

      <p v-if="paymentStatus" class="mt-8 max-w-[680px] rounded-md bg-sunk p-6 text-body">
        {{ paymentStatus === 'success' ? $t('portal.payNowSuccess') : paymentStatus === 'processing' ? $t('portal.paymentProcessing') : $t('portal.payNowCancelled') }}
      </p>

      <div class="animate-rise [animation-delay:230ms] motion-reduce:animate-none mt-12 max-w-[680px] border-t border-border pt-8">
        <div class="flex flex-wrap items-baseline justify-between gap-4">
          <span class="inline-flex items-center gap-2 text-small text-muted-foreground">
            <PortalDot :state="invoice.status === 'paid' ? 'done' : invoice.status === 'cancelled' ? 'neutral' : 'open'" />{{ paymentProcessing ? $t('portal.paymentProcessing') : invoice.statusLabel }}
          </span>
        </div>
        <p v-if="invoice.summaryRows.length" class="mt-4 font-serif text-heading  tabular-nums">
          {{ invoice.summaryRows[invoice.summaryRows.length - 1][1] }}
        </p>

        <InvoiceSheet :invoice="invoice" />

        <div v-if="invoice.creditNotes.length" class="mt-8">
          <p
            v-for="note in invoice.creditNotes"
            :key="note.id"
            class="flex items-baseline justify-between gap-4 border-b border-border py-3 text-body tabular-nums"
          >
            <component
              :is="note.hasDocument ? 'a' : 'span'"
              :href="note.hasDocument ? `${documentBase}/gutschrift/${note.id}` : undefined"
              :target="note.hasDocument ? '_blank' : undefined"
              class="min-w-0 [overflow-wrap:anywhere] text-muted-foreground"
              :class="note.hasDocument && 'hover:text-foreground'"
            >{{ $t('portal.creditNote', { number: note.number }) }} · {{ dayDate(note.issuedOn) }}<template v-if="note.refundAmount !== undefined && note.refundAmount > 0 && note.refundAmount < note.amount"> · {{ $t('portal.creditNoteRefund', { amount: formatEuros(note.refundAmount) }) }}</template></component>
            <span class="shrink-0 whitespace-nowrap">−{{ formatEuros(note.amount) }}</span>
          </p>
        </div>

        <div class="mt-8 flex flex-wrap items-center gap-4">
          <a
            v-if="invoice.hasDocument"
            class="text-small [overflow-wrap:anywhere] text-muted-foreground hover:text-foreground"
            :href="pdfUrl"
            target="_blank"
          >{{ $t('portal.invoiceDownload', { number: invoice.number }) }}</a>

          <Button v-if="payInstallmentId" variant="portal" type="button" :state="paying ? 'loading' : 'idle'" :disabled="paying" @click="payNow">
            {{ $t('portal.payButton') }}
          </Button>
        </div>
      </div>
    </PortalWrap>

    <PortalFooter />
  </PortalShell>
</template>
