import { expect, test } from '@playwright/test'
import { signIn } from './helpers'

test('the project screen shows its cards and an activity trace', async ({ page }) => {
  await signIn(page)

  // C-02 (#236) gave Projects/* the list it never had, so the way in is the
  // list rather than the board — the board leads to the inquiry now (C-08).
  // The booking, not the seeder's inquiry: CaseController::index lists
  // booked projects only, and an inquiry belongs on the board at /anfragen.
  await page.goto('/projekte')
  await page.getByRole('link', { name: /E2E Buchung/ }).first().click()

  await expect(page.getByRole('heading', { name: 'Termine' })).toBeVisible()

  // The seeded project carries no audit history of its own, so the trace
  // starts empty. Toggling the portal switch in the head writes a
  // project.portal_shown/hidden row through AuditLogger, which is enough real
  // activity to prove the trace renders from the prop rather than
  // being empty by construction.
  await page.getByRole('switch', { name: 'Portal' }).click()

  await page.getByRole('link', { name: 'Info', exact: true }).click()

  await expect(page.getByText(/Portal (freigegeben|verborgen)/)).toBeVisible()
})

test('Zahlungen: Ratenzeile bei 1280 px lesbar (AURIC-367)', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 })
  await signIn(page)
  await page.goto('/projekte')
  await page.getByRole('link', { name: /E2E Buchung/ }).first().click()

  const panel = page.locator('section', { has: page.getByRole('heading', { name: 'Zahlungen', exact: true }) })
  await expect(panel.getByText('Keine Rechnung').first()).toBeVisible()

  const rows = await panel.locator('b').evaluateAll((names) => names.map((name) => {
    const text = (el: Element) => {
      const range = document.createRange()
      range.selectNodeContents(el)
      return range.getBoundingClientRect()
    }
    const hits = (a: DOMRect, b: DOMRect) => a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom
    const own = [text(name), text(name.nextElementSibling!)]
    const others = [...name.parentElement!.parentElement!.children].slice(1).map((el) => el.getBoundingClientRect())
    return {
      name: name.textContent,
      cut: name.scrollWidth > name.clientWidth,
      overlap: own.some((a) => others.some((b) => b.width > 0 && hits(a, b))),
    }
  }))

  expect(rows.length).toBeGreaterThan(0)
  for (const row of rows) expect(row, row.name ?? '').toMatchObject({ cut: false, overlap: false })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
})
