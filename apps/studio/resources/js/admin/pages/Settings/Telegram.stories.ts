import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Telegram from './Telegram.vue'

const meta = {
  title: 'Bildschirme/Einstellungen/Telegram',
  component: Telegram,
  parameters: { layout: 'fullscreen', url: '/einstellungen/telegram' },
  args: {
    enabled: true,
    link: null,
    canEdit: true,
    people: [
      { id: 'u1', name: 'Christian Czepter', roleLabel: 'Admin', username: 'christian', self: true, status: 'connected' },
      { id: 'u2', name: 'Lena Berger', roleLabel: 'Manager', username: null, self: false, status: 'pending' },
      { id: 'u3', name: 'Tom Voigt', roleLabel: 'Mitwirkender', username: null, self: false, status: 'none' },
    ],
    events: [
      { key: 'tasks', on: true, when: 'hourly' },
      { key: 'drafts', on: true, when: 'hourly' },
      { key: 'reply', on: true, when: 'immediate' },
      { key: 'escalation', on: false, when: 'immediate' },
    ],
  },
} satisfies Meta<typeof Telegram>

export default meta
type Story = StoryObj<typeof meta>

export const Inhaber: Story = {}

export const NichtVerknuepft: Story = {
  args: {
    people: [
      { id: 'u1', name: 'Lena Berger', roleLabel: 'Manager', username: null, self: true, status: 'none' },
      { id: 'u2', name: 'Christian Czepter', roleLabel: 'Admin', username: 'christian', self: false, status: 'connected' },
    ],
    canEdit: false,
  },
}

export const NiemandVerknuepft: Story = {
  args: {
    people: [
      { id: 'u1', name: 'Christian Czepter', roleLabel: 'Admin', username: null, self: true, status: 'none' },
      { id: 'u2', name: 'Lena Berger', roleLabel: 'Manager', username: null, self: false, status: 'none' },
    ],
  },
}

export const NichtEingerichtet: Story = { args: { enabled: false } }
