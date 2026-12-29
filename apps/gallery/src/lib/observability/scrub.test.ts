import { describe, expect, it } from 'vitest'
import { scrubEvent, scrubUrl } from './scrub'

describe('scrubUrl', () => {
  it('redacts sensitive query parameters case-insensitively in full URLs and bare query strings', () => {
    expect(scrubUrl('https://gallery.example/a/b?Signature=sig123&Expires=19999&Bestaetigung=tok1&preview=prv1&PASS=p1&w=800#top'))
      .toBe('https://gallery.example/a/b?Signature=[Filtered]&Expires=[Filtered]&Bestaetigung=[Filtered]&preview=[Filtered]&PASS=[Filtered]&w=800#top')

    expect(scrubUrl('preview=secret-preview&w=800&bestaetigung=confirm-tok'))
      .toBe('preview=[Filtered]&w=800&bestaetigung=[Filtered]')
  })

  it('redacts path tokens in download-mail, downloads, preview and download routes', () => {
    const hex64 = 'a'.repeat(64)

    expect(scrubUrl(`/api/galleries/g/download-mail/${hex64}`)).toBe('/api/galleries/g/download-mail/[Filtered]')
    expect(scrubUrl('/api/galleries/g/download-mail/short-token?foo=1')).toBe('/api/galleries/g/download-mail/[Filtered]?foo=1')
    expect(scrubUrl('/g/downloads/dl-token-123')).toBe('/g/downloads/[Filtered]')
    expect(scrubUrl('/g/preview/prv-token-123')).toBe('/g/preview/[Filtered]')
    expect(scrubUrl(`/x/y/download/${hex64}`)).toBe('/x/y/download/[Filtered]')
    expect(scrubUrl('/x/y/download/opaque-token-123')).toBe('/x/y/download/[Filtered]')
    expect(scrubUrl('/x/y/download/opaque-token-123?foo=bar')).toBe('/x/y/download/[Filtered]?foo=bar')
  })

  it('preserves non-token download action subpaths', () => {
    expect(scrubUrl('/api/galleries/g/download/link')).toBe('/api/galleries/g/download/link')
    expect(scrubUrl('/api/galleries/g/download/bild?key=a.jpg')).toBe('/api/galleries/g/download/bild?key=a.jpg')
    expect(scrubUrl('/galerien/g/download/pin')).toBe('/galerien/g/download/pin')
    expect(scrubUrl('/galerien/g/download/email')).toBe('/galerien/g/download/email')
    expect(scrubUrl('/galerien/g/download/vorbereiten')).toBe('/galerien/g/download/vorbereiten')
    expect(scrubUrl('/galerien/g/download/mail')).toBe('/galerien/g/download/mail')
  })

  it('scrubs URLs embedded in error messages without eating trailing text', () => {
    expect(scrubUrl('api /api/galleries/g/download-mail/secret-tok responded 502'))
      .toBe('api /api/galleries/g/download-mail/[Filtered] responded 502')
    expect(scrubUrl('api /api/galleries/g?preview=secret-prv responded 500'))
      .toBe('api /api/galleries/g?preview=[Filtered] responded 500')
  })
})

// G-13's acceptance criterion: "an event captured from a request carrying a
// guest token, a service key and a signed URL contains none of the three,
// proven by a test on the scrub hook rather than by inspection."
describe('scrubUrl edge forms', () => {
  it('redacts a token followed by a slash, encoded keys, array keys, token and code, and mail-link path tokens', () => {
    expect(scrubUrl('/x/y/download/opaque-token-123/')).toBe('/x/y/download/[Filtered]/')
    expect(scrubUrl('/g?%70ass=secret&w=1')).toBe('/g?pass=[Filtered]&w=1')
    expect(scrubUrl('/g?pass[]=secret&w=1')).toBe('/g?pass[]=[Filtered]&w=1')
    expect(scrubUrl('/g?pass%5B%5D=secret&w=1')).toBe('/g?pass[]=[Filtered]&w=1')
    expect(scrubUrl('code=123456&token=abc&w=1')).toBe('code=[Filtered]&token=[Filtered]&w=1')
    expect(scrubUrl('/galerien/g/download/mail/mail-tok-1')).toBe('/galerien/g/download/mail/[Filtered]')
    expect(scrubUrl('/galerien/g/download/email/mail-tok-2?x=1')).toBe('/galerien/g/download/email/[Filtered]?x=1')
  })

  it('scrubs the transaction name of an event', () => {
    expect(scrubEvent({ transaction: '/galerien/g/download/mail/mail-tok-1' }).transaction).toBe('/galerien/g/download/mail/[Filtered]')
  })
})

