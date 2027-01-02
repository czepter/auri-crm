import { expect, test, type Page } from '@playwright/test'
import { ACCOUNTS, submitLogin } from './helpers'

const PORTAL = `http://localhost:${process.env.PORTAL_PORT ?? '8001'}`

test('the back button shows no studio data after signing out', async ({ page }) => {
  await submitLogin(page, ACCOUNTS.basic)
  await expect(page).toHaveURL('/')
  await page.getByRole('link', { name: 'Kontakte', exact: true }).first().click()
  await expect(page.getByText('E2E Kundin').first()).toBeVisible()

  await page.getByRole('button', { name: /E2E Basic/ }).click()
  await page.getByRole('menuitem', { name: 'Abmelden' }).click()
  await expect(page).toHaveURL('/login')

  await page.goBack()

  // The form, whatever the address bar says: Inertia may keep the entry's URL.
  await expect(page.getByRole('button', { name: 'Anmelden', exact: true })).toBeVisible()
  await expect(page.getByText('E2E Kundin')).toHaveCount(0)
})

test('the back button shows no portal data after signing out', async ({ page }) => {
  await page.goto(`${PORTAL}/zugang/e2e-zugang-zurueck`)
  await page.getByRole('link', { name: 'Einstellungen' }).first().click()
  await expect(page.getByRole('textbox', { name: 'E-Mail' })).toHaveValue('e2e-kundin@example.test')

  await page.getByRole('button', { name: 'Abmelden' }).first().click()
  await expect(page).toHaveURL(`${PORTAL}/anmelden`)

  await page.goBack()

  await expect(page.getByRole('heading', { name: 'Kundenbereich' })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Abmelden' })).toHaveCount(0)
  await expect(page.getByText('E2E Kundin')).toHaveCount(0)
})

/**
 * The first Back stays in the document and reloads. The screen already shows the
 * sign-in form then, so the answer is what says the reload is through.
 */
async function backAndReload(page: Page, entrance: string): Promise<void> {
  const reloaded = page.waitForResponse((response) => response.url().endsWith(entrance) && response.request().resourceType() === 'xhr')
  await page.goBack()
  await reloaded
  // Inertia writes the history entry after the answer, with nothing to wait on.
  await page.waitForTimeout(1000)
}

/** Two documents from the server, not Inertia visits: Back then asks the HTTP cache. */
test('the back button reloads no fully loaded studio page from cache', async ({ page }) => {
  await submitLogin(page, ACCOUNTS.basic)
  await expect(page).toHaveURL('/')
  await page.goto('/kontakte')
  await page.goto('/profil')

  await page.getByRole('button', { name: /E2E Basic/ }).click()
  await page.getByRole('menuitem', { name: 'Abmelden' }).click()
  await expect(page).toHaveURL('/login')

  await backAndReload(page, '/login')
  // The next step back is another document: the server has to be asked, and it turns the visitor away.
  const document = await page.goBack()
  expect(new URL(document!.url()).pathname).toBe('/login')

  await expect(page.getByRole('button', { name: 'Anmelden', exact: true })).toBeVisible()
  await expect(page.getByText('E2E Kundin')).toHaveCount(0)
})

test('the back button reloads no fully loaded portal page from cache', async ({ page }) => {
  await page.goto(`${PORTAL}/zugang/e2e-zugang-geladen`)
  await page.goto(`${PORTAL}/einstellungen`)
  await page.goto(PORTAL)

  await page.getByRole('button', { name: 'Abmelden' }).first().click()
  await expect(page).toHaveURL(`${PORTAL}/anmelden`)

  await backAndReload(page, '/anmelden')
  // The next step back is another document: the server has to be asked, and it turns the visitor away.
  const document = await page.goBack()
  expect(new URL(document!.url()).pathname).toBe('/anmelden')

  await expect(page.getByRole('heading', { name: 'Kundenbereich' })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Abmelden' })).toHaveCount(0)
})

test('signing out in one studio tab empties the history of the other', async ({ page, context }) => {
  await submitLogin(page, ACCOUNTS.basic)
  await expect(page).toHaveURL('/')
  const other = await context.newPage()
  await other.goto('/')
  await other.getByRole('link', { name: 'Kontakte', exact: true }).first().click()
  await expect(other.getByText('E2E Kundin').first()).toBeVisible()
  await other.getByRole('link', { name: 'Projekte' }).first().click()
  await expect(other).toHaveURL(/\/projekte/)

  await page.getByRole('button', { name: /E2E Basic/ }).click()
  await page.getByRole('menuitem', { name: 'Abmelden' }).click()
  await expect(page).toHaveURL('/login')

  await other.goBack()

  await expect(other.getByRole('button', { name: 'Anmelden', exact: true })).toBeVisible()
  await expect(other.getByText('E2E Kundin')).toHaveCount(0)
})

test('signing out in one portal tab empties the history of the other', async ({ page, context }) => {
  await page.goto(`${PORTAL}/zugang/e2e-zugang-tabs`)
  const other = await context.newPage()
  await other.goto(PORTAL)
  await other.getByRole('link', { name: 'Einstellungen' }).first().click()
  await expect(other.getByRole('textbox', { name: 'E-Mail' })).toHaveValue('e2e-kundin@example.test')
  await other.locator(`a[href="/"]`).first().click()
  await expect(other).toHaveURL(`${PORTAL}/`)

  await page.goto(PORTAL)
  await page.getByRole('button', { name: 'Abmelden' }).first().click()
  await expect(page).toHaveURL(`${PORTAL}/anmelden`)

  await other.goBack()

  await expect(other.getByRole('heading', { name: 'Kundenbereich' })).toBeVisible()
  await expect(other.getByRole('button', { name: 'Abmelden' })).toHaveCount(0)
})
