<script setup lang="ts">
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { EllipsisVertical } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import Page from '@/ui/page/Page.vue'
import PageHead from '@/ui/page/PageHead.vue'
import Chip from '@/ui/page/Chip.vue'
import { Button } from '@/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/ui/dropdown-menu'
import DocumentLayout from '@/admin/components/document/DocumentLayout.vue'
import ImportDeleteDialog from '@/admin/components/document/ImportDeleteDialog.vue'
import { dayWithWeekday } from '@/admin/lib/dates'
import { quoteStand } from '@/admin/lib/documentState'
import { quoteTitle, quoteTone } from '@/admin/lib/quoteDisplay'
import { pickOriginalFile } from '@/admin/lib/invoiceFile'
import { grossTotal } from '@/admin/lib/quoteSummary'
import { formatEuros, formatPercent } from '@/lib/money'

const props = defineProps<{
  quote: App.Quotes.Data.QuoteData
  projectId: string
  projectName: string
  projectIsBooked: boolean
  recipientName: string | null
  canManageImport: boolean
}>()

const { t } = useI18n()

const stand = computed(() => quoteStand(props.quote, t))
const gross = computed(() => grossTotal(props.quote))

const deleting = ref<InstanceType<typeof ImportDeleteDialog>['$props']['modelValue']>(null)
const removeImport = () => {
  deleting.value = { url: `/angebote/${props.quote.id}/hochgeladen`, kind: 'quote', number: props.quote.number ?? '', hasFile: Boolean(props.quote.fileName) }
}
</script>

<template>
  <Page data-tokens wide>
    <div class="min-w-0 flex-1">
      <PageHead :title="quoteTitle(quote, t)" :kicker="recipientName ?? projectName">
        <template #title>
          <span class="block min-w-0 [overflow-wrap:anywhere]">{{ quoteTitle(quote, t) }}</span>
        </template>
        <Chip :tone="quoteTone(quote.status)">{{ quote.statusLabel }}</Chip>
        <div class="ml-auto flex flex-wrap items-center gap-2">
          <Button :as="Link" :variant="quote.status === 'accepted' ? 'default' : 'outline'" :href="`/auftraege/${projectId}`">
            {{ projectIsBooked ? $t('quotes.toProject') : $t('quotes.toLead') }}
          </Button>
          <template v-if="canManageImport">
            <Button v-if="quote.fileName" as="a" variant="outline" :href="`/angebote/${quote.id}/pdf`" target="_blank">{{ $t('uploads.download') }}</Button>
            <Button v-else variant="outline" type="button" @click="pickOriginalFile(`/angebote/${quote.id}/datei`, $t('uploads.tooLarge'))">{{ $t('uploads.upload') }}</Button>
            <Button :as="Link" variant="outline" :href="`/angebote/${quote.id}/bearbeiten`">{{ $t('common.edit') }}</Button>
            <DropdownMenu>
              <DropdownMenuTrigger as-child>
                <Button variant="ghost" size="icon" type="button" class="hover:bg-sunk-2" :aria-label="$t('project.more')" :title="$t('project.more')">
                  <EllipsisVertical />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end">
                <DropdownMenuItem class="text-destructive" @select="removeImport">{{ $t('common.delete') }}</DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
          </template>
        </div>
      </PageHead>

      <div class="px-6 pt-6">
        <DocumentLayout :stand="stand">
          <section class="surface-card p-8 max-[640px]:p-4">
            <div class="flex items-start justify-between gap-6">
              <div class="min-w-0 flex-1 [overflow-wrap:anywhere]">
                <div class="text-small text-ink-2">{{ $t('invoiceDetail.recipient') }}</div>
                <div class="font-semibold">{{ recipientName ?? projectName }}</div>
                <Link class="text-small text-ink-2" :href="`/auftraege/${projectId}`">{{ projectName }}</Link>
              </div>
              <div class="min-w-0 max-w-[50%] text-right text-small text-ink-2 [overflow-wrap:anywhere]">
                <div class="text-title font-semibold text-foreground">{{ quote.number }}</div>
                <div v-if="quote.sentAt">{{ dayWithWeekday(quote.sentAt) }}</div>
                <div v-if="quote.validUntil">{{ $t('quotes.validUntil') }} {{ dayWithWeekday(quote.validUntil) }}</div>
              </div>
            </div>

            <div class="mt-8 overflow-x-auto">
              <table class="w-full border-collapse text-left">
                <thead>
                  <tr class="border-b border-foreground text-small text-ink-2">
                    <th class="pb-2 font-semibold">{{ $t('invoiceDetail.description') }}</th>
                    <th class="pb-2 pl-2 text-right font-semibold max-[640px]:hidden">{{ $t('invoiceDetail.quantity') }}</th>
                    <th class="pb-2 pl-2 text-right font-semibold max-[640px]:hidden">{{ $t('invoiceDetail.unitPrice') }}</th>
                    <th class="pb-2 pl-2 text-right font-semibold">{{ $t('invoiceDetail.net') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="item in quote.items" :key="item.id" class="border-b border-border align-top">
                    <td class="py-2 [overflow-wrap:anywhere]">
                      {{ item.title }}
                      <span v-if="item.description" class="block text-small text-ink-2">{{ item.description }}</span>
                      <span class="hidden text-small text-ink-2 tabular-nums max-[640px]:block">{{ item.quantity }} × {{ formatEuros(item.unitPrice ?? 0) }}</span>
                    </td>
                    <td class="py-2 pl-2 text-right tabular-nums max-[640px]:hidden">{{ item.quantity }}</td>
                    <td class="py-2 pl-2 text-right tabular-nums max-[640px]:hidden">{{ formatEuros(item.unitPrice ?? 0) }}</td>
                    <td class="py-2 pl-2 text-right font-semibold tabular-nums">{{ formatEuros(item.netTotal) }}</td>
                  </tr>
                </tbody>
              </table>
            </div>

            <dl class="mt-6 ml-auto grid w-[320px] max-w-full grid-cols-[1fr_auto] gap-x-6 gap-y-2 tabular-nums max-[640px]:w-full">
              <dt class="text-ink-2">{{ $t('invoiceDetail.net') }}</dt>
              <dd class="m-0 text-right text-ink-2">{{ formatEuros(quote.net) }}</dd>
              <template v-for="line in quote.vatLines" :key="line.rate">
                <dt class="text-ink-2">{{ $t('invoiceDetail.vat', { rate: `${formatPercent(line.rate)} %` }) }}</dt>
                <dd class="m-0 text-right text-ink-2">{{ formatEuros(line.vat) }}</dd>
              </template>
              <dt class="mt-2 border-t border-foreground pt-3 text-title font-semibold">{{ $t('invoiceDetail.gross') }}</dt>
              <dd class="m-0 mt-2 border-t border-foreground pt-3 text-right text-title font-semibold">{{ formatEuros(gross) }}</dd>
            </dl>
          </section>
        </DocumentLayout>
      </div>
    </div>
    <ImportDeleteDialog v-model="deleting" />
  </Page>
</template>
