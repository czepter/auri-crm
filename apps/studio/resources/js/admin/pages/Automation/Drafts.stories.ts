import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Drafts from './Drafts.vue'

const draft = {
  id: 'wd-1',
  source: 'workflow' as const,
  workflow: 'Anfrage',
  channel: 'mail',
  subject: 'Dein Termin am 12.09.2026',
  body: 'Hallo Anna,\n\nder 12.09.2026 ist bei uns noch frei. Soll ich dir ein Angebot für eure Hochzeit schicken?\n\nHerzliche Grüße\nNordlicht Fotografie',
  to: 'Anna Meier',
  addresses: 'Anna Meier <anna@example.de>',
  caseName: 'Hochzeit Anna Meier',
  caseHref: '/anfragen/c-1',
  createdAt: '2026-12-19T09:00:00+01:00',
  stale: null,
  missing: [],
  aiUsed: false,
  aiNotice: null,
}

const meta = {
  title: 'Bildschirme/Posteingang/Entwürfe',
  component: Drafts,
  parameters: { layout: 'fullscreen', url: '/posteingang/entwuerfe' },
  args: {
    drafts: [draft, { ...draft, id: 'wd-2', workflow: 'Zahlungen', to: 'Lea Brandt', caseName: 'Familie Brandt', stale: 'Kunde hat geantwortet' }],
    openId: null,
    workflowsOn: true,
    nextStep: null,
    aiActive: false,
  },
} satisfies Meta<typeof Drafts>

export default meta
type Story = StoryObj<typeof meta>

export const Liste: Story = {}
export const Veraltet: Story = { args: { openId: 'wd-2' } }
export const Leer: Story = { args: { drafts: [], nextStep: { workflow: 'Anfrage', caseName: 'Jonas Kern', at: '2026-12-29T09:00:00+01:00' } } }
export const WorkflowsAus: Story = { args: { drafts: [], workflowsOn: false } }
export const MitKi: Story = { args: { aiActive: true, drafts: [{ ...draft, aiUsed: true }] } }
export const KiVerworfen: Story = { args: { aiActive: true, drafts: [{ ...draft, aiNotice: 'KI-Text verworfen, Vorlagentext verwendet' }] } }
