import { expect, test } from '@playwright/test'
import { signInWithMfa } from './helpers'

test('a staff user with MFA is challenged before reaching the dashboard', async ({ page }) => {
  await signInWithMfa(page)

  await expect(page.getByRole('heading', { name: 'Übersicht' })).toBeVisible()
})
