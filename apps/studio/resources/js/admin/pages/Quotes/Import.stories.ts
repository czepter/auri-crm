import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Import from './Import.vue'

const meta = { title: 'Bildschirme/Angebote/Angebot hochladen', component: Import, parameters: { layout: 'fullscreen' } } satisfies Meta<typeof Import>

export default meta
type Story = StoryObj<typeof meta>

export const Empty: Story = { args: { quote: null, project: null } }

export const Edit: Story = {
  args: {
    quote: {
      id: 'quote-1',
      number: 'A-2019-07',
      sentOn: '2019-06-21',
      validUntil: '2019-07-21',
      status: 'accepted',
      acceptedOn: '2019-06-28',
      mode: 'total',
      total: 119_000,
      rate: 1900,
      vat: 19_000,
      vatEdited: false,
      discountType: null,
      discountValue: null,
      items: [],
      fileName: 'Angebot A-2019-07.pdf',
    },
    project: { id: 'case-1', name: 'Hochzeit Berger', contactName: 'Katrin Brandt', contactErased: false, isBooked: true, galleryDefaults: { downloads: null, lists: null, comments: null } },
  },
}
