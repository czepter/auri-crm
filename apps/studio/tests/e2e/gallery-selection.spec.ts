import { expect, test, type Browser, type BrowserContext, type Locator, type Page } from '@playwright/test'
import { NOW } from './helpers'

const PORTAL = `http://localhost:${process.env.CI ? '8001' : (process.env.PORTAL_PORT ?? '8001')}`
const PHONE = { width: 390, height: 844 }
const DESKTOP = { width: 1280, height: 800 }

// The magic link is spent once, so the file signs in once and shares the session.
test.describe.configure({ mode: 'serial' })

let session: Awaited<ReturnType<BrowserContext['storageState']>>

test.beforeAll(async ({ browser }) => {
  const context = await browser.newContext()
  const page = await context.newPage()
  await page.goto(`${PORTAL}/zugang/e2e-zugang`)
  await page.getByRole('link', { name: /E2E Buchung/ }).first().waitFor()
  session = await context.storageState()
  await context.close()
})

async function openGallery(browser: Browser, viewport: { width: number; height: number }): Promise<Page> {
  const context = await browser.newContext({ storageState: session, viewport, locale: 'de-DE', hasTouch: true })
  const page = await context.newPage()
  await page.clock.setFixedTime(new Date(NOW))
  await page.goto(PORTAL)
  await page.getByRole('link', { name: /E2E Buchung/ }).first().click()
  await page.locator('a[href^="/galerien/"]').first().click()
  await expect(page.getByRole('button', { name: 'Auswählen', exact: true })).toBeVisible()
  return page
}

async function box(locator: Locator) {
  return (await locator.boundingBox())!
}

const overlaps = (a: { x: number; y: number; width: number; height: number }, b: typeof a) =>
  a.x < b.x + b.width && b.x < a.x + a.width && a.y < b.y + b.height && b.y < a.y + a.height

const tabbar = (page: Page) => page.getByRole('navigation').filter({ has: page.getByRole('link', { name: 'Einstellungen' }) })
const actions = (page: Page) => page.getByRole('button', { name: /^(Favorit|Zur Liste|Privat|Sichtbar machen)$/ })

/** The message stands whole in the viewport, on top, clear of the tab bar and the selection bar. */
async function expectMessage(page: Page, text: string | RegExp): Promise<void> {
  const message = page.getByRole('status').locator('p').filter({ hasText: text })
  await expect(message).toBeVisible()

  const at = await box(message)
  const viewport = page.viewportSize()!
  expect(at.x).toBeGreaterThanOrEqual(0)
  expect(at.y).toBeGreaterThanOrEqual(0)
  expect(at.x + at.width).toBeLessThanOrEqual(viewport.width)
  expect(at.y + at.height).toBeLessThanOrEqual(viewport.height)
  expect(await message.evaluate((el) => {
    const r = el.getBoundingClientRect()
    return el.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2))
  })).toBe(true)

  for (const other of [...(await actions(page).all()), ...(await tabbar(page).all())]) {
    if (await other.isVisible()) expect(overlaps(at, await box(other))).toBe(false)
  }
}

async function select(page: Page, count: number) {
  await page.getByRole('button', { name: 'Auswählen', exact: true }).click()
  for (let index = 0; index < count; index++) await page.getByRole('checkbox').nth(index).click()
}

/** Refuses the heart with a 500 for the keys `failing` picks, lets the rest through. */
async function failHearts(page: Page, failing: (key: string) => boolean) {
  await page.route('**/eure-auswahl/listen/herz/bild', (route) =>
    failing(JSON.parse(route.request().postData() ?? '{}').key) ? route.fulfill({ status: 500, body: '{}' }) : route.fallback(),
  )
}

