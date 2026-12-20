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

test('the canvas pans and zooms while toolbar and cards stay put around the panel', async ({ page }) => {
  await page.setViewportSize({ width: 1600, height: 900 })
  await signIn(page)
  await page.goto('/einstellungen/automationen')
  await page.getByRole('link', { name: 'Anfrage', exact: true }).first().click()

  const cards = page.getByRole('article')
  const boxes = async () => Promise.all((await cards.all()).map((card) => card.boundingBox()))
  const toolbar = page.locator('[data-canvas-toolbar]')
  const panel = page.getByRole('complementary', { name: 'Schritt bearbeiten' })

  const bar = await toolbar.boundingBox()
  await page.keyboard.press('0')
  await expect(toolbar).toContainText('100 %')
  for (const [button, times, label] of [['Verkleinern', 2, '50 %'], ['Vergrößern', 6, '200 %']] as const) {
    for (let i = 0; i < times; i++) await page.getByRole('button', { name: button }).click()
    await expect(toolbar).toContainText(label)
    expect(await toolbar.boundingBox()).toEqual(bar)
  }
  await page.keyboard.press('0')
  await expect(toolbar).toContainText('100 %')

  const first = await cards.first().boundingBox()
  const canvas = page.getByRole('main')
  const area = (await canvas.boundingBox())!
  await page.mouse.move(area.x + 116, area.y + area.height / 2)
  await page.mouse.down()
  await page.mouse.move(area.x + 16, area.y + area.height / 2 + 40, { steps: 5 })
  await page.mouse.up()
  expect((await cards.first().boundingBox())!.x).toBeCloseTo(first!.x - 100, 0)
  await page.mouse.wheel(0, 40)
  await expect.poll(async () => (await cards.first().boundingBox())!.y).toBeCloseTo(first!.y, 0)

  const stays = async () => {
    const before = await boxes()
    const clear = before.findIndex((box, i) => i > 0 && box!.x + box!.width < 1600 - 600 && box!.y > area.y && box!.y + box!.height < area.y + area.height)
    expect(clear).toBeGreaterThan(-1)
    await cards.nth(clear).click()
    await expect(panel).toBeVisible()
    expect(await boxes()).toEqual(before)
    await page.keyboard.press('Escape')
    await expect(panel).toBeHidden()
    expect(await boxes()).toEqual(before)
    await cards.nth(clear).click()
    await expect(panel).toBeVisible()
    expect(await boxes()).toEqual(before)
    await page.keyboard.press('Escape')
  }

  await stays()
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await stays()

  await page.setViewportSize({ width: 1280, height: 900 })
  const trigger = cards.first()
  expect((await trigger.boundingBox())!.x + (await trigger.boundingBox())!.width).toBeGreaterThan(1280 - 600)
  await trigger.click()
  await expect.poll(async () => { const box = (await trigger.boundingBox())!; return box.x + box.width }).toBeLessThanOrEqual(1280 - 600 + 1)
})
