import { describe, expect, it } from 'vitest'
import { contractStand, invoiceStand, quoteStand } from './documentState'

const t = (key: string, _named?: Record<string, unknown>, plural?: number) => (plural === undefined ? key : `${key}:${plural}`)
const today = new Date(2026, 11, 8)
const row = { status: 'open', dueOn: '2026-12-22', settledOn: null, cancelledOn: null, overdueDays: null }

describe('quoteStand', () => {
  it('counts the days left on a sent quote and turns destructive once the date has passed', () => {
    expect(quoteStand({ status: 'sent', validUntil: '2026-12-18', acceptedAt: null, acceptedVia: null }, t, today))
      .toEqual({ text: 'documentState.quoteWaiting · documentState.validUntil · documentState.daysLeft:10', tone: 'default' })
    expect(quoteStand({ status: 'sent', validUntil: '2026-12-07', acceptedAt: null, acceptedVia: null }, t, today))
      .toEqual({ text: 'documentState.expiredSince', tone: 'danger' })
    expect(quoteStand({ status: 'expired', validUntil: null, acceptedAt: null, acceptedVia: null }, t, today)?.text).toBe('documentState.expired')
  })
})

describe('quoteStand on an accepted quote', () => {
  it('says whose yes it was, and nothing where that is unknown', () => {
    const text = (acceptedVia: string | null) => quoteStand({ status: 'accepted', validUntil: null, acceptedAt: '2026-12-01T10:00:00Z', acceptedVia }, t, today)?.text

    expect(text('staff')).toBe('documentState.acceptedByStudio')
    expect(['deep_link', 'sign_in', 'share_link'].map(text)).toEqual(Array(3).fill('documentState.acceptedByClient'))
    expect([text('api'), text(null)]).toEqual(Array(2).fill('documentState.accepted'))
  })
})

describe('invoiceStand', () => {
  it('is relative while open and names the overdue days once late', () => {
    expect(invoiceStand(row, t, today)).toEqual({ text: 'documentState.dueOn · documentState.daysIn:14', tone: 'default' })
    expect(invoiceStand({ ...row, status: 'overdue', dueOn: '2026-11-25', overdueDays: 13 }, t, today))
      .toEqual({ text: 'documentState.dueOn · invoicesOverview.overdueDays:13', tone: 'danger' })
  })

  it('tells paid on time from paid late and falls back without a date', () => {
    const paid = { ...row, status: 'paid', dueOn: '2026-12-01' }

    expect(invoiceStand({ ...paid, settledOn: '2026-11-24' }, t, today)).toEqual({ text: 'documentState.paidOnTime', tone: 'default' })
    expect(invoiceStand({ ...paid, settledOn: '2026-12-04' }, t, today)).toEqual({ text: 'documentState.paidLate:3', tone: 'default' })
    expect(invoiceStand(paid, t, today).text).toBe('invoicesOverview.paid')
  })
})

describe('contractStand', () => {
  const signers = [{ signedAt: '2026-12-07T10:00:00Z' }, { signedAt: null }]

  it('counts the open signatures and the deadline', () => {
    expect(contractStand({ status: 'sent', signers, signDeadlineOn: '2026-12-12' }, t, today).text)
      .toBe('documentState.awaitingSignatures:2 · documentState.until · documentState.daysLeft:4')
    expect(contractStand({ status: 'sent', signers, signDeadlineOn: '2026-12-06' }, t, today).tone).toBe('danger')
    expect(contractStand({ status: 'draft', signers, signDeadlineOn: null }, t, today).text).toBe('documentState.contractDraft:2')
  })
})
