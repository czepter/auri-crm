import { describe, expect, it } from 'vitest'
import { fromPlainText, toPlainText } from './serialize'

describe('line breaks between the editor and a plain-text mail', () => {
  it('keeps a Shift+Enter break', () => {
    expect(toPlainText({ blocks: [{ type: 'paragraph', data: { text: 'Hallo<br>Welt<br>' } }] })).toBe('Hallo\nWelt')
  })

  it('shows a single newline as a break and gives it back', () => {
    const doc = fromPlainText('Hallo Lena,\nschön.\n\nGrüße <a@b.de>')

    expect(doc.blocks[0]?.data.text).toBe('Hallo Lena,<br>schön.')
    expect(toPlainText(doc)).toBe('Hallo Lena,\nschön.\n\nGrüße <a@b.de>')
  })
})
