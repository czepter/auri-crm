import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Automations from './Automations.vue'

const meta = {
  title: 'Bildschirme/Einstellungen/Automatisierungen',
  component: Automations,
  parameters: { layout: 'fullscreen', url: '/workflows' },
  args: {
    timezone: 'Europe/Berlin',
    workflows: [
      { id: 'wf1', name: 'Anfrage', mode: 'draft', stopped: null, resettable: true, update: { current: { schema_version: 1, nodes: [{ id: 'e', type: 'end', params: {} }] }, standard: { schema_version: 1, nodes: [{ id: 'n', type: 'action', params: { kind: 'note', text: 'Anfrage prüfen' }, next: 'e' }, { id: 'e', type: 'end', params: {} }] }, liveVersion: 1, draftVersion: null, nextVersion: 2 }, revision: null, draftVersion: null, nextVersion: 2, lastRun: { at: '2026-09-04T07:00:00+02:00', failed: true, status: 'failed', case: 'c1' } },
      { id: 'wf2', name: 'Galerie', mode: 'off', stopped: null, resettable: false, update: null, revision: 'r1', draftVersion: 1, nextVersion: 1, lastRun: null },
    ],
    workflowsPaused: false,
    notSent: [],
    careMails: { basis: 'opt_in', notice: null, defaultNotice: 'Wir nutzen deine E-Mail-Adresse, um dir gelegentlich zu Jahrestagen zu gratulieren.' },
    canManageWorkflows: true,
    autoSend: false,
  },
} satisfies Meta<typeof Automations>

export default meta
type Story = StoryObj<typeof meta>

export const Eingerichtet: Story = {}

/** Alle Workflows pausiert. */
export const Pausiert: Story = { args: { workflowsPaused: true } }

/** Ein Studio ohne Workflows. */
export const Leer: Story = { args: { workflows: [] } }
