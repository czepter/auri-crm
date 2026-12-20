import { profileHref } from './socialProfile'

// wa.me wants the international number without + or leading zeros; a national 0… number is read as German.
function waNumber(phone: string) {
  const digits = phone.replace(/[^\d+]/g, '')
  if (digits.startsWith('+')) return digits.slice(1)
  if (digits.startsWith('00')) return digits.slice(2)
  if (digits.startsWith('0')) return `49${digits.slice(1)}`
  return digits
}

/** Where „Öffnen“ of a send-by-hand task goes. Instagram cannot carry the text, only the profile. */
export function manualSendHref(channel: string, text: string, to: string | null): string | null {
  const body = encodeURIComponent(text)
  switch (channel) {
    case 'whatsapp':
      return `https://wa.me/${to ? waNumber(to) : ''}?text=${body}`
    case 'sms':
      return `sms:${to ? to.replace(/[^\d+]/g, '') : ''}?body=${body}`
    case 'instagram':
      return to ? profileHref('instagram', to) : null
    default:
      return null
  }
}
