import { expect, test } from '@playwright/test'
import { signIn } from './helpers'

test('a step added on the canvas can be taken back', async ({ page }) => {
  await signIn(page)

  await page.goto('/einstellungen/automationen')
  await page.getByRole('link', { name: 'Anfrage', exact: true }).first().click()
  await expect(page.getByRole('heading', { level: 1, name: 'Anfrage' })).toBeVisible()

  const steps = page.getByRole('article')
  const before = await steps.count()

  await expect(page.getByRole('button', { name: 'Schritt einfügen' })).toHaveCount(0)
  await expect(page.getByText('Aus · Version 1')).toBeVisible()
  await expect(page.getByText('Version 1 ist veröffentlicht und schreibgeschützt.')).toBeVisible()
  await expect(page.getByText(/aktiv/i)).toHaveCount(0)
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await expect(page.getByRole('button', { name: 'Veröffentlichen', exact: true })).toBeVisible()

  await page.getByRole('button', { name: 'Schritt einfügen' }).first().click()
  await page.getByRole('menuitem', { name: 'Notiz' }).click()
  await expect(steps).toHaveCount(before + 1)
  await expect(page.getByText('Pflichtfeld')).toHaveCount(0)
  await expect(page.getByText('Text fehlt')).toHaveCount(0)

  await page.getByRole('button', { name: 'Rückgängig' }).click()
  await expect(steps).toHaveCount(before)
})

test('a seeded workflow runs a test and publishes a new version', async ({ page }) => {
  await signIn(page)

  await page.goto('/einstellungen/automationen')
  await page.getByRole('link', { name: 'Angebot', exact: true }).first().click()
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()

  await page.getByRole('button', { name: 'Testlauf' }).click()
  const run = page.getByRole('complementary', { name: 'Testlauf' })
  await expect(run.getByRole('heading', { name: /^Testlauf mit / })).toBeVisible()
  await expect(run.getByRole('listitem').first()).toBeVisible()
  await expect(run.getByRole('combobox', { name: 'Testfall' })).toBeVisible()

  await page.getByRole('button', { name: 'Schritt einfügen' }).first().click()
  await page.getByRole('menuitem', { name: 'Fragebogen freigeben' }).click()

  await page.getByRole('button', { name: 'Veröffentlichen', exact: true }).click()
  await expect(page.getByRole('alertdialog')).toContainText('Version 2. Veröffentlichen schaltet den Workflow ein: bisher Aus')
  await page.getByRole('button', { name: 'Version 2 veröffentlichen' }).click()

  await expect(page.getByText('Version 2 ist veröffentlicht und schreibgeschützt.')).toBeVisible()
})

test('a wide workflow opens on its trigger', async ({ page }) => {
  await signIn(page)

  await page.goto('/einstellungen/automationen')
  await page.getByRole('link', { name: 'Lieferung', exact: true }).first().click()

  await expect(page.getByRole('article').first()).toBeInViewport()
})
