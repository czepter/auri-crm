import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Import from './Import.vue'

const meta = {
  title: 'Bildschirme/Pakete/Import',
  component: Import,
  parameters: { layout: 'fullscreen', url: '/pakete/import' },
} satisfies Meta<typeof Import>

export default meta
type Story = StoryObj<typeof meta>

export const Leer: Story = {}