test('Galerie-Auswahl: Privat liegt über der Navigation', async ({ browser }) => {
  const page = await openGallery(browser, PHONE)

  await page.getByRole('button', { name: 'Auswählen', exact: true }).click()
  await page.getByRole('checkbox').first().click()

  const bar = page.getByRole('button', { name: /^(Favorit|Zur Liste|Privat)$/ })
  await expect(bar).toHaveCount(3)

  await page.getByRole('button', { name: 'Privat', exact: true }).tap({ timeout: 5000 })

  const saved = page.waitForResponse((response) => response.url().endsWith('/privat'))
  await page.getByRole('dialog').getByRole('button').first().click()
  expect((await saved).ok()).toBe(true)
  await expectMessage(page, '1 Bild ist jetzt privat')

  await page.getByRole('button', { name: 'Rückgängig' }).click()
  await expect(page.getByRole('button', { name: /^Privat \d/ })).toHaveCount(0)

  await page.getByRole('button', { name: 'Auswählen', exact: true }).click()
  await page.getByRole('checkbox').first().click()

  const top = (await box(tabbar(page))).y
  for (const end of [false, true]) {
    await page.evaluate((toEnd) => window.scrollTo(0, toEnd ? document.body.scrollHeight : 0), end)
    for (const button of await bar.all()) {
      const { y, height } = await box(button)
      expect(height).toBeGreaterThanOrEqual(44)
      expect(y + height).toBeLessThanOrEqual(top)
    }
  }
})

for (const [name, viewport] of [['390 px', PHONE], ['Desktop', DESKTOP]] as const) {
  test(`Galerie-Auswahl ${name}: ein gescheiterter Favorit sagt es, die Auswahl bleibt`, async ({ browser }) => {
    const page = await openGallery(browser, viewport)
    await failHearts(page, () => true)
    await select(page, 1)

    await page.getByRole('button', { name: 'Favorit', exact: true }).click()

    await expectMessage(page, /Favoriten nicht (gespeichert|entfernt)\. Versuch es noch einmal\./)
    await expect(page.getByText('1 ausgewählt')).toBeVisible()
  })

  test(`Galerie-Einzelbild ${name}: die Meldung zum Herz liegt über dem Bild`, async ({ browser }) => {
    const page = await openGallery(browser, viewport)
    await page.getByRole('button', { name: /^Bild 1 von \d+$/ }).click()
    const lightbox = page.getByRole('dialog')

    for (let tap = 0; tap < 2; tap++) {
      await lightbox.getByRole('button', { name: 'Favorit', exact: true }).click()
      await expectMessage(page, /Favorit (gespeichert|entfernt)/)
    }
  })
}

test('Galerie-Auswahl: ein Teil der Favoriten scheitert, der zweite Versuch führt dieselbe Richtung zu Ende', async ({ browser }) => {
  const page = await openGallery(browser, PHONE)
  let refuse = true
  let passing = ''
  await page.route('**/eure-auswahl/listen/herz/bild', (route) => {
    const key = JSON.parse(route.request().postData() ?? '{}').key
    passing ||= key
    return refuse && key !== passing ? route.fulfill({ status: 500, body: '{}' }) : route.fallback()
  })
  await select(page, 3)

  await page.getByRole('button', { name: 'Favorit', exact: true }).click()
  const partly = page.getByRole('status').locator('p').filter({ hasText: /Nicht alle Favoriten (gespeichert|entfernt)\. Versuch es noch einmal\./ })
  await expect(partly).toBeVisible()
  await expect(page.getByText('3 ausgewählt')).toBeVisible()
  const setting = (await partly.textContent())!.includes('gespeichert')

  refuse = false
  await page.getByRole('button', { name: 'Favorit', exact: true }).click()
  await expectMessage(page, setting ? 'Favorit gespeichert' : 'Favorit entfernt')
  await expect(page.getByText('3 ausgewählt')).toHaveCount(0)
  for (let at = 1; at <= 3; at++) {
    await page.getByRole('button', { name: new RegExp(`^Bild ${at} von \\d+$`) }).click()
    await expect(page.getByRole('dialog').getByRole('button', { name: 'Favorit', exact: true })).toHaveAttribute('aria-pressed', String(setting))
    await page.keyboard.press('Escape')
  }
})
