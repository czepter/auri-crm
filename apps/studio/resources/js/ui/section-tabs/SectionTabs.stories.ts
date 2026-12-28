import type { Meta, StoryObj } from '@storybook/vue3-vite'
import { ref } from 'vue'
import { SectionTabs } from '.'

const tabs = [
  { key: 'overview', label: 'Überblick' },
  { key: 'shoots', label: 'Termine', count: 1 },
  { key: 'documents', label: 'Unterlagen', count: 4 },
  { key: 'messages', label: 'Nachrichten' },
  { key: 'galleries', label: 'Galerien', count: 1 },
  { key: 'tasks', label: 'Aufgaben', count: 2 },
  { key: 'history', label: 'Verlauf' },
]

const meta = {
  title: 'Navigation/SectionTabs',
  component: SectionTabs,
  parameters: { layout: 'padded' },
  args: { tabs },
} satisfies Meta<typeof SectionTabs>

export default meta
type Story = StoryObj<typeof meta>

export const Unterstrichen: Story = {
  render: (args) => ({
    components: { SectionTabs },
    setup() {
      const active = ref('overview')
      return { active, args }
    },
    template: `
      <div class="max-w-[760px] p-4">
        <SectionTabs v-model="active" :tabs="args.tabs" aria-label="Projektbereiche" />
      </div>
    `,
  }),
}
