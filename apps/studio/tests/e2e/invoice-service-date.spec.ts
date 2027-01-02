import { expect, test } from '@playwright/test'
import { arrive, passInvoiceGate } from './helpers'

test('shows the date of service of a project picked in the search', async ({ page }) => {
  await arrive(page)
  await page.goto('/rechnungen/neu')

  await passInvoiceGate(page)

  await page.getByRole('searchbox').first().fill('Meier')
  await page.getByRole('button', { name: /Meier & Kowalski — Hochzeit/ }).first().click()

  await expect(page.getByLabel('Leistungsdatum')).toHaveValue('14.06.2026')
})
