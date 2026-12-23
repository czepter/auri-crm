import { expect, test, type Page } from '@playwright/test'
import { signIn } from './helpers'

// Headless hides scrollbars, and the bug is the scrollbar taking width.
test.use({
  viewport: { width: 1440, height: 1024 },
  launchOptions: { ignoreDefaultArgs: ['--hide-scrollbars'] },
})

const sheetWidths = (page: Page) => page.locator('iframe[sandbox]').first().evaluate(async (iframe) => {
  const sheet = iframe.parentElement!.parentElement!
  const widths = new Set<number>()
  for (let frame = 0; frame < 30; frame++) {
    await new Promise(requestAnimationFrame)
    widths.add(sheet.getBoundingClientRect().width)
  }
  return [...widths]
})

async function quote(page: Page): Promise<void> {
  await signIn(page)
  await page.goto('/projekte')
  await page.getByRole('link', { name: /E2E Buchung/ }).first().click()
  await page.locator('a[href^="/auftraege/"][href$="/angebote"]').click()
  await page.locator('section a[href^="/angebote/"]', { hasText: 'Versendet' }).click()
  await page.waitForURL(/\/angebote\//)
  await expect(page.frameLocator('iframe[sandbox]').first().getByText('Gesamtbetrag')).toBeVisible()
  await page.evaluate(() => document.fonts.ready)
  // Das Blatt bekommt seine Höhe erst nach dem Laden des Rahmens.
  const height = () => page.locator('#inhalt').evaluate((main) => main.scrollHeight)
  await expect.poll(async () => {
    const before = await height()
    await page.waitForTimeout(200)
    return (await height()) - before
  }).toBe(0)
}

test('Vorschau bleibt ruhig, wenn die Seite knapp über den Bildschirm ragt', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 3000 })
  await quote(page)

  // min-h-screen und die bildschirmhohe Navigation zählen nicht zum Inhalt.
  const content = await page.evaluate(() => {
    const shell = document.querySelector('#inhalt')!.parentElement!
    const nav = shell.querySelector('nav')!
    shell.style.minHeight = nav.style.height = '0'
    const height = shell.offsetHeight
    shell.style.minHeight = nav.style.height = ''
    return height
  })
  await page.setViewportSize({ width: 1440, height: content - 5 })

  expect(await sheetWidths(page)).toHaveLength(1)
})

test('Dialog verschiebt die Vorschau nicht', async ({ page }) => {
  await quote(page)
  const before = await sheetWidths(page)

  await page.getByRole('button', { name: 'Als Paket sichern' }).click()
  await expect(page.getByRole('dialog')).toBeVisible()

  expect(await sheetWidths(page)).toEqual(before)
})
