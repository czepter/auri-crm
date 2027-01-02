import { expect, test } from '@playwright/test'
import { arrive, passInvoiceGate } from './helpers'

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
