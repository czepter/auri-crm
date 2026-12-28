<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import type { QuoteContact, VatSettings } from '@/admin/components/quote/quotePayload'
import { quoteTone, quoteTitle } from '@/admin/lib/quoteDisplay'
import Chip from '@/ui/page/Chip.vue'
import { ChoiceGroup } from '@/ui/choice-group'
import AdminLayout from '@/admin/layouts/AdminLayout.vue'
import Page from '@/ui/page/Page.vue'
import FormShell from '@/ui/page/FormShell.vue'
import PageHead from '@/ui/page/PageHead.vue'
import { Button } from '@/ui/button'
import DocumentViews from '@/admin/components/DocumentViews.vue'
import QuoteActions from '@/admin/components/quote/QuoteActions.vue'
import ImportedQuote from '@/admin/components/quote/ImportedQuote.vue'
import AddRatesButton from '@/admin/components/payments/AddRatesButton.vue'
import ChooseQuoteDialog from '@/admin/components/payments/ChooseQuoteDialog.vue'
import QuoteWorkspace from '@/admin/components/quote/QuoteWorkspace.vue'
import { useI18n } from 'vue-i18n'
import { shortDate } from '@/portal/lib/dates'
import { formatEuros } from '@/lib/money'
import DocumentLayout from '@/admin/components/document/DocumentLayout.vue'
import DocumentTimeline from '@/admin/components/document/DocumentTimeline.vue'
import { quoteStand } from '@/admin/lib/documentState'
import { grossTotal } from '@/admin/lib/quoteSummary'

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
  timeline: App.Documents.Data.TimelineEntryData[]
  acceptances: App.Quotes.Data.QuoteAcceptanceData[]
  vatSettings: VatSettings
  canManageImport?: boolean
}>()

const { t } = useI18n()

const quote = computed(() => props.quotes[0])
const previewing = ref(false)
const workspace = ref<InstanceType<typeof QuoteWorkspace>>()

const stand = computed(() => quoteStand(quote.value, t))

const gross = computed(() => grossTotal(quote.value))

function when(iso: string) {
  return new Date(iso).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' })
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
      :kicker="recipientName ?? projectName" :kicker-href="`/auftraege/${projectId}`" :title="quoteTitle(quote, t)" :state="workspace?.state ?? 'saved'" wide
    >
      <template #status>
        <Chip :tone="quoteTone(quote.status)">{{ quote.statusLabel }}</Chip>
      </template>

      <template #head>
        <Button v-if="previewing && workspace?.state === 'error'" type="button" variant="ghost" class="underline" @click="workspace.focusFirstError()">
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
          <QuoteActions :project-id="projectId" :quote="quote" :can-manage-quotes="canManageQuotes" />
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

    <Page v-else data-tokens wide>
      <div class="min-w-0 flex-1">
        <PageHead :title="quoteTitle(quote, t)" :kicker="recipientName ?? projectName">
          <div class="ml-auto flex items-center gap-4 max-[640px]:ml-0 max-[640px]:w-full max-[640px]:flex-wrap max-[640px]:gap-y-2">
            <Chip :tone="quoteTone(quote.status)">{{ quote.statusLabel }}</Chip>
            <Button :as="Link" :variant="quote.status === 'accepted' ? 'default' : 'outline'" :href="`/auftraege/${projectId}`">
              {{ projectIsBooked ? $t('quotes.toProject') : $t('quotes.toLead') }}
            </Button>
            <QuoteActions :project-id="projectId" :quote="quote" :can-manage-quotes="canManageQuotes" :primary="false" :duplicate-first="quote.status === 'expired'" />
          </div>
        </PageHead>

        <div class="px-6 pt-6">
          <DocumentLayout :stand="stand" :subject-title="$t('quotes.payment')">
            <QuoteWorkspace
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

            <template #subject>
              <div class="flex items-baseline justify-between gap-4 tabular-nums">
                <span class="text-ink-2">{{ $t('quotes.total') }}</span>
                <span class="text-title font-semibold">{{ formatEuros(gross) }}</span>
              </div>

              <div v-if="rateOffer" class="mt-4">
                <ChooseQuoteDialog v-if="rateChoice" :project-id="projectId" :offers="rateChoice.offers" :installments="rateChoice.installments" />
                <AddRatesButton v-else :project-id="projectId" :offer="rateOffer" />
              </div>

              <ul v-if="paymentPlan" class="m-0 mt-4 flex list-none flex-col gap-2 p-0 text-small tabular-nums">
                <li v-for="installment in paymentPlan.installments" :key="installment.id" class="flex gap-2">
                  <span class="text-ink-2">{{ shortDate(installment.dueOn) }}</span>
                  <span class="min-w-0 flex-1">{{ installment.label }}</span>
                  <span class="font-semibold">{{ formatEuros(installment.amount) }}</span>
                </li>
              </ul>
            </template>

            <template #history>
              <DocumentTimeline :entries="timeline">
                <template #default="{ entry }">
                  <details v-if="entry.id === 'views'" class="mt-2">
                    <summary class="cursor-pointer text-small text-ink-2">{{ $t('documentViews.title') }}</summary>
                    <DocumentViews :views="views" />
                  </details>
                  <section v-else-if="entry.id === 'accepted' && acceptances.length" class="mt-2">
                    <h3 class="m-0 text-small font-semibold">{{ $t('quotes.acceptance') }}</h3>
                    <ul class="m-0 mt-2 flex list-none flex-col gap-2 p-0 text-small">
                      <li v-for="acceptance in acceptances" :key="acceptance.at" class="border-b border-border pb-2 last:border-b-0">
                        <div>
                          <span class="font-semibold">{{ when(acceptance.at) }}</span>
                          <span v-if="acceptance.signature"> · {{ acceptance.signature }}</span>
                        </div>
                        <div class="text-ink-2">{{ $t('quotes.acceptanceVersion', { revision: acceptance.revision, number: acceptance.number }) }} · {{ $t(`quotes.acceptanceVia.${acceptance.via}`) }}</div>
                        <div v-if="acceptance.ip" class="text-ink-2">{{ acceptance.ip }}</div>
                        <div v-if="acceptance.userAgent" class="break-all text-ink-2">{{ acceptance.userAgent }}</div>
                      </li>
                    </ul>
                  </section>
                </template>
              </DocumentTimeline>
            </template>
          </DocumentLayout>
        </div>
      </div>
    </Page>
  </AdminLayout>
</template>
