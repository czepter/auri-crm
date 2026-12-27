<script setup lang="ts">
import { computed, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import SendByMailView from '@/admin/components/templates/SendByMailView.vue'
import QuoteCard from '@/admin/components/quote/QuoteCard.vue'
import { AlertDialog, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/ui/alert-dialog'
import { Button } from '@/ui/button'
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
    sentOn?: string | null
  }
  sendToken?: string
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
const sending = ref(false)
const confirmingResend = ref(false)
const pending = ref<{ subject: string; message: EditorDocument } | null>(null)
const resendError = computed(() => (usePage().props.errors as Record<string, string> | undefined)?.resend ?? null)

function cancel() {
  router.visit('/rechnungen')
}

function postSend(payload: { subject: string; message: EditorDocument }, resend: boolean) {
  if (sending.value) return
  sending.value = true
  confirmingResend.value = false
  router.post(
    `/rechnungen/${props.invoiceId}/versenden`,
    {
      subject: payload.subject,
      message: toPlainText(payload.message),
      resend,
      send_token: props.sendToken,
    },
    { onFinish: () => (sending.value = false) },
  )
}

function send(payload: { subject: string; message: EditorDocument }) {
  if (sending.value) return
  if (props.invoice.sentOn) {
    pending.value = payload
    confirmingResend.value = true
    return
  }
  postSend(payload, false)
}

function confirmResend() {
  if (!pending.value) return
  postSend(pending.value, true)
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
    :processing="sending"
    :blocked="pdfMissing"
    :reason="blocker"
    :save-as="occasion ? { occasion, invoice: invoiceId } : undefined"
    @cancel="cancel"
    @send="send"
  >
    <template #document>
      <p v-if="invoice.sentOn" role="status" class="m-0 rounded-md bg-[var(--due-bg)] p-4 text-small text-foreground">
        {{ $t('invoicesSend.alreadySent', { date: invoice.sentOn }) }}
      </p>
      <p v-if="resendError" role="alert" class="m-0 text-small text-destructive">{{ resendError }}</p>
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

  <AlertDialog v-model:open="confirmingResend">
    <AlertDialogContent>
      <AlertDialogHeader>
        <AlertDialogTitle>{{ $t('invoicesSend.resendTitle') }}</AlertDialogTitle>
        <AlertDialogDescription class="[overflow-wrap:anywhere]">
          {{ $t('invoicesSend.resendConfirm', { number: invoice.number, date: invoice.sentOn }) }}
        </AlertDialogDescription>
      </AlertDialogHeader>
      <AlertDialogFooter>
        <Button type="button" :disabled="sending" @click="confirmResend">{{ $t('invoicesSend.resendSubmit') }}</Button>
        <AlertDialogCancel>{{ $t('common.cancel') }}</AlertDialogCancel>
      </AlertDialogFooter>
    </AlertDialogContent>
  </AlertDialog>
</template>
