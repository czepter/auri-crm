import type { Meta, StoryObj } from '@storybook/vue3-vite'
import Create from './Create.vue'
import { channels, conflicts, presets, sources, types } from '../__stories__/fixtures'

const weddingFields = [
    {
        id: 'pf-guests',
        key: 'guests',
        label: 'Gäste',
        type: 'number',
        typeLabel: 'Zahl',
        options: [],
        unit: 'Personen',
        required: false,
        allowNewOptions: false,
        isActive: true,
    },
    {
        id: 'pf-ceremony',
        key: 'ceremony',
        label: 'Trauung',
        type: 'select',
        typeLabel: 'Auswahl',
        options: ['Standesamt', 'Kirchlich', 'Freie Trauung'],
        required: false,
        unit: null,
        allowNewOptions: true,
        isActive: true,
    },
]

const meta = {
    title: 'Bildschirme/Anfrage erfassen',
    component: Create,
    parameters: { layout: 'fullscreen', url: '/anfragen/neu' },
    args: {
        date: null,
        types,
        sources,
        channels,
        presets,
        fieldsByType: { wedding: weddingFields },
    },
} satisfies Meta<typeof Create>

export default meta
type Story = StoryObj<typeof meta>

/** Schritt 1 beim Öffnen: die Suche und darunter der Weg zum neuen Kontakt. */
export const Leer: Story = {}

/** Nach der Suche: Treffer mit Name und E-Mail. */
export const KontaktSuche: Story = {
    beforeEach: () => {
        const original = window.fetch
        const contacts: App.Crm.Data.ContactSuggestionData[] = [
            { id: 'c-1', name: 'Elisabeth Zeller', email: 'e.zeller@example.de', phone: null, projectCount: 1 },
        ]

        window.fetch = ((input: RequestInfo | URL) =>
            String(input).startsWith('/kontakte/suche')
                ? Promise.resolve(new Response(JSON.stringify({ contacts })))
                : original(input)) as typeof window.fetch

        return () => {
            window.fetch = original
        }
    },
    play: async ({ canvasElement }) => {
        const input = canvasElement.querySelector<HTMLInputElement>('input[placeholder="Name oder E-Mail"]')

        if (!input) return

        input.value = 'Elisabeth Zepter'
        input.dispatchEvent(new Event('input', { bubbles: true }))
    },
}

/** Schritt 2 mit einem Wunschtermin, an dem schon etwas steht. */
export const MitKollision: Story = {
    args: { date: '2027-06-12' },
    beforeEach: () => {
        const original = window.fetch

        window.fetch = ((input: RequestInfo | URL) =>
            String(input).startsWith('/verfuegbarkeit')
                ? Promise.resolve(new Response(JSON.stringify({ conflicts })))
                : original(input)) as typeof window.fetch

        return () => {
            window.fetch = original
        }
    },
    play: async ({ canvasElement }) => {
        const button = (text: string) =>
            [...canvasElement.querySelectorAll('button')].find((el) => el.textContent?.trim() === text)

        button('Neuen Kontakt anlegen')?.click()
        await new Promise((resolve) => setTimeout(resolve, 0))

        const name = canvasElement.querySelector<HTMLInputElement>('input[required]')

        if (!name) return

        name.value = 'Elisabeth Zeller'
        name.dispatchEvent(new Event('input', { bubbles: true }))
        await new Promise((resolve) => setTimeout(resolve, 0))
        button('Weiter')?.click()
    },
}
