import { importPayload, type ImportState } from '@/admin/lib/invoiceImport'

export type QuoteImportStatus = 'sent' | 'accepted' | 'expired' | 'superseded'

export type QuoteImportState = Omit<ImportState, 'issuedOn' | 'dueOn' | 'paid' | 'paidOn' | 'payments'> & {
  caseId: string | undefined
  sentOn: string
  validUntil: string
  status: QuoteImportStatus
  acceptedOn: string
}

/** The amounts are the invoice import's; a quote has no due date and no payments. */
export function quoteImportPayload(state: QuoteImportState) {
  const { caseId, sentOn, validUntil, status, acceptedOn, ...amounts } = state
  const { issued_on: _issued, due_on: _due, ...body } = importPayload({ ...amounts, issuedOn: sentOn, dueOn: '', paid: 'open', paidOn: '', payments: [] })

  return {
    ...body,
    case_id: caseId,
    sent_on: sentOn || null,
    valid_until: validUntil || null,
    status,
    accepted_on: status === 'accepted' ? acceptedOn || null : null,
  }
}
