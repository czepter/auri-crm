import { expect, test } from '@playwright/test'
import { arrive } from './helpers'

test('shows the date of service of a project picked in the search', async ({ page }) => {
  await arrive(page)
  await page.goto('/rechnungen/neu')

  const gate = page.getByRole('dialog')
  if (await gate.waitFor({ timeout: 3000 }).then(() => true, () => false)) {
    for (const [id, value] of Object.entries({ firma: 'E2E Studio', vertretung: 'E2E', strasse: 'Weg 1', plz: '07743', stadt: 'Jena', steuernr: '162/123/45678' })) {
      const field = gate.locator(`#p-${id}`)
      if (await field.isVisible()) await field.fill(value)
    }
    await gate.getByRole('button', { name: /Speichern|Weiter/ }).click()
    await expect(gate).toBeHidden()
  }

  await page.getByRole('searchbox').first().fill('Meier')
  await page.getByRole('button', { name: /Meier & Kowalski — Hochzeit/ }).first().click()

  await expect(page.getByLabel('Leistungsdatum')).toHaveValue('14.06.2026')
})
