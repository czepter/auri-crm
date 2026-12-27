import { describe, expect, it } from 'vitest'
import { scrubEvent } from './scrub'

// G-13's acceptance criterion: "an event captured from a request carrying a
// guest token, a service key and a signed URL contains none of the three,
// proven by a test on the scrub hook rather than by inspection." This is
// that test — one event, all three, none surviving.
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
          Accept: 'application/json',
        },
      },
    }

    const scrubbed = scrubEvent(event)
    const serialized = JSON.stringify(scrubbed)

    expect(serialized).not.toContain('guest-token-secret')
    expect(serialized).not.toContain('ssr-service-key-secret')
    expect(serialized).not.toContain('abcdef0123456789')

    expect(scrubbed.request?.headers?.Authorization).toBe('[Filtered]')
    expect(scrubbed.request?.headers?.['X-Service-Key']).toBe('[Filtered]')
    expect(scrubbed.request?.headers?.Accept).toBe('application/json')
    expect(scrubbed.request?.url).not.toContain('signature=abcdef0123456789')
  })

  it('redacts the guest and download passes', () => {
    const event = { request: { headers: { 'X-Guest-Pass': 'guest.a.b.1.sig', 'X-Download-Pass': 'download.a.1.1.sig' } } }

    const headers = scrubEvent(event).request?.headers

    expect(headers?.['X-Guest-Pass']).toBe('[Filtered]')
    expect(headers?.['X-Download-Pass']).toBe('[Filtered]')
  })

  it('redacts the Cookie header entirely', () => {
    const event = {
      request: { headers: { Cookie: 'gallery_session=abc123' } },
    }

    expect(scrubEvent(event).request?.headers?.Cookie).toBe('[Filtered]')
  })

  it('drops cookies rather than partially redacting them', () => {
    const event = {
      request: { cookies: { gallery_session: 'abc123' } },
    }

    expect(scrubEvent(event).request?.cookies).toBeUndefined()
  })

  it('strips the signature and expiry from a query string carried separately from the url', () => {
    const event = {
      request: { query_string: 'w=800&fmt=avif&expires=1999999999&signature=abcdef0123456789' },
    }

    const scrubbed = scrubEvent(event)

    expect(scrubbed.request?.query_string).not.toContain('abcdef0123456789')
    expect(scrubbed.request?.query_string).toContain('w=800')
  })

  it('redacts a gallery password or PIN submitted in the request body, recursively', () => {
    const event = {
      request: {
        data: {
          password: 'hunter2',
          gallery_pin: '4821',
          nested: { pin: '1234' },
          asset_key: 'a.jpg',
        },
      },
    }

    const data = scrubEvent(event).request?.data as Record<string, unknown>

    expect(data.password).toBe('[Filtered]')
    expect(data.gallery_pin).toBe('[Filtered]')
    expect((data.nested as Record<string, unknown>).pin).toBe('[Filtered]')
    expect(data.asset_key).toBe('a.jpg')
  })

  it('redacts sensitive fields carried in extra context too', () => {
    const event = {
      extra: {
        guest_token: 'secret-guest-token',
        guest_pass: 'guest.a.b.1.sig',
        code: '482193',
        email: 'anna@example.test',
        gast_email: 'gast@example.test',
        download_email: 'dl@example.test',
        path: `/api/galleries/a~b?preview=prev-secret&pass=pass-secret&guest_pass=gp-secret&bestaetigung=confirm-secret`,
        downloadPath: `/api/galleries/a~b/download-mail/${'f'.repeat(64)}`,
        gallery_id: 'gal_abc',
      },
    }

    const extra = scrubEvent(event).extra as Record<string, unknown>

    expect(extra.guest_token).toBe('[Filtered]')
    expect(extra.guest_pass).toBe('[Filtered]')
    expect(extra.code).toBe('[Filtered]')
    expect(extra.email).toBe('[Filtered]')
    expect(extra.gast_email).toBe('[Filtered]')
    expect(extra.download_email).toBe('[Filtered]')
    expect(extra.path).toBe('/api/galleries/a~b?preview=[Filtered]&pass=[Filtered]&guest_pass=[Filtered]&bestaetigung=[Filtered]')
    expect(extra.downloadPath).toBe('/api/galleries/a~b/download-mail/[Filtered]')
    expect(extra.gallery_id).toBe('gal_abc')
  })

  it('scrubs query tokens and download tokens out of exception messages', () => {
    const token = 'b'.repeat(64)
    const event = {
      exception: {
        values: [
          { value: `api /api/galleries/a~b?preview=prev-tok&bestaetigung=conf-tok&pass=pass-tok&guest_pass=gp-tok responded 500` },
          { value: `api /api/galleries/a~b/download-mail/${token} responded 502` },
        ],
      },
    }

    const values = scrubEvent(event).exception?.values

    expect(values?.[0]?.value).toBe('api /api/galleries/a~b?preview=[Filtered]&bestaetigung=[Filtered]&pass=[Filtered]&guest_pass=[Filtered] responded 500')
    expect(values?.[1]?.value).toBe('api /api/galleries/a~b/download-mail/[Filtered] responded 502')
  })

  it('leaves an event with no request or extra data untouched', () => {
    const event = { request: undefined, message: 'boom' }

    expect(scrubEvent(event)).toEqual({ request: undefined, message: 'boom' })
  })
})
