import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Ai from './Ai.vue'

const models = {
  anthropic: ['claude-sonnet-5-5', 'claude-haiku-5-5'],
  openai: ['gpt-5', 'gpt-5-mini'],
  mistral: ['mistral-large-latest', 'mistral-small-latest'],
}

const connected = {
  enabled: true,
  active: true,
  status: 'connected' as const,
  last4: 'WXYZ',
  config: { provider: 'anthropic' as const, model: 'claude-sonnet-5-5' },
  error: null,
}

const meta = {
  title: 'Bildschirme/Einstellungen/KI',
  component: Ai,
  parameters: { layout: 'fullscreen', url: '/einstellungen/ki' },
  args: { ai: connected, configured: true, canManage: true, models },
} satisfies Meta<typeof Ai>

export default meta
type Story = StoryObj<typeof meta>

export const Verbunden: Story = {}

export const Neu: Story = {
  args: { ai: { enabled: false, active: false, status: 'off', last4: null, config: {}, error: null } },
}

export const Fehler: Story = {
  args: { ai: { ...connected, active: false, status: 'error', error: 'Schlüssel abgelehnt' } },
}

export const NurLesen: Story = { args: { canManage: false } }

export const NichtEingerichtet: Story = { args: { configured: false } }
