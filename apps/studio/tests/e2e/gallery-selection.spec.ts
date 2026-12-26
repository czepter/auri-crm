import { expect, test, type Locator, type Page } from '@playwright/test'
import { NOW } from './helpers'

const PORTAL = `http://localhost:${process.env.CI ? '8001' : (process.env.PORTAL_PORT ?? '8001')}`

test.use({ viewport: { width: 390, height: 844 }, locale: 'de-DE', hasTouch: true })

async function box(locator: Locator) {
  return (await locator.boundingBox())!
}

async function expectClear(page: Page, bar: Locator): Promise<void> {
  const nav = page.getByRole('navigation').filter({ has: page.getByRole('link', { name: 'Einstellungen' }) })

  for (const end of [false, true]) {
    await page.evaluate((toEnd) => window.scrollTo(0, toEnd ? document.body.scrollHeight : 0), end)

    const top = (await box(nav)).y

    for (const button of await bar.all()) {
      const { y, height } = await box(button)

      expect(height).toBeGreaterThanOrEqual(44)
      expect(y + height).toBeLessThanOrEqual(top)
    }
  }
}

test('Galerie-Auswahl: Privat liegt über der Navigation', async ({ page }) => {
  await page.clock.setFixedTime(new Date(NOW))
  await page.goto(`${PORTAL}/zugang/e2e-zugang`)
  await page.getByRole('link', { name: /E2E Buchung/ }).first().click()
  await page.locator('a[href^="/galerien/"]').first().click()

  await page.getByRole('button', { name: 'Auswählen', exact: true }).click()
  await page.getByRole('checkbox').first().click()

  const bar = page.getByRole('button', { name: /^(Favorit|Zur Liste|Privat)$/ })
  await expect(bar).toHaveCount(3)

  await page.getByRole('button', { name: 'Privat', exact: true }).tap({ timeout: 5000 })

  const saved = page.waitForResponse((response) => response.url().endsWith('/privat'))
  await page.getByRole('dialog').getByRole('button').first().click()
  expect((await saved).ok()).toBe(true)
  await expect(page.getByText('1 Bild ist jetzt privat')).toBeVisible()

  await page.getByRole('button', { name: 'Rückgängig' }).click()
  await expect(page.getByRole('button', { name: /^Privat \d/ })).toHaveCount(0)

  await page.getByRole('button', { name: 'Auswählen', exact: true }).click()
  await page.getByRole('checkbox').first().click()
  await expectClear(page, bar)
})
