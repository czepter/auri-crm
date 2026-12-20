import { describe, expect, it } from 'vitest'
import { manualSendHref } from './manualSend'

describe('manualSendHref', () => {
  it('opens the chat with the text where the channel allows it', () => {
    expect(manualSendHref('whatsapp', 'Hallo Lena,', '0171 234 56 78')).toBe('https://wa.me/491712345678?text=Hallo%20Lena%2C')
    expect(manualSendHref('whatsapp', 'Hi', '+43 660 123')).toBe('https://wa.me/43660123?text=Hi')
    expect(manualSendHref('whatsapp', 'Hi', null)).toBe('https://wa.me/?text=Hi')
    expect(manualSendHref('sms', 'Hi', '+49 171 2345')).toBe('sms:+491712345?body=Hi')
    expect(manualSendHref('instagram', 'Hi', '@anna.und.ben')).toBe('https://www.instagram.com/anna.und.ben')
    expect(manualSendHref('instagram', 'Hi', null)).toBeNull()
  })
})
