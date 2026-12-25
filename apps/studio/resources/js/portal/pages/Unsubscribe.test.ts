// @vitest-environment happy-dom
import { createApp, h, nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import { describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import Unsubscribe from './Unsubscribe.vue'

const posts = vi.hoisted(() => [] as string[])

vi.mock('@inertiajs/vue3', async () => {
  const { reactive } = await import('vue')

  return { useForm: () => reactive({ processing: false, post: (url: string) => posts.push(url) }) }
})

const slot = vi.hoisted(() => ({ default: { setup: (_: unknown, { slots }: { slots: { default?: () => never } }) => () => slots.default?.() } }))
vi.mock('@/portal/components/PortalShell.vue', () => slot)
vi.mock('@/portal/components/PortalWrap.vue', () => slot)
vi.mock('@/portal/components/PortalHeader.vue', () => ({ default: { render: () => null } }))
vi.mock('@/portal/components/PortalFooter.vue', () => ({ default: { render: () => null } }))

async function mount(unsubscribed: boolean) {
  posts.length = 0
  const root = document.createElement('div')
  createApp({ render: () => h(Unsubscribe, { contact: 'c1', unsubscribed }) })
    .use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
    .mount(root)
  await nextTick()

  return root
}

describe('Unsubscribe', () => {
  it('keeps the hint under the confirmation once unsubscribed', async () => {
    const root = await mount(true)

    expect([...root.querySelectorAll('p')].map((p) => p.textContent?.trim())).toEqual(
      expect.arrayContaining([de.portal.unsubscribeDone, de.portal.unsubscribeHint]),
    )
    expect(root.textContent!.indexOf(de.portal.unsubscribeDone)).toBeLessThan(root.textContent!.indexOf(de.portal.unsubscribeHint))
    expect(root.querySelector('button')).toBeNull()
    expect(posts).toEqual([])
  })

  it('shows the hint and the button before unsubscribing', async () => {
    const root = await mount(false)

    expect(root.textContent).toContain(de.portal.unsubscribeHint)
    expect(root.textContent).not.toContain(de.portal.unsubscribeDone)
    expect(root.querySelector('button')?.textContent?.trim()).toBe(de.portal.unsubscribeConfirm)
    expect(posts).toEqual(['/abmelden/c1'])
  })
})
