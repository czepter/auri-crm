import type { Meta, StoryObj } from '@storybook/vue3-vite'
import BookDialog from './BookDialog.vue'

const quotes = [{ id: 'q-1', number: 'AN-2026-0031', gross: 348000 }]

const meta = {
  title: 'Muster/Buchen mit offenem Angebot',
  component: BookDialog,
  args: { open: true, quotes, url: '/auftraege/p-1/buchung', opener: () => null },
} satisfies Meta<typeof BookDialog>

export default meta
type Story = StoryObj<typeof meta>

export const EinAngebot: Story = {}

export const MehrereAngebote: Story = { args: { quotes: [...quotes, { id: 'q-2', number: 'AN-2026-0034', gross: 412000 }] } }
