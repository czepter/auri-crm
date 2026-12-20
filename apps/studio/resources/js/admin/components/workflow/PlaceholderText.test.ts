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

it('keeps every character in place when it lies behind an input', () => {
  const text = 'Hallo {Vorname},\nbis {Wunschtermin}.'
  const root = document.createElement('div')
  createApp({ render: () => h(PlaceholderText, { text, braces: true }) }).mount(root)

  expect(root.textContent).toBe(text)
  expect(root.querySelectorAll(':scope > span > span')).toHaveLength(2)
})