describe('scrubEvent', () => {
  it('strips the token of a download mail link from the path', () => {
    const token = 'a'.repeat(64)
    const scrubbed = scrubEvent({ request: { url: `https://gallery.example/x/y/download/${token}` } })

    expect(scrubbed.request?.url).toBe('https://gallery.example/x/y/download/[Filtered]')
  })

  it('strips a guest token, a service key and a signed download URL from the same event', () => {
    const event = {
      request: {
        url: 'https://gallery.example/g/gal_abc?expires=1999999999&signature=abcdef0123456789',
        headers: {
          Authorization: 'Bearer guest-token-secret',
          'X-Service-Key': 'ssr-service-key-secret',
          Referer: 'https://gallery.example/x/y?preview=ref-secret-token',
          Accept: 'application/json',
        },
      },
    }

    const scrubbed = scrubEvent(event)
    const serialized = JSON.stringify(scrubbed)

    expect(serialized).not.toContain('guest-token-secret')
    expect(serialized).not.toContain('ssr-service-key-secret')
    expect(serialized).not.toContain('abcdef0123456789')
    expect(serialized).not.toContain('ref-secret-token')

    expect(scrubbed.request?.headers?.Authorization).toBe('[Filtered]')
    expect(scrubbed.request?.headers?.['X-Service-Key']).toBe('[Filtered]')
    expect(scrubbed.request?.headers?.Referer).toBe('https://gallery.example/x/y?preview=[Filtered]')
    expect(scrubbed.request?.headers?.Accept).toBe('application/json')
  })

  it('redacts the guest and download passes and Cookie header', () => {
    const event = {
      request: {
        headers: {
          'X-Guest-Pass': 'guest.a.b.1.sig',
          'X-Download-Pass': 'download.a.1.1.sig',
          'X-Studio-Preview': 'studio.a.1.99999.sig',
          Cookie: 'gallery_session=abc123',
        },
        cookies: { gallery_session: 'abc123' },
      },
    }

    const scrubbed = scrubEvent(event)

    expect(scrubbed.request?.headers?.['X-Guest-Pass']).toBe('[Filtered]')
    expect(scrubbed.request?.headers?.['X-Download-Pass']).toBe('[Filtered]')
    expect(scrubbed.request?.headers?.['X-Studio-Preview']).toBe('[Filtered]')
    expect(scrubbed.request?.headers?.Cookie).toBe('[Filtered]')
    expect(scrubbed.request?.cookies).toBeUndefined()
  })

  it('scrubs query_string in string, object and tuple-array forms', () => {
    expect(scrubEvent({ request: { query_string: 'preview=secret1&w=800&signature=sig1' } }).request?.query_string)
      .toBe('preview=[Filtered]&w=800&signature=[Filtered]')

    expect(scrubEvent({ request: { query_string: { preview: 'secret2', w: '800', bestaetigung: 'tok2' } } }).request?.query_string)
      .toEqual({ preview: '[Filtered]', w: '800', bestaetigung: '[Filtered]' })

    expect(scrubEvent({ request: { query_string: [['pass', 'secret3'], ['w', '800']] } }).request?.query_string)
      .toEqual([['pass', '[Filtered]'], ['w', '800']])
  })

  it('scrubs breadcrumbs, exceptions, message, tags, contexts and extra recursively', () => {
    const event = {
      message: 'Failed fetching /api/galleries/g/download-mail/mail-tok-1',
      breadcrumbs: [
        {
          message: 'GET /api/galleries/g?preview=crumb-prv',
          data: {
            url: 'https://gallery.example/x/y/download/crumb-dl-tok',
            from: 'https://gallery.example/x/y?bestaetigung=crumb-best',
            to: 'https://gallery.example/x/y?pass=crumb-pass',
            email: 'anna@example.test',
          },
        },
      ],
      exception: {
        values: [{ type: 'Error', value: 'api /api/galleries/g?preview=exc-prv responded 502' }],
      },
      tags: {
        route: '/api/galleries/g/download-mail/tag-tok',
        token: 'tag-secret',
      },
      contexts: {
        gallery: {
          url: 'https://gallery.example/x/y/preview/ctx-prv',
          guest_pass: 'ctx-guest-pass',
        },
      },
      extra: {
        path: '/api/galleries/g/download-mail/extra-tok',
        token: 'raw-token',
        code: '123456',
        bestaetigung: 'b1',
        preview: 'p1',
        pass: 'ps1',
        guest_pass: 'gp1',
        email: 'anna@example.test',
        nested: { pin: '4821', links: ['https://gallery.example/x/y?signature=arr-sig'] },
        gallery_id: 'gal_abc',
      },
    }

    const scrubbed = scrubEvent(event)
    const serialized = JSON.stringify(scrubbed)

    for (const secret of [
      'mail-tok-1', 'crumb-prv', 'crumb-dl-tok', 'crumb-best', 'crumb-pass',
      'exc-prv', 'tag-tok', 'tag-secret', 'ctx-prv', 'ctx-guest-pass',
      'extra-tok', 'raw-token', '123456', 'anna@example.test', '4821', 'arr-sig',
    ]) {
      expect(serialized).not.toContain(secret)
    }

    expect(scrubbed.message).toBe('Failed fetching /api/galleries/g/download-mail/[Filtered]')
    expect(scrubbed.exception?.values?.[0]?.value).toBe('api /api/galleries/g?preview=[Filtered] responded 502')
    expect((scrubbed.extra as Record<string, unknown>).gallery_id).toBe('gal_abc')
  })

  it('leaves an event with no request or extra data untouched', () => {
    const event = { request: undefined, message: 'boom' }

    expect(scrubEvent(event)).toEqual({ request: undefined, message: 'boom' })
  })
})
