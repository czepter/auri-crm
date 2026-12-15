import type { Meta, StoryObj } from '@storybook/vue3-vite'
import BusinessDataGate from './BusinessDataGate.vue'
import { studioSettings as settings } from '../../__stories__/fixtures'
import { settings as portalSettings } from '../Portal.stories'

const meta = {
  title: 'Bildschirme/Einstellungen/Gate Geschäftsdaten',
  component: BusinessDataGate,
  parameters: { layout: 'fullscreen', url: '/angebote/neu' },
  args: {
    open: true,
    settings,
    portalSettings,
    legalTemplates: [{ family: 'fam-widerruf-0000000000', name: 'Widerrufsbelehrung', updatedAt: '2026-06-12' }],
    missing: ['legal_name', 'widerruf'],
  },
} satisfies Meta<typeof BusinessDataGate>

export default meta
type Story = StoryObj<typeof meta>

/** Was vor dem ersten Angebot fehlt: Impressumsdaten, Umsatzsteuer und Widerrufsbelehrung. */
export const Offen: Story = {}

/** Regelbesteuerung: statt des Hinweistexts steht hier der Satz. */
export const Regelbesteuert: Story = {
  args: { settings: { ...settings, vatMode: 'standard' } },
}

/** Die Widerrufsbelehrung steht schon: die Zeile entfällt. */
export const MitWiderruf: Story = {
  args: { missing: ['legal_name'] },
}
