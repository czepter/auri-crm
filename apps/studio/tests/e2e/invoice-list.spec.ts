import { expect, test, type Page } from '@playwright/test'
import { signIn } from './helpers'

// Headless hides scrollbars, which would hand the list 15 px it does not have.
test.use({
  viewport: { width: 1440, height: 900 },
  launchOptions: { ignoreDefaultArgs: ['--hide-scrollbars'] },
})

function pdf(label: string): Buffer {
  return Buffer.from(`%PDF-1.4
1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj
2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj
3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]>>endobj
%${label}
trailer<</Root 1 0 R>>
%%EOF
`)
}

async function uploadOverdue(page: Page): Promise<void> {
  const number = `2026-${Date.now().toString(36).slice(-4).toUpperCase()}`
  const token = (await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value
  const response = await page.request.post('/rechnungen/hochladen', {
    headers: { 'X-XSRF-TOKEN': decodeURIComponent(token) },
    maxRedirects: 0,
    multipart: {
      number,
      issued_on: '2026-06-09',
      due_on: '2026-06-23',
      total: '1190000',
      vat_rate: '1900',
      'contact[name]': 'Meier & Kowalski',
      file: { name: 'rechnung.pdf', mimeType: 'application/pdf', buffer: pdf(number) },
    },
  })

  expect(response.headers().location).toMatch(/\/rechnungen\/(?!hochladen)[^/]+$/)
}

test('Rechnungsliste läuft nicht seitlich über', async ({ page }) => {
  await signIn(page)
  await uploadOverdue(page)
  await page.goto('/rechnungen')
  const actions = page.getByRole('button', { name: 'Weitere Aktionen' }).last()
  await expect(actions).toBeVisible()
  await page.evaluate(() => document.fonts.ready)

  for (const width of [1280, 1440, 1560]) {
    await page.setViewportSize({ width, height: 900 })
    const { scrollWidth, clientWidth } = await page.evaluate(() => ({
      scrollWidth: document.documentElement.scrollWidth,
      clientWidth: document.documentElement.clientWidth,
    }))
    expect.soft(scrollWidth, `${width}: Seite`).toBeLessThanOrEqual(clientWidth)
    const box = (await actions.boundingBox())!
    expect.soft(box.x + box.width, `${width}: Weitere Aktionen`).toBeLessThanOrEqual(clientWidth)
  }
})
