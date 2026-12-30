<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import PortalBack from '@/portal/components/PortalBack.vue'
import PortalFooter from '@/portal/components/PortalFooter.vue'
import PortalHeader from '@/portal/components/PortalHeader.vue'
import PortalLabel from '@/portal/components/PortalLabel.vue'
import PortalChip from '@/portal/components/PortalChip.vue'
import PortalDot from '@/portal/components/PortalDot.vue'
import PortalShell from '@/portal/components/PortalShell.vue'
import PortalWrap from '@/portal/components/PortalWrap.vue'
import { dayDate, daysUntil } from '@/portal/lib/dates'
import { formatEuros } from '@/lib/money'
import { Button } from '@/ui/button'

type Installment = {
  id: string
  amount: number
  remaining: number
  paidAmount: number
  payableOn: string
  status: string
  portalState: 'planned' | 'open' | 'overdue' | 'paid' | 'cancelled'
  cancelledOn: string | null
  statusLabel: string
  label: string
  invoiceId: string | null
  invoiceNumber: string | null
  hasInvoiceDocument: boolean
  creditNotes: { id: string; number: string; amount: number; refundAmount?: number; issuedOn: string; hasDocument: boolean }[]
  stripePayable?: boolean
  stripeProcessing?: boolean
}

type Plan = {
  id: string
  total: number
  openTotal: number
  paidTotal: number
  reference: string | null
  installments: Installment[]
}

const { t } = useI18n()

const props = defineProps<{
  contact: { name: string }
  showSwitcher: boolean
  project: { id: string; name: string }
  plan: Plan
  payableIds: string[]
  quote: { number: string | null } | null
  stripeEnabled: boolean
  paymentStatus: 'success' | 'processing' | 'cancelled' | null
  bankDetails: { accountHolder: string | null; iban: string | null; bic: string | null }
}>()

// M-04: one button per still-open installment — "Jetzt zahlen" pays a
// specific installment, never the plan as a whole. The click itself never
// talks to Stripe; it posts to PaymentCheckoutController, which creates (or
// reuses) the Checkout Session and sends the browser there.
// AURIC-94: offen ist nur, was auf einer ausgestellten Rechnung steht.
const owed = (installment: Installment) => ['open', 'overdue'].includes(installment.portalState)
const settled = (installment: Installment) => ['paid', 'cancelled'].includes(installment.portalState)
const openInstallments = computed(() => props.plan?.installments.filter((installment) => owed(installment) && !installment.stripeProcessing) ?? [])
const payingId = ref<string | null>(null)

// Before the invoice exists the transfer runs under quote number and rate.
function referenceFor(installment: Installment): string {
  return installment.invoiceNumber ?? [props.quote?.number, installment.label].filter(Boolean).join(' ')
}

function payNow(installmentId: string) {
  payingId.value = installmentId
  router.post(`/projekte/${props.project.id}/zahlungen/${installmentId}/jetzt-zahlen`, {}, {
    onFinish: () => (payingId.value = null),
  })
}

// DIN 5008: groups of four.
const iban = computed(() => (props.bankDetails.iban ?? '').replace(/\s+/g, '').replace(/(.{4})(?=.)/g, '$1 '))

// Seven months before the due date "Bezahlen" is a question, not a task.
const soon = (installment: Installment) => installment.portalState === 'overdue' || daysUntil(installment.payableOn) <= 14
const payable = (installment: Installment) => props.payableIds.includes(installment.id)
const copied = ref<string | null>(null)

const DOT = { planned: 'neutral', overdue: 'late', paid: 'done', cancelled: 'done' } as const

function stateLine(installment: Installment): string {
  if (installment.stripeProcessing) {
    return t('portal.paymentProcessing')
  }

  const date = dayDate(installment.payableOn)
  const state = {
    planned: t('portal.plannedFor', { date }),
    open: t('portal.dueOn', { date }),
    overdue: t('portal.overdueSince', { date }),
    paid: installment.statusLabel,
    cancelled: [installment.statusLabel, installment.cancelledOn && dayDate(installment.cancelledOn)].filter(Boolean).join(' · '),
  }[installment.portalState]
  const paid = !settled(installment) && installment.paidAmount > 0 ? t('portal.paidAmount', { amount: formatEuros(installment.paidAmount) }) : null

  return [state, paid].filter(Boolean).join(' · ')
}

async function copy(key: string, text: string) {
  try {
    await navigator.clipboard.writeText(text)
    copied.value = key
    setTimeout(() => (copied.value = null), 1800)
  } catch {
    copied.value = null
  }
}

const BAND = 'max-w-[880px] border-t border-border pt-12'
</script>

