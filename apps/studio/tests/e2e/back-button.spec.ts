import { expect, test } from '@playwright/test'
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
  await expect(page.locator('input[value="e2e-kundin@example.test"]')).toHaveCount(0)
  await expect(page.getByText('E2E Kundin')).toHaveCount(0)
})
