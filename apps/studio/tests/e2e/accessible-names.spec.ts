import { expect, test, type Page } from '@playwright/test'
import { arrive, passInvoiceGate } from './helpers'

/** Controls a screen reader would announce without a name. */
async function unnamed(page: Page): Promise<string[]> {
  await page.waitForLoadState('networkidle')

  return page.evaluate(() => [...document.querySelectorAll<HTMLElement>(
    'main input:not([type="hidden"]):not([type="file"]), main textarea, main select, main [role="checkbox"], main [role="combobox"], main a[href], main [contenteditable="true"]',
  )]
    .filter((el) => el.checkVisibility() && !el.closest('[aria-hidden="true"], .codex-editor'))
    .filter((el) => {
      const labels = (el as HTMLInputElement).labels
      const referenced = (el.getAttribute('aria-labelledby') ?? '').split(' ').map((id) => document.getElementById(id)?.textContent ?? '').join('')
      const content = el.matches('a') ? el.textContent + [...el.querySelectorAll('img')].map((img) => img.alt).join('') : ''

      return ![el.getAttribute('aria-label'), referenced, [...labels ?? []].map((label) => label.textContent).join(''), content, el.title]
        .some((name) => name?.trim())
    })
    .map((el) => `${el.tagName} ${el.parentElement?.closest('div:has(label), td, form, div')?.textContent?.trim().slice(0, 50)}`))
}

test('names every field, checkbox and link', async ({ page }) => {
  test.setTimeout(60_000)
  await arrive(page)
  const found: Record<string, string[]> = {}
  const scan = async (label: string) => {
    await page.waitForLoadState('networkidle')
    // Position cards start closed.
    for (const card of await page.locator('main button[aria-expanded="false"]:not([aria-haspopup]):not([role="combobox"])').all()) await card.click().catch(() => {})
    const list = await unnamed(page)
    if (list.length) found[label] = list
  }

  for (const path of ['/galerien', '/rechnungen/neu']) {
    await page.goto(path)
    if (path === '/rechnungen/neu') {
      await passInvoiceGate(page)
      await page.getByRole('searchbox').first().fill('Meier')
      await page.getByRole('button', { name: /Meier & Kowalski — Hochzeit/ }).first().click()
      await page.getByRole('button', { name: /Position/ }).last().click({ timeout: 3000 }).catch(() => {})
    }
    await scan(path)
  }

  await page.goto('/projekte')
  await page.getByRole('link', { name: /E2E Buchung/ }).first().click()
  await page.waitForURL(/auftraege/)
  const project = page.url().replace(/\?.*$/, '')
  for (const tab of ['', '/angebote', '/nachrichten', '/notizen']) {
    await page.goto(project + tab)
    await scan(`project${tab}`)
  }

  await page.goto(project + '/angebote')
  await page.getByRole('link', { name: /Entwurf|Bearbeiten|Ansehen/ }).first().click({ timeout: 3000 }).catch(() => {})
  await scan('quote')

  expect(found).toEqual({})
})
