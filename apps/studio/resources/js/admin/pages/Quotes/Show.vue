<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue'
import { Link, router, useForm, usePage } from '@inertiajs/vue3'
import { ChevronLeft, Ellipsis } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import { useI18n } from 'vue-i18n'
import type { QuoteContact, VatSettings } from '@/admin/components/quote/quotePayload'
import { quoteTone, quoteTitle } from '@/admin/lib/quoteDisplay'
import { canExtendValidity, orderQuoteTimeline, quoteBanner, quoteHeadline, type PlannedReminder } from '@/admin/lib/quoteView'
import { grossTotal, summaryRows } from '@/admin/lib/quoteSummary'
import { dayWithWeekday, todayIn } from '@/admin/lib/dates'
import { INVOICE_CHIP } from '@/admin/lib/invoiceStatus'
import { formatEuros, formatPercent } from '@/lib/money'
import { shortDate } from '@/portal/lib/dates'
import Chip, { type ChipTone } from '@/ui/page/Chip.vue'
import { ChoiceGroup } from '@/ui/choice-group'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import Page from '@/ui/page/Page.vue'
import FormShell from '@/ui/page/FormShell.vue'
import { Button } from '@/ui/button'
import { copyText } from '@/ui/copy-button'
import { Dialog, DialogBody, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import { Input } from '@/ui/input'
import { Label } from '@/ui/label'
import DocumentViews from '@/admin/components/DocumentViews.vue'
import DocumentTimeline from '@/admin/components/document/DocumentTimeline.vue'
import StoredSheetPane from '@/admin/components/document/StoredSheetPane.vue'
import QuoteActions from '@/admin/components/quote/QuoteActions.vue'
import QuoteExtendSlideOver from '@/admin/components/quote/QuoteExtendSlideOver.vue'
import QuoteItemList from '@/admin/components/quote/QuoteItemList.vue'
import QuoteWorkspace from '@/admin/components/quote/QuoteWorkspace.vue'
import ImportedQuote from '@/admin/components/quote/ImportedQuote.vue'
import AddRatesButton from '@/admin/components/payments/AddRatesButton.vue'
import ChooseQuoteDialog from '@/admin/components/payments/ChooseQuoteDialog.vue'
import InstallmentPaidDialog from '@/admin/components/payments/InstallmentPaidDialog.vue'
import PaymentPlanDialog from '@/admin/components/payments/PaymentPlanDialog.vue'

const props = defineProps<{
  projectId: string
  projectName: string
  projectIsBooked: boolean
  canManageQuotes: boolean
  canManagePaymentPlan: boolean
  rateOffer?: App.Payments.Data.QuoteOfferData | null
  rateChoice?: App.Payments.Data.PaymentPlanData | null
  quotes: App.Quotes.Data.QuoteData[]
  packages: App.Catalog.Data.PackageData[]
  catalogItems: App.Catalog.Data.CatalogItemData[]
  contacts: QuoteContact[]
  canManageCatalog: boolean
  paymentPlan: App.Payments.Data.PaymentPlanData | null
  paymentPlanQuote?: App.Payments.Data.QuoteOfferData | null
  recipientName: string | null
  views: App.Documents.Data.DocumentViewData[]
  plannedReminder?: PlannedReminder
  timeline: App.Documents.Data.TimelineEntryData[]
  acceptances: App.Quotes.Data.QuoteAcceptanceData[]
  vatSettings: VatSettings
  canManageImport?: boolean
}>()

const { t } = useI18n()
const page = usePage()

const quote = computed(() => props.quotes[0])
const previewing = ref(false)
const sheetMode = ref<'sheet' | 'pdf'>('sheet')
const workspace = ref<InstanceType<typeof QuoteWorkspace>>()

const today = computed(() => todayIn(page.props.studioTimezone))
const gross = computed(() => grossTotal(quote.value))
const headline = computed(() => quoteHeadline(quote.value, t, today.value))
const kicker = computed(() => {
  const title = quoteTitle(quote.value, t)
  const target = props.recipientName ?? props.projectName

  return target ? t('quotes.forRecipient', { title, name: target }) : title
})

const banner = computed(() => quoteBanner(quote.value, props.views, props.plannedReminder ?? null, t, today.value))
const canExtend = computed(() => canExtendValidity(quote.value, props.canManageQuotes, today.value))
const followUpHref = computed(() => props.timeline.find((entry) => entry.kind === 'followUp')?.href ?? null)
const showFollowUpButton = computed(() => Boolean(followUpHref.value && props.canManageQuotes))
const orderedTimeline = computed(() => orderQuoteTimeline(props.timeline, showFollowUpButton.value))

const BANNER_TONE: Record<NonNullable<typeof banner.value>['tone'], string> = {
  accent: 'bg-accent-bg',
  ok: 'bg-ok-bg',
  late: 'bg-late-bg',
  neutral: 'bg-sunk',
}

const extending = ref(false)
const extendButton = useTemplateRef<{ $el: HTMLElement }>('extendButton')

const packaging = ref(false)
const packageForm = useForm({ name: '' })

function saveAsPackage() {
  packageForm.post(`/angebote/${quote.value.id}/als-paket`, {
    preserveScroll: true,
    onSuccess: () => {
      packageForm.reset()
      packaging.value = false
    },
  })
}

const onActionError = (errors: Record<string, string>) => toast.error(errors.quote)

function markAccepted() {
  router.post(`/angebote/${quote.value.id}/angenommen`, {}, { preserveScroll: true, onError: onActionError })
}

function addendum() {
  router.post(`/auftraege/${props.projectId}/angebote`, { addendum_to: quote.value.id }, { preserveScroll: true })
}

function duplicate() {
  router.post(`/angebote/${quote.value.id}/duplizieren`, {})
}

async function copyLink() {
  if (!quote.value.portalUrl) return
  if (await copyText(quote.value.portalUrl)) toast.success(t('quotes.copied'))
  else toast.error(t('quotes.copyLinkFailed'))
}

function rememberDownload() {
  router.post('/angebote/letzte-aktion', { action: 'download' }, { preserveScroll: true, preserveState: true, only: [] })
}

const RATE_CHIP: Record<string, ChipTone> = {
  scheduled: 'neutral',
  invoiced: 'warn',
  partial: 'warn',
  paid: 'success',
  credited: 'success',
  cancelled: 'neutral',
}

const creditNotes = computed(() => {
  const seen = new Set<string>()

  return (props.paymentPlan?.installments ?? []).flatMap((installment) =>
    installment.creditNotes
      .filter((note) => !seen.has(note.id) && seen.add(note.id))
      .map((note) => ({ note, invoiceId: installment.invoiceId })),
  )
})

function when(iso: string) {
  return new Date(iso).toLocaleString('de-DE', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}
</script>

<template>
  <AdminLayout active="angebote">
    <ImportedQuote
      v-if="quote.imported"
      :quote="quote"
      :project-id="projectId"
      :project-name="projectName"
      :project-is-booked="projectIsBooked"
      :recipient-name="recipientName"
      :can-manage-import="canManageImport ?? false"
    />

    <FormShell
      v-else-if="quote.status === 'draft'"
      :kicker="recipientName ?? projectName"
      :kicker-href="`/auftraege/${projectId}`"
      :title="quoteTitle(quote, t)"
      :state="workspace?.state ?? 'saved'"
      wide
    >
      <template #status>
        <Chip :tone="quoteTone(quote.status)">{{ quote.statusLabel }}</Chip>
      </template>

      <template #head>
        <Button
          v-if="previewing && workspace?.state === 'error'"
          type="button"
          variant="ghost"
          class="underline"
          @click="workspace.focusFirstError()"
        >
          {{ $t('common.showError') }}
        </Button>
        <ChoiceGroup
          :model-value="previewing ? 'preview' : 'edit'"
          :options="[{ value: 'edit', label: $t('common.edit') }, { value: 'preview', label: $t('common.preview') }]"
          @update:model-value="(value) => (previewing = value === 'preview')"
        />
        <Button type="button" variant="outline" @click="workspace?.saveNow()">
          {{ $t('invoicesCreate.saveDraft') }}
        </Button>
        <div class="flex">
          <QuoteActions :project-id="projectId" :quote="quote" :can-manage-quotes="canManageQuotes" :before-send="() => workspace?.saveNow()" />
        </div>
      </template>

      <QuoteWorkspace
        ref="workspace"
        v-model:previewing="previewing"
        :show-header="false"
        :project-id="projectId"
        :can-manage-quotes="canManageQuotes"
        :can-manage-payment-plan="canManagePaymentPlan"
        :quotes="quotes"
        :packages="packages"
        :catalog-items="catalogItems"
        :contacts="contacts"
        :can-manage-catalog="canManageCatalog"
        :payment-plan="paymentPlan"
        :payment-plan-quote="paymentPlanQuote"
        :vat-settings="vatSettings"
      />
    </FormShell>

    <Page v-else data-tokens>
      <div class="min-w-0 flex-1 px-6 pt-4 pb-6 max-[640px]:px-4">
        <header class="flex flex-wrap items-start justify-between gap-4">
          <div class="min-w-0">
            <Link
              :href="`/auftraege/${projectId}`"
              class="inline-flex items-center gap-1 text-small text-ink-2 no-underline hover:text-foreground max-[640px]:min-h-11"
            >
              <ChevronLeft class="size-3.5" aria-hidden="true" />
              <span>{{ kicker }}</span>
            </Link>
            <h1 class="m-0 mt-1 text-title font-semibold text-foreground">
              {{ headline }}
            </h1>
          </div>

          <div class="flex flex-wrap items-center gap-2 max-[640px]:w-full">
            <Button
              as="a"
              variant="secondary"
              :href="`/angebote/${quote.id}/pdf`"
              target="_blank"
              @click="rememberDownload"
            >
              {{ $t('quotes.download') }}
            </Button>

            <Button
              v-if="canManageQuotes"
              variant="secondary"
              type="button"
              class="max-[640px]:hidden"
              @click="packaging = true"
            >
              {{ $t('quotes.saveAsPackage') }}
            </Button>

            <Button
              v-if="canManageQuotes && quote.status === 'expired'"
              variant="default"
              type="button"
              @click="duplicate"
            >
              {{ $t('quotes.duplicate') }}
            </Button>

            <DropdownMenu>
              <DropdownMenuTrigger as-child>
                <Button
                  variant="secondary"
                  size="icon"
                  type="button"
                  class="max-[640px]:min-h-11 max-[640px]:min-w-11"
                  :aria-label="$t('project.more')"
                >
                  <Ellipsis class="size-4" aria-hidden="true" />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end" class="w-[220px]">
                <DropdownMenuItem as-child>
                  <Link :href="`/auftraege/${projectId}`">
                    {{ projectIsBooked ? $t('quotes.toProject') : $t('quotes.toLead') }}
                  </Link>
                </DropdownMenuItem>
                <DropdownMenuItem v-if="quote.portalUrl" @select="copyLink">
                  {{ $t('quotes.copyLink') }}
                </DropdownMenuItem>
                <DropdownMenuItem v-if="canManageQuotes" class="min-[641px]:hidden" @select="packaging = true">
                  {{ $t('quotes.saveAsPackage') }}
                </DropdownMenuItem>
                <DropdownMenuItem v-if="canManageQuotes && quote.status === 'sent'" @select="markAccepted">
                  {{ $t('quotes.markAccepted') }}
                </DropdownMenuItem>
                <DropdownMenuItem v-if="canManageQuotes && quote.status === 'accepted'" @select="addendum">
                  {{ $t('quotes.addendum') }}
                </DropdownMenuItem>
                <DropdownMenuItem v-if="canManageQuotes && quote.status !== 'expired'" @select="duplicate">
                  {{ $t('quotes.duplicate') }}
                </DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
          </div>
        </header>

        <div class="@container mt-6">
          <div class="grid items-start gap-4 @[900px]:grid-cols-[minmax(0,1fr)_360px]">
            <div class="flex min-w-0 flex-col gap-4">
              <div
                v-if="banner"
                class="flex items-center gap-4 rounded-[var(--r-lg)] px-6 py-4 max-[640px]:flex-col max-[640px]:items-stretch max-[640px]:p-4"
                :class="BANNER_TONE[banner.tone]"
              >
                <div class="min-w-0 flex-1">
                  <b class="block text-body font-semibold text-foreground">{{ banner.title }}</b>
                  <p v-if="banner.detail" class="m-0 mt-1 text-small text-ink-2">{{ banner.detail }}</p>
                </div>

                <div
                  v-if="canExtend || showFollowUpButton"
                  class="flex flex-wrap items-center gap-2 max-[640px]:flex-col max-[640px]:items-stretch"
                >
                  <Button
                    v-if="canExtend"
                    ref="extendButton"
                    variant="secondary"
                    type="button"
                    @click="extending = true"
                  >
                    {{ $t('quotes.extend') }}
                  </Button>
                  <Button
                    v-if="showFollowUpButton"
                    variant="default"
                    as-child
                  >
                    <Link :href="followUpHref!">{{ $t('quotes.followUpNow') }}</Link>
                  </Button>
                </div>
              </div>

              <section class="surface-card rounded-[var(--r-lg)] p-6 max-[640px]:p-4">
                <header class="mb-4 flex flex-wrap items-center gap-4">
                  <h2 class="m-0 text-body font-semibold text-foreground">{{ $t('quotes.clientPreview') }}</h2>
                  <div class="ml-auto flex flex-wrap items-center gap-4">
                    <ChoiceGroup
                      :model-value="sheetMode"
                      :options="[
                        { value: 'sheet', label: $t('quotes.sheetView') },
                        { value: 'pdf', label: $t('quotes.pdfView') },
                      ]"
                      @update:model-value="(value) => (sheetMode = value as 'sheet' | 'pdf')"
                    />
                    <a
                      v-if="quote.portalUrl"
                      :href="quote.portalUrl"
                      target="_blank"
                      rel="noopener"
                      class="inline-flex min-h-10 items-center text-small font-semibold text-ring no-underline hover:underline"
                    >
                      {{ $t('quotes.viewInPortal') }}
                    </a>
                  </div>
                </header>

                <div v-if="sheetMode === 'sheet'" class="rounded-[var(--r)] bg-sunk p-6 max-[640px]:p-4">
                  <div class="mx-auto max-w-[620px] rounded-[var(--r)] bg-background p-8 max-[640px]:p-4">
                    <h3 class="m-0 text-title font-semibold text-foreground">{{ projectName }}</h3>
                    <p v-if="recipientName" class="m-0 mt-1 mb-6 text-small text-ink-2">
                      {{ recipientName }}
                    </p>

                    <p v-if="quote.intro" class="mt-4 mb-4 whitespace-pre-line text-small text-foreground">
                      {{ quote.intro }}
                    </p>

                    <QuoteItemList :quote="quote" />

                    <div
                      v-for="(row, index) in summaryRows(quote)"
                      :key="`${row.label}-${index}`"
                      class="flex gap-2 py-2"
                      :class="row.last ? 'mt-2 border-t border-foreground pt-4 font-semibold' : 'text-small'"
                    >
                      <span class="flex-1" :class="{ 'text-title': row.last }">
                        {{ row.rate === undefined ? $t(row.label) : $t('quotes.vat', { rate: formatPercent(row.rate) }) }}
                      </span>
                      <span class="w-[120px] flex-none text-right tabular-nums" :class="{ 'text-title': row.last }">
                        {{ row.value }}
                      </span>
                    </div>

                    <p v-if="quote.vatMode === 'small_business'" class="mt-2 text-small text-ink-2">
                      {{ quote.vatNote }}
                    </p>

                    <p v-if="quote.outro" class="mt-4 whitespace-pre-line text-small text-foreground">
                      {{ quote.outro }}
                    </p>
                  </div>
                </div>

                <StoredSheetPane v-else :url="`/angebote/${quote.id}/vorschau`" />
              </section>
            </div>

            <div class="flex min-w-0 flex-col gap-4">
              <section class="surface-card rounded-[var(--r-lg)] p-6 max-[640px]:p-4">
                <h2 class="m-0 mb-4 text-body font-semibold text-foreground">{{ $t('documentLayout.history') }}</h2>
                <DocumentTimeline :entries="orderedTimeline">
                  <template #default="{ entry }">
                    <details v-if="entry.id === 'views'" class="mt-2">
                      <summary class="cursor-pointer text-small text-ink-2">{{ $t('documentViews.title') }}</summary>
                      <DocumentViews :views="views" />
                    </details>
                    <section v-else-if="entry.id === 'accepted' && acceptances.length" class="mt-2">
                      <h3 class="m-0 text-small font-semibold text-foreground">{{ $t('quotes.acceptance') }}</h3>
                      <ul class="m-0 mt-2 flex list-none flex-col gap-2 p-0 text-small">
                        <li
                          v-for="acceptance in acceptances"
                          :key="acceptance.at"
                          class="border-b border-border pb-2 last:border-b-0"
                        >
                          <div class="flex flex-wrap gap-2">
                            <span class="font-semibold">{{ when(acceptance.at) }}</span>
                            <span v-if="acceptance.signature">{{ acceptance.signature }}</span>
                          </div>
                          <div class="text-ink-2">
                            {{ acceptance.number }}, {{ $t(`quotes.acceptanceVia.${acceptance.via}`) }}
                          </div>
                          <div v-if="acceptance.ip" class="text-ink-2">{{ acceptance.ip }}</div>
                          <div v-if="acceptance.userAgent" class="break-all text-ink-2">{{ acceptance.userAgent }}</div>
                        </li>
                      </ul>
                    </section>
                  </template>
                </DocumentTimeline>
              </section>

              <section
                v-if="rateOffer || paymentPlan"
                class="surface-card rounded-[var(--r-lg)] p-6 max-[640px]:p-4"
              >
                <header class="mb-4 flex items-center justify-between gap-2">
                  <h2 class="m-0 text-body font-semibold text-foreground">{{ $t('quotes.payment') }}</h2>
                  <PaymentPlanDialog
                    v-if="canManagePaymentPlan && paymentPlan && !paymentPlan.settledOn"
                    :plan="paymentPlan"
                  />
                </header>

                <div class="flex items-baseline justify-between gap-4 tabular-nums">
                  <span class="text-small text-ink-2">{{ $t('quotes.total') }}</span>
                  <span class="text-title font-semibold text-foreground">{{ formatEuros(gross) }}</span>
                </div>

                <div v-if="rateOffer" class="mt-4">
                  <ChooseQuoteDialog
                    v-if="rateChoice"
                    :project-id="projectId"
                    :offers="rateChoice.offers"
                    :installments="rateChoice.installments"
                  />
                  <AddRatesButton v-else :project-id="projectId" :offer="rateOffer" />
                </div>

                <ul
                  v-if="paymentPlan && paymentPlan.installments.length"
                  class="m-0 mt-4 flex list-none flex-col p-0 text-small tabular-nums"
                >
                  <li
                    v-for="installment in paymentPlan.installments"
                    :key="installment.id"
                    class="flex flex-wrap items-center gap-2 border-t border-rule py-2 first:border-t-0"
                  >
                    <div class="min-w-0 flex-1">
                      <span class="block font-semibold text-foreground">{{ installment.label }}</span>
                      <span class="block text-ink-2">{{ shortDate(installment.dueOn) }}</span>
                    </div>
                    <Chip
                      v-if="installment.invoiceId && installment.status !== 'cancelled'"
                      :tone="INVOICE_CHIP[installment.invoiceStatus!]"
                    >
                      {{ installment.invoiceStatusLabel }}
                    </Chip>
                    <Chip v-else :tone="RATE_CHIP[installment.status] ?? 'neutral'">
                      {{ installment.statusLabel }}
                    </Chip>
                    <span class="font-semibold text-foreground">{{ formatEuros(installment.amount) }}</span>
                    <InstallmentPaidDialog
                      v-if="canManagePaymentPlan && !installment.invoiceId && installment.status !== 'cancelled' && installment.remaining > 0"
                      :installment-id="installment.id"
                      :subject="installment.label"
                      :remaining="installment.remaining"
                    />
                  </li>
                </ul>

                <ul v-if="creditNotes.length" class="m-0 mt-2 flex list-none flex-col p-0 text-small text-ink-2 tabular-nums">
                  <li
                    v-for="note in creditNotes"
                    :key="note.note.id"
                    class="flex items-center gap-2 border-t border-rule py-2"
                  >
                    <span class="flex-none">{{ dayWithWeekday(note.note.issuedOn) }}</span>
                    <a
                      v-if="note.note.hasDocument"
                      class="min-w-0 flex-1 truncate text-ring no-underline hover:underline"
                      :href="`/rechnungen/${note.invoiceId}/gutschrift/${note.note.id}`"
                      target="_blank"
                    >
                      {{ $t('payments.creditNoteRow', { number: note.note.number }) }}
                    </a>
                    <span v-else class="min-w-0 flex-1 truncate">
                      {{ $t('payments.creditNoteRow', { number: note.note.number }) }}
                    </span>
                    <span class="flex-none">−{{ formatEuros(note.note.amount) }}</span>
                  </li>
                </ul>
              </section>
            </div>
          </div>
        </div>
      </div>

      <QuoteExtendSlideOver
        v-if="canExtend"
        v-model:open="extending"
        :quote="quote"
        :recipient-name="recipientName"
        :return-focus-to="() => extendButton?.$el"
      />

      <Dialog v-if="canManageQuotes" v-model:open="packaging">
        <DialogContent class="max-w-[420px]">
          <DialogHeader>
            <DialogTitle>{{ $t('quotes.saveAsPackage') }}</DialogTitle>
          </DialogHeader>
          <DialogBody>
            <form :id="`as-package-${quote.id}`" class="flex flex-col gap-2" @submit.prevent="saveAsPackage">
              <Label :for="`package-name-${quote.id}`">{{ $t('quotes.packageName') }}</Label>
              <Input :id="`package-name-${quote.id}`" v-model="packageForm.name" type="text" required />
              <p v-if="packageForm.errors.name" class="text-small text-destructive">{{ packageForm.errors.name }}</p>
            </form>
          </DialogBody>
          <DialogFooter>
            <Button class="ml-auto" type="submit" :form="`as-package-${quote.id}`" :disabled="packageForm.processing">
              {{ $t('common.save') }}
            </Button>
            <DialogClose as-child>
              <Button variant="ghost" type="button">{{ $t('common.cancel') }}</Button>
            </DialogClose>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </Page>
  </AdminLayout>
</template>
