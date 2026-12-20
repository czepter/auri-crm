// @vitest-environment happy-dom
import { createApp, h } from 'vue'
import { expect, it } from 'vitest'
import PlaceholderText from './PlaceholderText.vue'

it('shows each placeholder as a chip without braces and keeps the text around it', () => {
  const root = document.createElement('div')
  createApp({ render: () => h(PlaceholderText, { text: 'Guten Tag {Vorname} {Nachname}, am {Wunschtermin}.' }) }).mount(root)

  expect(root.textContent).toBe('Guten Tag Vorname Nachname, am Wunschtermin.')
  expect([...root.querySelectorAll('span span')].map((chip) => chip.textContent)).toEqual(['Vorname', 'Nachname', 'Wunschtermin'])
})
