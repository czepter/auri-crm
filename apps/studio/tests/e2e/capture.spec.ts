import { expect, test } from '@playwright/test'
import { signIn } from './helpers'

test('an inquiry captured in three steps lands on the board', async ({ page }) => {
  await signIn(page)

  await page.goto('/anfragen/neu')

  // The search runs first and its text becomes the new contact's name.
  await page.getByRole('searchbox').fill('Annika Steffens')
  await page.getByRole('button', { name: 'Neuen Kontakt anlegen' }).click()

  // C-09 (#244): one row per person. The partner is a second row, added
  // where they belong, with their own way of being reached.
  // `exact` on both: getByLabel matches substrings.
  await page.getByLabel('Telefon', { exact: true }).first().fill('0171 3948820')
  await page.getByRole('button', { name: '+ Person' }).click()
  await page.getByLabel('Name', { exact: true }).last().fill('Ruben Falk')
  await page.getByRole('button', { name: 'Weiter', exact: true }).click()

  // The browser's back button walks the steps and keeps what was typed.
  await expect(page.getByRole('heading', { name: 'Termin' })).toBeFocused()
  await page.goBack()
  await expect(page.getByLabel('Name', { exact: true }).last()).toHaveValue('Ruben Falk')
  await page.getByRole('button', { name: 'Weiter', exact: true }).click()

  await page.getByLabel('Haupttermin').fill('2026-06-14')
  await page.getByRole('button', { name: 'Weiter', exact: true }).click()
  await page.getByRole('button', { name: 'Anfrage anlegen' }).click()

  await expect(page).toHaveURL(/\/anfragen\/\w{24}$/)
  await page.goto('/anfragen')
  // C-07 (#241): the board is list columns now — a case is a row, not a card
  // with a heading on it.
  await expect(page.getByText('Annika Steffens & Ruben Falk')).toBeVisible()
})

test('a taken date warns without blocking the save', async ({ page }) => {
  await signIn(page)

  await page.goto('/anfragen/neu')

  await page.getByRole('searchbox').fill('Testpaar')
  await page.getByRole('button', { name: 'Neuen Kontakt anlegen' }).click()
  await page.getByRole('button', { name: 'Weiter', exact: true }).click()

  // Seeded by DemoCrmSeeder: Gut Basthorst is already taken on this date.
  await page.getByLabel('Haupttermin').fill('2026-06-14')

  // Names the seeded project, so the assertion says which collision it means.
  // C-09 (#244): a booked day says so — the wording separates a competing
  // inquiry from a day the studio has committed.
  await expect(page.getByText(/^(Belegt|Gebucht) — Meier & Kowalski/)).toBeVisible()

  // The point of the screen: the warning does not stop the save.
  await page.getByRole('button', { name: 'Weiter', exact: true }).click()
  await page.getByRole('button', { name: 'Anfrage anlegen' }).click()
  await expect(page).toHaveURL(/\/anfragen\/\w{24}$/)
  await page.goto('/anfragen')
  await expect(page.getByText('Testpaar', { exact: true })).toBeVisible()
})

test('after "Anlegen und nächste" the address and the back button follow the new inquiry', async ({ page }) => {
  await signIn(page)
  await page.goto('/anfragen/neu')

  const posts: string[] = []
  page.on('request', (request) => request.method() === 'POST' && request.url().endsWith('/anfragen') && posts.push(request.url()))

  await page.getByRole('searchbox').fill('Lena Brandt')
  await page.getByRole('button', { name: 'Neuen Kontakt anlegen' }).click()
  await page.getByRole('button', { name: 'Weiter', exact: true }).click()
  await page.getByRole('button', { name: 'Weiter', exact: true }).click()
  await expect(page).toHaveURL(/#schritt-3$/)
  await page.getByRole('button', { name: 'Anlegen und nächste' }).click()

  await expect(page.getByRole('heading', { name: 'Kontakt' })).toBeVisible()
  await expect(page).toHaveURL(/\/anfragen\/neu$/)

  await page.getByRole('searchbox').fill('Jonas Ost')
  await page.getByRole('button', { name: 'Neuen Kontakt anlegen' }).click()
  await page.getByRole('button', { name: 'Weiter', exact: true }).click()
  await page.getByRole('button', { name: 'Weiter', exact: true }).click()
  await expect(page).toHaveURL(/#schritt-3$/)

  await page.goBack()
  await expect(page.getByRole('heading', { name: 'Termin' })).toBeVisible()
  await page.goBack()
  await expect(page.getByRole('heading', { name: 'Kontakt' })).toBeVisible()
  await expect(page).toHaveURL(/\/anfragen\/neu$/)
  await expect(page.getByLabel('Name', { exact: true })).toHaveValue('Jonas Ost')

  await page.goBack()
  await expect(page.getByLabel('Projektname')).not.toHaveValue(/Lena Brandt/)
  expect(posts).toHaveLength(1)
})
