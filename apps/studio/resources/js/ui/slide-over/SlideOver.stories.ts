import type { Meta, StoryObj } from '@storybook/vue3-vite'
import { ref } from 'vue'
import { Alert, AlertDescription, AlertTitle } from '@/ui/alert'
import { Button } from '@/ui/button'
import Chip from '@/ui/page/Chip.vue'
import {
  SlideOver,
  SlideOverBody,
  SlideOverClose,
  SlideOverContent,
  SlideOverDescription,
  SlideOverFooter,
  SlideOverHeader,
  SlideOverTitle,
  SlideOverTrigger,
} from '.'

const parts = {
  Alert,
  AlertDescription,
  AlertTitle,
  Button,
  Chip,
  SlideOver,
  SlideOverBody,
  SlideOverClose,
  SlideOverContent,
  SlideOverDescription,
  SlideOverFooter,
  SlideOverHeader,
  SlideOverTitle,
  SlideOverTrigger,
}

const meta = {
  title: 'Überlagerung/SlideOver',
  component: SlideOver,
  parameters: { layout: 'padded' },
} satisfies Meta<typeof SlideOver>

export default meta
type Story = StoryObj<typeof meta>

export const ZahlungErinnern: Story = {
  render: () => ({
    components: parts,
    setup() {
      const open = ref(false)
      return { open }
    },
    template: `
      <div class="p-6">
        <SlideOver v-model:open="open">
          <SlideOverTrigger as-child>
            <Button type="button">Erinnern</Button>
          </SlideOverTrigger>
          <SlideOverContent>
            <SlideOverHeader>
              <div><Chip tone="danger">3 Tage überfällig</Chip></div>
              <SlideOverTitle>1.190 € von Meier &amp; Kowalski</SlideOverTitle>
              <SlideOverDescription>Anzahlung zu RE-2026-14, fällig am 25.12.2026</SlideOverDescription>
            </SlideOverHeader>
            <SlideOverBody>
              <Alert variant="danger">
                <AlertTitle>Keine Zahlung erfasst</AlertTitle>
                <AlertDescription>Rechnung am 11.12. geöffnet. Noch keine Erinnerung gesendet.</AlertDescription>
              </Alert>
              <Button variant="outline" size="sm" type="button" class="self-start">Text bearbeiten</Button>
            </SlideOverBody>
            <SlideOverFooter>
              <SlideOverClose as-child>
                <Button variant="outline" type="button">Abbrechen</Button>
              </SlideOverClose>
              <Button type="button">Erinnerung senden</Button>
            </SlideOverFooter>
          </SlideOverContent>
        </SlideOver>
      </div>
    `,
  }),
}