<template>
  <PortalShell>
    <PortalHeader :switcher="{ label: project.name, toAll: showSwitcher }" />

    <PortalWrap class="pb-12">
      <section class="pt-[var(--band)]">
        <PortalBack :href="`/projekte/${project.id}`" />
        <p class="animate-rise motion-reduce:animate-none mb-4 text-small  font-semibold  uppercase text-muted-foreground">{{ project.name }}</p>
        <h1 class="animate-rise [animation-delay:140ms] motion-reduce:animate-none font-serif text-display  font-normal ">
          {{ $t('portal.paymentsTitle') }}
        </h1>
        <PortalChip v-if="plan.total > 0 && plan.paidTotal >= plan.total" tone="success" class="mt-4">{{ $t('portal.paymentsPaid') }}</PortalChip>
        <dl class="animate-rise [animation-delay:230ms] motion-reduce:animate-none m-0 mt-6 grid max-w-[480px] grid-cols-3 gap-x-6 tabular-nums">
          <div>
            <dt class="text-small text-muted-foreground">{{ $t('portal.paymentsTotal') }}</dt>
            <dd class="m-0 text-body">{{ formatEuros(plan.total) }}</dd>
          </div>
          <div>
            <dt class="text-small text-muted-foreground">{{ $t('portal.paymentsPaid') }}</dt>
            <dd class="m-0 text-body">{{ formatEuros(plan.paidTotal) }}</dd>
          </div>
          <div>
            <dt class="text-small text-muted-foreground">{{ $t('portal.paymentsOpenLabel') }}</dt>
            <dd class="m-0 text-body">{{ formatEuros(plan.openTotal) }}</dd>
          </div>
        </dl>
      </section>

        <p v-if="paymentStatus" class="animate-rise [animation-delay:230ms] motion-reduce:animate-none mt-8 max-w-[880px] rounded-md bg-sunk p-6 text-body">
          {{ paymentStatus === 'success' ? $t('portal.payNowSuccess') : paymentStatus === 'processing' ? $t('portal.paymentProcessing') : $t('portal.payNowCancelled') }}
        </p>

        <!-- One list, not two. The card-payment block used to repeat every open
             installment a second time under its own heading. -->
        <section class="animate-rise [animation-delay:230ms] motion-reduce:animate-none mt-12">
          <div :class="BAND">
            <PortalLabel class="mb-6">{{ $t('portal.installmentsTitle') }}</PortalLabel>
            <div
              v-for="installment in plan.installments"
              :key="installment.id"
              class="border-b border-border py-4"
            >
              <div class="flex items-baseline justify-between gap-4">
                <span class="font-serif text-title  ">{{ installment.label }}</span>
                <span
                  class="text-body  font-semibold tabular-nums whitespace-nowrap"
                  :class="settled(installment) && 'text-muted-foreground'"
                >{{ formatEuros(installment.amount) }}</span>
              </div>
              <p class="mt-2 flex items-center gap-2 text-small text-muted-foreground">
                <PortalDot :state="installment.portalState === 'open' ? (soon(installment) ? 'due' : 'open') : DOT[installment.portalState]" />
                {{ stateLine(installment) }}
              </p>

              <p
                v-for="note in installment.creditNotes"
                :key="note.id"
                class="mt-2 flex items-baseline justify-between gap-4 text-small text-muted-foreground tabular-nums"
              >
                <span>{{ $t('portal.creditNote', { number: note.number }) }} · {{ dayDate(note.issuedOn) }}<template v-if="note.refundAmount !== undefined && note.refundAmount > 0 && note.refundAmount < note.amount"> · {{ $t('portal.creditNoteRefund', { amount: formatEuros(note.refundAmount) }) }}</template></span>
                <span>−{{ formatEuros(note.amount) }}</span>
              </p>

              <div v-if="payable(installment)" class="mt-4">
                <Button
                  v-if="stripeEnabled && installment.stripePayable !== false"
                  class="w-full justify-center min-[700px]:w-auto"
                  variant="portal"
                  type="button"
                  :state="payingId === installment.id ? 'loading' : 'idle'"
                  :disabled="payingId === installment.id"
                  @click="payNow(installment.id)"
                >
                  {{ $t('portal.payButton') }}
                </Button>
                <component :is="soon(installment) ? 'details' : 'div'" v-else-if="bankDetails.iban" class="group" :open="soon(installment) && installment.id === openInstallments[0]?.id">
                  <Button v-if="soon(installment)" as="summary" variant="portal" class="w-full cursor-pointer justify-center list-none min-[700px]:w-auto [&::-webkit-details-marker]:hidden">
                    {{ $t('portal.payButton') }}
                  </Button>
                  <dl class="m-0 grid gap-y-4 rounded-md bg-sunk p-4" :class="soon(installment) && 'mt-4'">
                    <div v-if="bankDetails.accountHolder">
                      <dt class="text-small text-muted-foreground">{{ $t('portal.transferAccountHolder') }}</dt>
                      <dd class="m-0 text-body [overflow-wrap:anywhere]">{{ bankDetails.accountHolder }}</dd>
                    </div>
                    <div>
                      <dt class="text-small text-muted-foreground">{{ $t('portal.transferIban') }}</dt>
                      <dd class="m-0 flex flex-wrap items-center justify-between gap-2 text-body tabular-nums">
                        <span class="min-w-0 [overflow-wrap:anywhere]">{{ iban }}</span>
                        <Button class="shrink-0" type="button" variant="portal-chip" @click="copy(`iban-${installment.id}`, iban)">
                          {{ copied === `iban-${installment.id}` ? $t('gallery.copied') : $t('gallery.copy') }}
                        </Button>
                      </dd>
                    </div>
                    <div v-if="bankDetails.bic">
                      <dt class="text-small text-muted-foreground">{{ $t('portal.transferBic') }}</dt>
                      <dd class="m-0 flex flex-wrap items-center justify-between gap-2 text-body tabular-nums">
                        <span class="min-w-0 [overflow-wrap:anywhere]">{{ bankDetails.bic }}</span>
                        <Button class="shrink-0" type="button" variant="portal-chip" @click="copy('bic', bankDetails.bic)">
                          {{ copied === 'bic' ? $t('gallery.copied') : $t('gallery.copy') }}
                        </Button>
                      </dd>
                    </div>
                    <div>
                      <dt class="text-small text-muted-foreground">{{ $t('portal.transferReference') }}</dt>
                      <dd class="m-0 flex flex-wrap items-center justify-between gap-2 text-body tabular-nums">
                        <span class="min-w-0 [overflow-wrap:anywhere]">{{ referenceFor(installment) }}</span>
                        <Button
                          class="shrink-0"
                          type="button"
                          variant="portal-chip"
                          @click="copy(installment.id, referenceFor(installment))"
                        >
                          {{ copied === installment.id ? $t('gallery.copied') : $t('gallery.copy') }}
                        </Button>
                      </dd>
                    </div>
                  </dl>
                </component>
              </div>

              <!-- #419: auf die Seite, nicht aufs PDF. Erst ab der
                   Nummer — vorher gibt es keine Rechnung zu zeigen. -->
              <Link
                v-if="installment.invoiceNumber !== null"
                class="mt-2 inline-flex min-h-11 items-center text-small whitespace-nowrap text-foreground underline underline-offset-4 decoration-border hover:decoration-foreground"
                :href="`/projekte/${project.id}/zahlungen/${installment.invoiceId}`"
              >{{ installment.invoiceNumber }}</Link>
            </div>
          </div>
        </section>

        <!-- "Überweisen" renders whenever the studio filed an IBAN, Stripe on
             or off (T-07's own acceptance: a client can always see what to pay,
             to which account and under which reference). Bank details are
             optional in settings, and half a transfer block — labels with
             nothing behind them — is worse than none. -->
        <section v-if="bankDetails.iban && stripeEnabled" id="ueberweisen" class="scroll-mt-12 animate-rise [animation-delay:320ms] motion-reduce:animate-none mt-12">
          <div :class="BAND">
            <PortalLabel class="mb-6">{{ $t('portal.transferTitle') }}</PortalLabel>
            <dl class="m-0 grid max-w-[560px] gap-y-4">
              <div v-if="bankDetails.accountHolder">
                <dt class="text-small text-muted-foreground">{{ $t('portal.transferAccountHolder') }}</dt>
                <dd class="m-0 text-body [overflow-wrap:anywhere]">{{ bankDetails.accountHolder }}</dd>
              </div>
              <div>
                <dt class="text-small text-muted-foreground">{{ $t('portal.transferIban') }}</dt>
                <dd class="m-0 flex flex-wrap items-center justify-between gap-2 text-body tabular-nums">
                  <span class="min-w-0 [overflow-wrap:anywhere]">{{ iban }}</span>
                  <Button class="shrink-0" type="button" variant="portal-chip" @click="copy('iban', iban)">
                    {{ copied === 'iban' ? $t('gallery.copied') : $t('gallery.copy') }}
                  </Button>
                </dd>
              </div>
              <div v-if="bankDetails.bic">
                <dt class="text-small text-muted-foreground">{{ $t('portal.transferBic') }}</dt>
                <dd class="m-0 flex flex-wrap items-center justify-between gap-2 text-body tabular-nums">
                  <span class="min-w-0 [overflow-wrap:anywhere]">{{ bankDetails.bic }}</span>
                  <Button class="shrink-0" type="button" variant="portal-chip" @click="copy('bic', bankDetails.bic)">
                    {{ copied === 'bic' ? $t('gallery.copied') : $t('gallery.copy') }}
                  </Button>
                </dd>
              </div>

              <div v-for="installment in openInstallments" :key="installment.id">
                <dt class="text-small text-muted-foreground">{{ $t('portal.transferReference') }}</dt>
                <dd class="m-0 flex flex-wrap items-center justify-between gap-2 text-body tabular-nums">
                  <span class="min-w-0 [overflow-wrap:anywhere]">{{ referenceFor(installment) }}</span>
                  <Button class="shrink-0" type="button" variant="portal-chip" @click="copy(installment.id, referenceFor(installment))">
                    {{ copied === installment.id ? $t('gallery.copied') : $t('gallery.copy') }}
                  </Button>
                </dd>
              </div>
            </dl>
          </div>
        </section>

    </PortalWrap>

    <PortalFooter />
  </PortalShell>
</template>
