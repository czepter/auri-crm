import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Import from './Import.vue'

const meta = { title: 'Bildschirme/Rechnungen/Rechnung hochladen', component: Import, parameters: { layout: 'fullscreen' } } satisfies Meta<typeof Import>

export default meta
type Story = StoryObj<typeof meta>

export const Empty: Story = { args: { invoice: null, project: null, contact: null } }

export const Edit: Story = {
  args: {
    invoice: {
      id: 'inv-1',
      number: '2019-0114',
      issuedOn: '2019-06-21',
      dueOn: '2019-07-05',
      mode: 'total',
      total: 119_000,
      rate: 1900,
      vat: 19_000,
      vatEdited: false,
      discountType: null,
      discountValue: null,
      items: [],
      payments: [{ amount: 50_000, paidOn: '2019-07-02' }],
      fileName: 'Rechnung 2019-0114.pdf',
    },
    project: null,
    contact: { id: 'c-1', name: 'Katrin Brandt', email: null, phone: null, projectCount: 1 },
  },
}
