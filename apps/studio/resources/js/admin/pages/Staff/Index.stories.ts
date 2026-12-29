import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Index from './Index.vue'

const capabilities = [
  { value: 'manage_leads', label: 'Anfragen verwalten' },
  { value: 'view_all_cases', label: 'Alle Aufträge einsehen' },
  { value: 'book_project', label: 'Aufträge buchen' },
  { value: 'manage_staff', label: 'Team verwalten' },
]

const roles = [
  { value: 'admin', label: 'Admin', capabilities: capabilities.map((c) => c.value) },
  { value: 'manager', label: 'Manager', capabilities: ['manage_leads', 'view_all_cases'] },
  { value: 'contributor', label: 'Mitwirkender', capabilities: ['manage_leads'] },
  { value: 'reader', label: 'Leser', capabilities: ['view_all_cases'] },
]

const christian = {
  id: 'u1',
  isSelf: true,
  name: 'Christian Zepter',
  email: 'christian@atelier-nordlicht.de',
  role: 'admin',
  roleLabel: 'Admin',
  mfaConfirmed: true,
  transferable: false,
  canChangeRole: false,
}

const meta = {
  title: 'Bildschirme/Team',
  component: Index,
  parameters: { layout: 'fullscreen', url: '/team' },
  args: {
    staff: [
      christian,
      {
        id: 'u2',
        isSelf: false,
        name: 'Marie Ohlsen',
        email: 'marie@atelier-nordlicht.de',
        role: 'contributor',
        roleLabel: 'Mitwirkender',
        mfaConfirmed: false,
        transferable: true,
        canChangeRole: true,
      },
    ],
    invitations: [
      {
        id: 'i1',
        email: 'jonas@atelier-nordlicht.de',
        name: 'Jonas Reincke',
        roleLabel: 'Mitwirkender',
        expiresOn: '19.09.2026',
        deliveryFailed: false,
      },
    ],
    roles,
    capabilities,
  },
} satisfies Meta<typeof Index>

export default meta
type Story = StoryObj<typeof meta>

/** Zwei Fotografen und eine offene Einladung. */
export const Besetzt: Story = {}

/** Das Studio besteht aus einer Person: eine Zeile, keine Einladung. */
export const EinePerson: Story = {
  parameters: { page: { soloStudio: true } },
  args: { staff: [christian], invitations: [] },
}

/** Die Mail ging nicht raus: die Einladung bleibt, mit Meldung und Link. */
export const NichtZugestellt: Story = {
  args: {
    invitations: [
      {
        id: 'i1',
        email: 'jonas@atelier-nordlicht.de',
        name: 'Jonas Reincke',
        roleLabel: 'Mitwirkender',
        expiresOn: '19.09.2026',
        deliveryFailed: true,
      },
    ],
  },
}
