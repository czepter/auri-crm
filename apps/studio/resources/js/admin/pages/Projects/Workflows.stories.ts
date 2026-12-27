import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Workflows from './Workflows.vue'
import { header } from '../__stories__/fixtures'

const entry = { source: 'workflow' as const, workflow: 'Anfrage', step: 'Danke für deine Anfrage', takenOver: false, kind: 'message', wait: null, channel: 'mail', reasonCode: null, version: 1, draftId: null }

const meta = {
  title: 'Bildschirme/Fall/Workflow-Verlauf',
  component: Workflows,
  parameters: { layout: 'fullscreen', url: `/auftraege/${header.id}/automationen` },
  args: {
    header,
    entries: [
      { ...entry, id: 'l4', at: '2026-12-20T09:02:00+01:00', result: 'sent', reason: 'Freigegeben von Dev Login' },
      { ...entry, id: 'l3', at: '2026-12-20T08:00:00+01:00', result: 'draft', reason: null, draftId: 'wd-1' },
      { ...entry, id: 'l2', at: '2026-12-18T14:08:00+01:00', result: 'stopped', reason: 'Kunde hat geantwortet' },
      { ...entry, id: 'l5', at: '2026-12-17T09:00:00+01:00', result: 'draft', source: 'reminder' as const, workflow: 'Zahlungserinnerung', step: null, reason: null },
      { ...entry, id: 'l6', at: '2026-12-17T08:00:00+01:00', result: 'stopped', step: null, kind: 'relative_date', wait: { kind: 'relative_date', amount: 6, unit: 'months', direction: 'before', anchor: 'shoot_date' }, channel: null, reason: 'Datum fehlt', reasonCode: 'anchor_missing' },
      { ...entry, id: 'l1', at: '2026-12-16T09:00:00+01:00', result: 'skipped', reason: 'Verworfen von Dev Login' },
    ],
    planned: [{ workflow: 'Zahlungen', step: 'Zahlung fällig', wait: null, takenOver: true, at: '2026-12-22T09:00:00+01:00', event: null }, { workflow: 'Buchung', step: null, wait: { kind: 'relative_date', amount: 6, unit: 'months', direction: 'before', anchor: 'shoot_date' }, takenOver: false, at: '2027-02-01T09:00:00+01:00', event: null }],
    workflowsOn: true,
    paused: false,
  },
} satisfies Meta<typeof Workflows>

export default meta
type Story = StoryObj<typeof meta>

export const Verlauf: Story = {}
export const Pausiert: Story = { args: { paused: true } }
export const Leer: Story = { args: { entries: [] } }
export const WorkflowsAus: Story = { args: { entries: [], planned: [], workflowsOn: false } }
