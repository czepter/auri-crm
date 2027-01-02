import { expect, test } from '@playwright/test'
import { arrive } from './helpers'

test('keeps an introduction typed right before sending by mail', async ({ page }) => {
  const errors: string[] = []
  page.on('pageerror', (error) => errors.push(error.message))

  await arrive(page)
  await page.goto('/angebote/neu')

  const gate = page.getByRole('dialog')
  if (await gate.waitFor({ timeout: 5000 }).then(() => true, () => false)) {
    for (const [id, value] of Object.entries({ firma: 'E2E Studio', vertretung: 'E2E', strasse: 'Weg 1', plz: '07743', stadt: 'Jena', steuernr: '162/123/45678' })) {
      const field = gate.locator(`#p-${id}`)
      if (await field.isVisible()) await field.fill(value)
    }
    await gate.getByRole('button', { name: /Speichern|Weiter/ }).click()
    await expect(gate).toBeHidden()
  }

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
