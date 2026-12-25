<script setup lang="ts">
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import SendByMailView from '@/admin/components/templates/SendByMailView.vue'
import QuoteCard from '@/admin/components/quote/QuoteCard.vue'
import { toPlainText } from '@/admin/documents/blocks/serialize'
import type { EditorDocument } from '@/admin/documents/blocks/types'
import { formatEuros } from '@/lib/money'

const props = defineProps<{
  invoiceId: string
  invoice: {
    number: string
    date: string | null
    amount: number
    statusLabel: string
  }
  recipients: { name: string; email: string }[]
  subject: string
  message: string
  mailHtml: string
  mailTemplates?: App.Documents.Data.MailTemplateData[]
  mergeFields?: { path: string; sample: string }[]
  shootKinds?: string[]
  occasion?: string
  pdfMissing?: boolean
  blocker?: string | null
}>()

const message: EditorDocument = {
  blocks: props.message.split('\n\n').map((text) => ({ type: 'paragraph', data: { text } })),
}

const cardOpen = ref(true)

function cancel() {
  router.visit('/rechnungen')
}

function send({ subject, message }: { subject: string; message: EditorDocument }) {
  router.post(`/rechnungen/${props.invoiceId}/versenden`, { subject, message: toPlainText(message) })
}
</script>

<template>
  <SendByMailView
    :recipients="recipients"
    :subject="subject"
    :message="message"
    :mail-html="mailHtml"
    :templates="mailTemplates"
    :merge-fields="mergeFields"
    :shoot-kinds="shootKinds"
    :blocked="pdfMissing"
    :reason="blocker"
    :save-as="occasion ? { occasion, invoice: invoiceId } : undefined"
    @cancel="cancel"
    @send="send"
  >
    <template #document>
      <QuoteCard
        v-model:open="cardOpen"
        :title="`${$t('payments.invoice')} ${invoice.number}`"
        :summary="formatEuros(invoice.amount)"
      >
        <dl class="m-0 grid grid-cols-[120px_1fr] gap-x-4 gap-y-2 text-small">
          <dt class="text-ink-2">{{ $t('payments.invoiceDate') }}</dt>
          <dd class="m-0">{{ invoice.date }}</dd>
          <dt class="text-ink-2">{{ $t('payments.invoiceAmount') }}</dt>
          <dd class="m-0 tabular-nums">{{ formatEuros(invoice.amount) }}</dd>
          <dt class="text-ink-2">{{ $t('payments.status') }}</dt>
          <dd class="m-0">{{ invoice.statusLabel }}</dd>
        </dl>
      </QuoteCard>
      <p v-if="pdfMissing" class="m-0 text-small text-destructive">{{ $t('payments.pdfUnavailable') }}</p>
    </template>
  </SendByMailView>
</template>
