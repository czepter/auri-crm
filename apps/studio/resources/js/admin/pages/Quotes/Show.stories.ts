import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Show from './Show.vue'
import { catalogItems, catalogPackages, contacts, leadQuote, quote, quoteItem, quoteOf } from '../__stories__/fixtures'

const meta = {
  title: 'Bildschirme/Angebote/Detail',
  component: Show,
  parameters: { layout: 'fullscreen', url: '/angebote/q-brandt' },
  args: {
    projectId: 'p-brandt',
    projectName: 'Hochzeit Brandt',
    projectIsBooked: false,
    canManageQuotes: true,
    canManagePaymentPlan: true,
    quotes: [leadQuote],
    packages: catalogPackages,
    catalogItems,
    contacts,
    canManageCatalog: true,
    paymentPlan: null,
    recipientName: 'Katrin Brandt',
    views: [],
    plannedReminder: null,
    acceptances: [],
    timeline: [
      { kind: 'followUp', on: null, detail: null, amount: null, count: null, href: '/angebote/q-brandt/nachfassen', next: true, id: null },
      { kind: 'sent', on: '2026-11-16T10:00:00+01:00', detail: 'per E-Mail', amount: null, count: null, href: null, next: false, id: null },
      { kind: 'created', on: '2026-11-15T10:00:00+01:00', detail: null, amount: null, count: null, href: null, next: false, id: null },
    ],
    vatSettings: { mode: 'exempt', rate: 0, note: null },
  },
} satisfies Meta<typeof Show>

const choiceQuote = (status: string, statusLabel: string, picked: boolean) => quoteOf({
  id: 'q-brandt',
  number: '2026-0042',
  status,
  statusLabel,
  pricingMode: 'choice',
  sentAt: '2026-11-16T10:00:00+01:00',
  net: picked ? 84000 : 95000,
  items: [
    quoteItem({ id: 'qi-c1', title: 'Standesamt', description: 'zwei Stunden', lineTotal: 60000 }),
    quoteItem({ id: 'qi-c2', title: 'Getting Ready', lineTotal: 35000, selectable: true, selected: !picked }),
    quoteItem({ id: 'qi-c3', title: 'Hochzeitsfilm', lineTotal: 190000, selectable: true, selected: false }),
    quoteItem({ id: 'qi-c4', title: 'Fotobox', lineTotal: 24000, selectable: true, selected: picked }),
  ],
})

export default meta
type Story = StoryObj<typeof meta>

/** Versendet, noch nicht angenommen. */
export const Versendet: Story = {}

/** Angenommen, der Auftrag ist gebucht. */
export const Angenommen: Story = {
  args: {
    quotes: [quote],
    projectIsBooked: true,
    timeline: [
      { kind: 'accepted', on: '2026-11-18T09:12:00+01:00', detail: null, amount: null, count: null, href: null, next: false, id: 'accepted' },
      { kind: 'sent', on: '2026-11-16T10:00:00+01:00', detail: 'per E-Mail', amount: null, count: null, href: null, next: false, id: null },
    ],
    acceptances: [
      { at: '2026-11-18T09:12:00+01:00', ip: null, userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)', signature: 'Katrin Brandt', number: 'AN-2026-12', revision: 1, via: 'deep_link' },
    ],
  },
}

/** Entwurf: gleicher Kopf wie auf der Anlegeseite. */
export const Entwurf: Story = {
  args: { quotes: [{ ...leadQuote, status: 'draft', statusLabel: 'Entwurf' }] },
}

/** Auswahl, versendet: wählbare und vorausgewählte Positionen. */
export const AuswahlVersendet: Story = {
  args: { quotes: [choiceQuote('sent', 'Versendet', false)] },
}

/** Auswahl, angenommen mit anderer Auswahl als vorausgewählt. */
export const AuswahlAngenommen: Story = {
  args: { ...Angenommen.args, projectIsBooked: true, quotes: [choiceQuote('accepted', 'Angenommen', true)] },
}
