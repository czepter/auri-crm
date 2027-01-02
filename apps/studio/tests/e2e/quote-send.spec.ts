import { expect, test, type Page } from '@playwright/test'
import de from '../../resources/js/locales/de.json' with { type: 'json' }
import { arrive, NOW, passInvoiceGate } from './helpers'

// One file for both: they write to the same project and must not run side by side.
test('keeps an introduction typed right before sending by mail', async ({ page }) => {
  const errors: string[] = []
  page.on('pageerror', (error) => errors.push(error.message))

  await arrive(page)
  await page.goto('/angebote/neu')
  await passInvoiceGate(page)

  await page.getByRole('searchbox', { name: 'Projekt oder Anfrage suchen' }).fill('E2E Portrait')
  await page.getByRole('button', { name: /E2E Portrait/ }).click()

  const intro = page.locator('.codex-editor [contenteditable="true"]').first()
  await intro.click()
  await page.keyboard.type('Einleitung kurz vor dem Senden')
  await page.getByRole('button', { name: 'Per E-Mail senden' }).click()

  await expect(page).toHaveURL(/\/angebote\/[^/]+\/senden/)
  await page.goto(page.url().replace(/\/senden.*$/, ''))
  await expect(page.locator('.codex-editor').first()).toContainText('Einleitung kurz vor dem Senden')
  expect(errors).toEqual([])
})

/** Types into the message and sends at once; the request is stopped, so no mail leaves. */
async function sentMessage(page: Page, addition: string, { resend = false } = {}): Promise<string> {
  let body = ''
  await page.route(/\/(versenden|nachfassen)$/, async (route) => {
    if (route.request().method() !== 'POST') return route.fallback()
    body = route.request().postDataJSON().message
    await route.abort()
  })

  await page.locator('.codex-editor [contenteditable="true"]').last().click()
  await page.keyboard.press('Control+End')
  for (const [index, line] of addition.split('\n').entries()) {
    if (index) await page.keyboard.press('Shift+Enter')
    await page.keyboard.type(line)
  }
  await page.getByRole('button', { name: 'Senden', exact: true }).click()
  if (resend) await page.getByRole('button', { name: 'Erneut senden' }).click()
  await expect.poll(() => body).not.toBe('')

  return body
}

test('sends what was typed last with a quote', async ({ page }) => {
  await arrive(page)
  await page.goto('/angebote/neu')
  await passInvoiceGate(page)
  await page.getByRole('searchbox', { name: 'Projekt oder Anfrage suchen' }).fill('E2E Portrait')
  await page.getByRole('button', { name: /E2E Portrait/ }).click()
  await page.getByRole('button', { name: 'Per E-Mail senden' }).click()
  await expect(page).toHaveURL(/\/angebote\/[^/]+\/senden/)

  expect(await sentMessage(page, ' Zusatz zum Angebot\nHallo\nWelt')).toContain('Zusatz zum Angebot\nHallo\nWelt')
})

test('sends what was typed last with an invoice', async ({ page }) => {
  await arrive(page)
  // The form dates the invoice by the browser's clock, the server refuses one after its own.
  await page.clock.setFixedTime(new Date(NOW))
  await page.goto('/rechnungen/neu')
  await passInvoiceGate(page)
  await page.getByRole('searchbox').first().fill('E2E Portrait')
  await page.getByRole('button', { name: /E2E Portrait/ }).first().click()
  await page.getByLabel('Leistungsdatum').fill('01.09.2026')
  await page.getByRole('combobox', { name: 'Position oder Paket' }).fill('Reportage')
  await page.keyboard.press('Enter')
  await page.getByRole('button', { name: /Reportage 0,00/ }).click()
  await page.getByLabel(/preis/i).first().fill('100')
  await page.getByRole('button', { name: de.invoicesCreate.submit }).click()
  // The button stays busy while the server issues; under a full run that passes five seconds.
  await expect(page).not.toHaveURL(/\/neu/, { timeout: 15_000 })
  if (!page.url().includes('/rechnungen/')) await page.locator('a[href$="/versenden"]').first().click()
  else if (!page.url().endsWith('/versenden')) await page.goto(`${page.url()}/versenden`)
  await expect(page).toHaveURL(/\/rechnungen\/[^/]+\/versenden/)

  // CI renders no PDFs, which locks the button: hand the page one, on an invoice already sent.
  await page.route(page.url(), async (route) => {
    const response = await route.fetch()
    const html = (await response.text()).replace('"pdfMissing":true', '"pdfMissing":false').replace('"sentOn":null', '"sentOn":"01.09.2026"')
    await route.fulfill({ response, body: html })
  })
  await page.reload()

  expect(await sentMessage(page, ' Zusatz zur Rechnung', { resend: true })).toContain('Zusatz zur Rechnung')
})
