import { expect, test, type Page } from '@playwright/test'
import { signIn } from './helpers'

test('a step added on the canvas can be taken back', async ({ page }) => {
  await signIn(page)

  await page.goto('/workflows')
  await page.getByRole('link', { name: 'Anfrage', exact: true }).first().click()
  await expect(page.getByRole('heading', { level: 1, name: 'Anfrage' })).toBeVisible()

  const steps = page.getByRole('article')
  const before = await steps.count()

  await expect(page.getByRole('button', { name: 'Schritt einfügen' })).toHaveCount(0)
  await expect(page.getByText('Version 1', { exact: true })).toBeVisible()
  await expect(page.getByText('Version 1 ist veröffentlicht und schreibgeschützt.')).toBeVisible()
  await expect(page.getByText(/aktiv/i)).toHaveCount(0)
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await expect(page.getByRole('button', { name: 'Veröffentlichen', exact: true })).toBeVisible()

  await page.getByRole('button', { name: 'Schritt einfügen' }).first().click()
  await page.getByRole('menuitem', { name: 'Notiz' }).click()
  await expect(steps).toHaveCount(before + 1)
  await expect(page.getByText('Pflichtfeld')).toHaveCount(0)
  await expect(page.getByText('Text fehlt')).toHaveCount(0)

  await page.getByRole('button', { name: '1 Fehler' }).click()
  await expect(page.locator('article[aria-current]')).toContainText('Text fehlt')
  await expect(page.getByRole('complementary')).toContainText('Text fehlt')

  await page.getByRole('button', { name: 'Rückgängig' }).click()
  await expect(steps).toHaveCount(before)
})

test('a seeded workflow runs a test and publishes a new version', async ({ page }) => {
  await signIn(page)

  await page.goto('/workflows')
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

  await page.goto('/workflows')
  await page.getByRole('link', { name: 'Lieferung', exact: true }).first().click()

  await expect(page.getByRole('article').first()).toBeInViewport()
})

test('the canvas pans and zooms while toolbar and cards stay put around the panel', async ({ page }) => {
  await page.setViewportSize({ width: 1600, height: 900 })
  await signIn(page)
  await page.goto('/workflows')
  await page.getByRole('link', { name: 'Anfrage', exact: true }).first().click()

  const cards = page.getByRole('article')
  const boxes = async () => Promise.all((await cards.all()).map((card) => card.boundingBox()))
  const toolbar = page.locator('[data-canvas-toolbar]')
  const panel = page.getByRole('complementary', { name: 'Schritt bearbeiten' })
  const canvas = page.getByRole('main')

  const bar = await toolbar.boundingBox()
  for (const [name, label] of [['Vergrößern', '200 %'], ['Verkleinern', '25 %'], ['Vergrößern', '50 %']] as const) {
    const button = page.getByRole('button', { name })
    while ((await toolbar.textContent())?.includes(label) === false && (await button.isEnabled())) await button.click()
    await expect(toolbar).toContainText(label)
    expect(await toolbar.boundingBox()).toEqual(bar)
  }
  await page.getByRole('button', { name: 'Einpassen' }).click()
  await expect(cards.first()).toBeInViewport()

  const area = (await canvas.boundingBox())!
  const free = await page.evaluate(({ x, y, width, height }) => {
    for (let py = y + 8; py < y + height - 8; py += 16) {
      for (let px = x + 8; px < x + width / 2; px += 16) {
        const el = document.elementFromPoint(px, py)
        // The canvas pans from anything but cards, controls and overlays (WorkflowCanvas FREE), tree rows included.
        if (el && !el.closest('button, a, input, textarea, select, [data-node-id], [data-canvas-overlay], [role="menu"]')) return { x: px, y: py }
      }
    }
    return null
  }, area)
  expect(free).not.toBeNull()
  // Einpassen glides for 200 ms; measure once the card has come to rest.
  await expect.poll(async () => {
    const before = (await cards.first().boundingBox())!.x
    await page.waitForTimeout(50)
    return (await cards.first().boundingBox())!.x - before
  }).toBe(0)
  const first = (await cards.first().boundingBox())!
  await page.mouse.move(free!.x, free!.y)
  await page.mouse.down()
  await page.mouse.move(free!.x + 100, free!.y, { steps: 5 })
  await page.mouse.up()
  expect((await cards.first().boundingBox())!.x).toBeCloseTo(first.x + 100, 0)
  await page.mouse.wheel(0, 40)
  await expect.poll(async () => (await cards.first().boundingBox())!.y).toBeCloseTo(first.y - 40, 0)

  const visible = (box: { x: number; y: number; width: number; height: number } | null, right: number) =>
    !!box && box.x > area.x && box.x + box.width < right && box.y > area.y && box.y + box.height < area.y + area.height - 160

  const stays = async () => {
    const before = await boxes()
    const clear = before.findIndex((box) => visible(box, area.x + area.width - 600))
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
    await expect(panel).toBeHidden()
  }

  await stays()
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await stays()

  await page.setViewportSize({ width: 1280, height: 900 })
  const covered = (await boxes()).findIndex((box) => visible(box, 1280) && box!.x + box!.width > 1280 - 600)
  expect(covered).toBeGreaterThan(-1)
  await cards.nth(covered).click()
  await expect.poll(async () => { const box = (await cards.nth(covered).boundingBox())!; return box.x + box.width }).toBeLessThanOrEqual(1280 - 600 + 1)
})

test('a mail is written full screen', async ({ page }) => {
  await signIn(page)
  await page.setViewportSize({ width: 1280, height: 720 })
  await page.goto('/workflows')
  await page.getByRole('link', { name: 'Anfrage', exact: true }).first().click()

  const card = page.locator('[data-node-id="eingang"]')
  const editor = page.getByRole('dialog', { name: 'Mail an Kunden' })
  const text = editor.getByLabel('Text', { exact: true })

  await card.focus()
  await card.dblclick()
  await expect(editor.getByRole('button', { name: 'Zurück zum Workflow' })).toBeVisible()
  await expect(text).toBeDisabled()
  await expect(editor.getByText('Anrede wird automatisch ergänzt')).toBeInViewport()
  await page.keyboard.press('Escape')
  await expect(editor).toBeHidden()

  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await card.click()
  await page.getByRole('complementary', { name: 'Schritt bearbeiten' }).getByRole('button', { name: 'Text bearbeiten' }).click()
  await text.fill('Hallo {Vorname},\n\nbis bald.')
  await expect(editor.getByText('Getippte Anrede wird beim Senden ersetzt')).toBeInViewport()
  await text.fill('Hallo {Vorname}, bis bald.')
  await page.keyboard.press('Escape')
  await page.getByRole('alertdialog').getByRole('button', { name: 'Übernehmen' }).click()
  await expect(editor).toBeHidden()
  await expect(page.getByRole('complementary', { name: 'Schritt bearbeiten' })).toContainText('bis bald.')
})

test('the header keeps title and error badge readable when it gets narrow', async ({ page }) => {
  await signIn(page)
  await page.setViewportSize({ width: 1024, height: 900 })
  await page.goto('/workflows')
  await page.getByRole('link', { name: 'Anfrage', exact: true }).first().click()
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await page.getByRole('button', { name: 'Schritt einfügen' }).first().click()
  await page.getByRole('menuitem', { name: 'Notiz' }).click()

  const header = page.locator('header').first()
  await expect(header.getByRole('button', { name: 'Testlauf' })).toBeHidden()
  await header.getByRole('button', { name: 'Mehr' }).click()
  await expect(page.getByRole('menuitem', { name: 'Testlauf' })).toBeVisible()
  await page.keyboard.press('Escape')

  await page.setViewportSize({ width: 640, height: 900 })
  const badge = header.getByRole('button', { name: '1 Fehler' })
  await expect(badge).toBeVisible()
  expect((await badge.boundingBox())!.height).toBeLessThan(32)
  expect((await header.getByRole('heading', { level: 1 }).boundingBox())!.width).toBeGreaterThanOrEqual(96)
})

test('the editor fits a 375 px phone without sideways scrolling', async ({ page }) => {
  await signIn(page)
  await page.setViewportSize({ width: 375, height: 812 })

  await page.goto('/workflows')
  await page.getByRole('link', { name: 'Angebot', exact: true }).first().click()
  const heading = page.getByRole('heading', { level: 1, name: 'Angebot' })
  await expect(heading).toBeVisible()

  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(375)
  expect(await heading.evaluate((el) => el.scrollWidth <= el.clientWidth)).toBe(true)
  const close = (await page.locator('header').first().getByRole('button', { name: 'Schließen' }).boundingBox())!
  expect(close.x + close.width).toBeLessThanOrEqual(375)
})

test('a new workflow asks for its name', async ({ page }) => {
  await signIn(page)

  await page.goto('/workflows')
  await page.getByRole('button', { name: 'Neuer Workflow' }).click()
  await page.getByLabel('Name').fill('Testablauf')
  await page.getByRole('button', { name: 'Anlegen' }).click()

  await expect(page.getByRole('heading', { level: 1, name: 'Testablauf' })).toBeVisible()
})

test('a never published workflow is deleted from the list', async ({ page }) => {
  await signIn(page)
  await page.goto('/workflows')
  await page.getByRole('button', { name: 'Neuer Workflow' }).click()
  await page.getByLabel('Name').fill('Löschprobe')
  await page.getByRole('button', { name: 'Anlegen' }).click()
  await expect(page.getByRole('heading', { level: 1, name: 'Löschprobe' })).toBeVisible()

  await page.goto('/workflows')
  const rows = page.getByRole('link', { name: 'Löschprobe', exact: true })
  await expect(rows.first()).toBeVisible()
  const before = await rows.count()

  await page.getByRole('button', { name: 'Aktionen für Löschprobe' }).first().click()
  await page.getByRole('menuitem', { name: 'Löschen' }).click()
  const request = page.waitForRequest((r) => r.method() === 'DELETE' && /\/workflows\/[^/]+$/.test(r.url()))
  await page.getByRole('alertdialog').getByRole('button', { name: 'Löschen' }).click()
  await request
  await expect(rows).toHaveCount(before - 1)
})

test('a workflow without runs says so, its back link fits a thumb', async ({ page }) => {
  await signIn(page)
  await page.setViewportSize({ width: 375, height: 812 })
  await page.goto('/workflows')
  await page.getByRole('button', { name: 'Neuer Workflow' }).click()
  await page.getByLabel('Name').fill('Ohne Läufe')
  await page.getByRole('button', { name: 'Anlegen' }).click()
  await expect(page.getByRole('heading', { level: 1, name: 'Ohne Läufe' })).toBeVisible()

  await page.goto(`${new URL(page.url()).pathname}/laeufe`)
  await expect(page.getByText('Dieser Workflow ist noch nicht gelaufen.', { exact: false })).toBeVisible()
  const back = (await page.getByRole('link', { name: 'Workflows', exact: true }).last().boundingBox())!
  expect(back.height).toBeGreaterThanOrEqual(44)
})

async function newWorkflow(page: Page, name: string): Promise<string> {
  await page.setViewportSize({ width: 1600, height: 900 })
  await signIn(page)
  await page.goto('/workflows')
  await page.getByRole('button', { name: 'Neuer Workflow' }).click()
  await page.getByLabel('Name').fill(name)
  await page.getByRole('button', { name: 'Anlegen' }).click()
  await expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
  return new URL(page.url()).pathname
}

async function secondTab(page: Page, path: string): Promise<Page> {
  const tab = await page.context().newPage()
  await tab.setViewportSize({ width: 1600, height: 900 })
  await tab.goto(path)
  return tab
}

async function addNote(page: Page, text: string) {
  await page.getByRole('button', { name: 'Schritt einfügen' }).first().click()
  await page.getByRole('menuitem', { name: 'Notiz' }).click()
  await page.getByRole('article', { name: /, Notiz$/ }).first().click()
  await page.getByRole('complementary', { name: 'Schritt bearbeiten' }).getByLabel('Text').fill(text)
  await page.keyboard.press('Escape')
}

/** Resolves once the redirect after the request has brought the new props. */
const answered = (page: Page, method: string) =>
  page.waitForResponse((r) => r.request().method() === 'GET' && r.request().redirectedFrom()?.method() === method)

/** Resolves once the tab's save is answered and, when it went through, the reload after it has brought the new props. */
function saveAnswered(page: Page) {
  const reload = page.waitForResponse((r) => r.request().method() === 'GET' && r.request().headers()['x-inertia-partial-data'] !== undefined)
  reload.catch(() => {})
  return page.waitForResponse((r) => r.request().method() === 'PUT').then(async (r) => {
    if (r.ok()) await reload
  })
}

async function saveDraft(page: Page) {
  const done = saveAnswered(page)
  await page.getByRole('button', { name: 'Als Entwurf speichern' }).click()
  await done
}

async function toggle(page: Page) {
  const done = answered(page, 'PATCH')
  await page.locator('header').first().getByRole('switch').click()
  await done
}

async function publishFrom(page: Page) {
  await page.getByRole('button', { name: 'Veröffentlichen', exact: true }).click()
  const done = answered(page, 'POST')
  await page.getByRole('alertdialog').getByRole('button', { name: /veröffentlichen$/ }).click()
  await done
}

/** What the server holds, read from a fresh tab. */
async function stored(page: Page, path: string) {
  const tab = await page.context().newPage()
  await tab.goto(path)
  const workflow = await tab.evaluate(() => {
    const el = document.querySelector('script[data-page]') ?? document.querySelector('[data-page]')
    return JSON.parse(el?.textContent?.trim() ? el.textContent : el!.getAttribute('data-page')!).props.workflow
  })
  await tab.close()
  return {
    notes: (workflow.graph.nodes as { params: { kind?: string; text?: string } }[]).filter((n) => n.params.kind === 'note').map((n) => n.params.text),
    publishedVersion: workflow.publishedVersion as number | null,
    draftVersion: workflow.draftVersion as number | null,
    mode: workflow.mode as string,
  }
}

const conflict = (page: Page) => page.getByText('Entwurf wurde inzwischen geändert')

test('a stale tab never overwrites the newer draft, however often it saves', async ({ page }) => {
  const path = await newWorkflow(page, 'Zwei Tabs speichern')
  const stale = await secondTab(page, path)

  await addNote(page, 'Aus Tab 1')
  await saveDraft(page)

  await addNote(stale, 'Aus Tab 2')
  for (let click = 0; click < 3; click++) {
    await saveDraft(stale)
    expect((await stored(page, path)).notes).toEqual(['Aus Tab 1'])
  }
  await expect(conflict(stale).first()).toBeVisible()
  await expect(stale.getByRole('article').filter({ hasText: 'Aus Tab 2' })).toBeVisible()

  await stale.getByRole('button', { name: 'Neueren Stand laden' }).first().click()
  await expect(stale.getByRole('alertdialog')).toContainText('Deine ungespeicherten Änderungen gehen dabei verloren.')
  await stale.getByRole('alertdialog').getByRole('button', { name: 'Neueren Stand laden' }).click()
  await expect(stale.getByRole('article').filter({ hasText: 'Aus Tab 1' })).toBeVisible()
  await expect(stale.getByRole('article').filter({ hasText: 'Aus Tab 2' })).toHaveCount(0)

  await addNote(stale, 'Nach dem Laden')
  await saveDraft(stale)
  expect((await stored(page, path)).notes.sort()).toEqual(['Aus Tab 1', 'Nach dem Laden'])
})

test('two tabs on the same base save at once: one wins, the other gets the conflict and overwrites nothing', async ({ page }) => {
  const path = await newWorkflow(page, 'Gleichzeitig speichern')
  const other = await secondTab(page, path)
  await addNote(page, 'Aus Tab 1')
  await addNote(other, 'Aus Tab 2')

  const done = [saveAnswered(page), saveAnswered(other)]
  await Promise.all([
    page.getByRole('button', { name: 'Als Entwurf speichern' }).click(),
    other.getByRole('button', { name: 'Als Entwurf speichern' }).click(),
  ])
  await Promise.all(done)

  const notes = (await stored(page, path)).notes
  expect([['Aus Tab 1'], ['Aus Tab 2']]).toContainEqual(notes)
  const [winner, loser] = notes[0] === 'Aus Tab 1' ? [page, other] : [other, page]
  const saveButton = (tab: Page) => tab.getByRole('button', { name: 'Als Entwurf speichern' })
  await expect(conflict(loser).first()).toBeVisible()
  await expect(saveButton(loser)).toBeEnabled()
  await expect(conflict(winner)).toHaveCount(0)
  await expect(saveButton(winner)).toBeDisabled()

  await addNote(winner, 'Weiter')
  await saveDraft(winner)
  await expect(conflict(winner)).toHaveCount(0)
  expect((await stored(page, path)).notes.sort()).toEqual([...notes, 'Weiter'].sort())
})

test('a save without a readable answer keeps the changes and the base, without an error window', async ({ page }) => {
  const path = await newWorkflow(page, 'Speichern ohne Antwort')
  await addNote(page, 'Eins')
  const notSaved = page.getByText('Entwurf nicht gespeichert')
  const saveButton = page.getByRole('button', { name: 'Als Entwurf speichern' })

  await page.route('**/entwurf', (route) => route.fulfill({ status: 500, body: 'Server Error' }), { times: 1 })
  await saveButton.click()
  await expect(notSaved).toBeVisible()
  await expect(saveButton).toBeEnabled()
  await expect(page.locator('iframe')).toHaveCount(0)
  expect((await stored(page, path)).notes).toEqual([])
  await expect(notSaved).toHaveCount(0, { timeout: 10_000 })

  // The save lands, its answer does not: the tab keeps its old base, so the next save is refused instead of taken as current.
  await page.route('**/entwurf', async (route) => {
    await route.fetch({ maxRedirects: 0 })
    await route.abort()
  }, { times: 1 })
  await saveButton.click()
  await expect(notSaved).toBeVisible()
  await expect(saveButton).toBeEnabled()
  await expect(page.locator('iframe')).toHaveCount(0)
  expect((await stored(page, path)).notes).toEqual(['Eins'])

  await addNote(page, 'Zwei')
  await saveDraft(page)
  await expect(conflict(page).first()).toBeVisible()
  expect((await stored(page, path)).notes).toEqual(['Eins'])
})

test('switching a stale tab on and off keeps its first save from overwriting', async ({ page }) => {
  const path = await newWorkflow(page, 'Zwei Tabs schalten')
  const stale = await secondTab(page, path)

  await addNote(page, 'Aus Tab 1')
  await saveDraft(page)

  await addNote(stale, 'Aus Tab 2')
  await toggle(stale)
  await toggle(stale)
  await saveDraft(stale)

  expect((await stored(page, path)).notes).toEqual(['Aus Tab 1'])
  await expect(conflict(stale).first()).toBeVisible()
})

const unpublished = { notes: ['Aus Tab 1'], publishedVersion: null, draftVersion: 1, mode: 'off' }

test('a stale tab without changes cannot publish the newer draft it does not show', async ({ page }) => {
  const path = await newWorkflow(page, 'Veraltet veröffentlichen')
  const stale = await secondTab(page, path)

  await addNote(page, 'Aus Tab 1')
  await saveDraft(page)

  for (let click = 0; click < 2; click++) {
    await publishFrom(stale)
    expect(await stored(page, path)).toEqual(unpublished)
  }
  await expect(conflict(stale).first()).toBeVisible()
})

test('a stale tab cannot publish its own changes after a conflict', async ({ page }) => {
  const path = await newWorkflow(page, 'Nach Konflikt veröffentlichen')
  const stale = await secondTab(page, path)

  await addNote(page, 'Aus Tab 1')
  await saveDraft(page)

  await addNote(stale, 'Aus Tab 2')
  await saveDraft(stale)
  await expect(conflict(stale).first()).toBeVisible()
  for (let click = 0; click < 2; click++) {
    await stale.getByRole('button', { name: 'Veröffentlichen', exact: true }).click()
    const done = saveAnswered(stale)
    await stale.getByRole('alertdialog').getByRole('button', { name: /veröffentlichen$/ }).click()
    await done
    expect(await stored(page, path)).toEqual(unpublished)
  }
})

test('one tab saves, switches and publishes without a conflict', async ({ page }) => {
  const path = await newWorkflow(page, 'Ein Tab')

  await addNote(page, 'Erste')
  await saveDraft(page)
  await addNote(page, 'Zweite')
  await saveDraft(page)
  await toggle(page)
  await addNote(page, 'Dritte')
  await saveDraft(page)
  await toggle(page)
  await addNote(page, 'Vierte')
  await publishFrom(page)

  await expect(page.getByText('Version 1 ist veröffentlicht und schreibgeschützt.')).toBeVisible()
  await expect(conflict(page)).toHaveCount(0)
  const after = await stored(page, path)
  expect(after.publishedVersion).toBe(1)
  expect(after.notes.sort()).toEqual(['Dritte', 'Erste', 'Vierte', 'Zweite'])
})

test('a branch goes with the steps of both its paths once confirmed, cancel keeps it', async ({ page }) => {
  await newWorkflow(page, 'Zweig löschen')
  await page.getByRole('button', { name: 'Schritt einfügen' }).first().click()
  await page.getByRole('menuitem', { name: 'Wenn / Sonst' }).click()
  const cards = page.getByRole('article')
  const branch = page.getByRole('article', { name: /, Wenn \/ Sonst$/ })
  await expect(branch).toHaveCount(1)
  const before = await cards.count()

  const ask = async () => {
    await branch.getByRole('button', { name: 'Menü für Wenn / Sonst' }).click()
    await page.getByRole('menuitem', { name: 'Löschen' }).click()
  }
  const dialog = page.getByRole('alertdialog')

  await ask()
  await dialog.getByRole('button', { name: 'Abbrechen' }).click()
  await expect(dialog).toBeHidden()
  await expect(cards).toHaveCount(before)

  await ask()
  const removed = Number(/(\d+) Schritte in beiden Zweigen/.exec((await dialog.textContent()) ?? '')?.[1])
  await dialog.getByRole('button', { name: 'Löschen' }).click()
  await expect(branch).toHaveCount(0)
  await expect(cards).toHaveCount(before - 1 - removed)

  await saveDraft(page)
  await page.reload()
  await expect(cards).toHaveCount(before - 1 - removed)
  await expect(branch).toHaveCount(0)
})

test('empty text steps stay on the canvas after a reload and keep their errors', async ({ page }) => {
  await newWorkflow(page, 'Leere Notiz')
  for (const block of ['Notiz', 'Aufgabe']) {
    await page.getByRole('button', { name: 'Schritt einfügen' }).first().click()
    await page.getByRole('menuitem', { name: block }).click()
  }
  await saveDraft(page)

  const errors: string[] = []
  page.on('pageerror', (error) => errors.push(error.message))
  await page.reload()

  const note = page.getByRole('article', { name: /, Notiz$/ })
  await expect(note).toBeVisible()
  await expect(page.getByRole('article', { name: /, Aufgabe$/ })).toBeVisible()
  await expect(page.getByRole('button', { name: '2 Fehler' })).toBeVisible()

  await note.click()
  await page.getByRole('complementary', { name: 'Schritt bearbeiten' }).getByLabel('Text').fill('Jetzt mit Text')
  await page.keyboard.press('Escape')
  await expect(page.getByRole('button', { name: '1 Fehler' })).toBeVisible()
  await page.getByRole('button', { name: 'Rückgängig' }).click()
  await expect(page.getByRole('button', { name: '2 Fehler' })).toBeVisible()
  await note.getByRole('button', { name: 'Menü für Notiz' }).click()
  await page.getByRole('menuitem', { name: 'Löschen' }).click()
  await expect(note).toHaveCount(0)
  await saveDraft(page)
  expect(errors).toEqual([])
})

async function staleAfterPublish(page: Page, name: string): Promise<{ path: string; stale: Page }> {
  const path = await newWorkflow(page, name)
  await publishFrom(page)
  const stale = await secondTab(page, path)
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await stale.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await addNote(page, 'Aus Tab 1')
  await publishFrom(page)
  await expect(page.getByText('Version 2 ist veröffentlicht und schreibgeschützt.')).toBeVisible()
  await addNote(stale, 'Aus Tab 2')
  return { path, stale }
}

const liveTwo = { notes: ['Aus Tab 1'], publishedVersion: 2, draftVersion: null, mode: 'draft' }

test('a tab based on an older live version cannot save once a newer one is live', async ({ page }) => {
  const { path, stale } = await staleAfterPublish(page, 'Ohne Entwurf speichern')

  await saveDraft(stale)

  expect(await stored(page, path)).toEqual(liveTwo)
  await expect(conflict(stale).first()).toBeVisible()
  await expect(stale.getByRole('article').filter({ hasText: 'Aus Tab 2' })).toBeVisible()
})

test('a tab based on an older live version cannot publish once a newer one is live', async ({ page }) => {
  const { path, stale } = await staleAfterPublish(page, 'Ohne Entwurf veröffentlichen')

  await stale.getByRole('button', { name: 'Veröffentlichen', exact: true }).click()
  const done = saveAnswered(stale)
  await stale.getByRole('alertdialog').getByRole('button', { name: /veröffentlichen$/ }).click()
  await done

  expect(await stored(page, path)).toEqual(liveTwo)
  await expect(conflict(stale).first()).toBeVisible()
  await expect(stale.getByRole('article').filter({ hasText: 'Aus Tab 2' })).toBeVisible()
})

test('one tab edits a published workflow again and again without a conflict', async ({ page }) => {
  const path = await newWorkflow(page, 'Wieder bearbeiten')
  await publishFrom(page)
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await addNote(page, 'Erste')
  await saveDraft(page)
  await publishFrom(page)
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await addNote(page, 'Zweite')
  await saveDraft(page)

  await expect(conflict(page)).toHaveCount(0)
  expect(await stored(page, path)).toEqual({ notes: ['Zweite', 'Erste'], publishedVersion: 2, draftVersion: 3, mode: 'draft' })
})

async function openSeeded(page: Page, name: string): Promise<string> {
  await page.setViewportSize({ width: 1600, height: 900 })
  await signIn(page)
  await page.goto('/workflows')
  await page.getByRole('link', { name, exact: true }).first().click()
  await expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
  return new URL(page.url()).pathname
}

const toastButton = (page: Page, name: string) => page.locator('[data-sonner-toast]').getByRole('button', { name }).first()

/** Version 1 and 2 published, so version 1 is archived and can be restored. */
async function twoVersions(page: Page, name: string): Promise<string> {
  const path = await newWorkflow(page, name)
  await publishFrom(page)
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await addNote(page, 'Zweite')
  await publishFrom(page)
  await expect(page.getByText('Version 2 ist veröffentlicht und schreibgeschützt.')).toBeVisible()
  return path
}

async function restoreOne(page: Page) {
  await page.getByRole('button', { name: 'Versionen' }).click()
  await page.getByRole('button', { name: 'Wiederherstellen' }).click()
  const done = answered(page, 'POST')
  await page.getByRole('alertdialog').getByRole('button', { name: 'Wiederherstellen' }).click()
  await done
}

test('restoring loads the old version as a draft, after two saves without a reload', async ({ page }) => {
  const path = await twoVersions(page, 'Wiederherstellen als Entwurf')
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await addNote(page, 'Eins')
  await saveDraft(page)
  await addNote(page, 'Zwei')
  await saveDraft(page)

  await restoreOne(page)

  await expect(conflict(page)).toHaveCount(0)
  expect(await stored(page, path)).toEqual({ notes: [], publishedVersion: 2, draftVersion: 3, mode: 'draft' })
  await page.reload()
  await expect(page.getByText('Entwurf Version 3', { exact: true })).toBeVisible()
  await publishFrom(page)
  expect(await stored(page, path)).toEqual({ notes: [], publishedVersion: 3, draftVersion: null, mode: 'draft' })
})

test('a tab that does not know the newer draft cannot restore over it, however often it clicks', async ({ page }) => {
  const path = await twoVersions(page, 'Wiederherstellen veraltet')
  const stale = await secondTab(page, path)
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await addNote(page, 'Aus Tab 1')
  await saveDraft(page)
  const newer = { notes: ['Aus Tab 1', 'Zweite'], publishedVersion: 2, draftVersion: 3, mode: 'draft' }

  for (let click = 0; click < 2; click++) {
    await restoreOne(stale)
    expect(await stored(page, path)).toEqual(newer)
  }
  await expect(conflict(stale).first()).toBeVisible()
})

test('the restore dialog says what loading the version replaces, cancel keeps everything', async ({ page }) => {
  const path = await twoVersions(page, 'Wiederherstellen Texte')
  const dialog = page.getByRole('alertdialog')
  const ask = async (text: string) => {
    await page.getByRole('button', { name: 'Versionen' }).click()
    await page.getByRole('button', { name: 'Wiederherstellen' }).click()
    await expect(dialog.getByText(text, { exact: true })).toBeVisible()
    await dialog.getByRole('button', { name: 'Abbrechen' }).click()
    await expect(dialog).toBeHidden()
  }
  const load = 'Lädt Version 1 als Entwurf Version 3. Live geht er erst mit „Veröffentlichen“.'

  await ask(load)
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await addNote(page, 'Ungespeichert')
  await ask(`${load} Ungespeicherte Änderungen gehen verloren.`)
  await saveDraft(page)
  await ask(`${load} Ersetzt Entwurf Version 3.`)
  await addNote(page, 'Noch ungespeichert')
  await ask(`${load} Ersetzt Entwurf Version 3. Ungespeicherte Änderungen gehen verloren.`)

  await expect(page.getByRole('article').filter({ hasText: 'Noch ungespeichert' })).toBeVisible()
  expect(await stored(page, path)).toEqual({ notes: ['Ungespeichert', 'Zweite'], publishedVersion: 2, draftVersion: 3, mode: 'draft' })
})

async function discard(page: Page) {
  await page.getByRole('button', { name: 'Änderungen verwerfen' }).click()
  await expect(page.getByRole('alertdialog')).not.toContainText('anderen Tab')
  const done = answered(page, 'DELETE')
  await page.getByRole('alertdialog').getByRole('button', { name: 'Verwerfen' }).click()
  await done
}

test('discarding checks the base: a stale tab is refused twice, a current one discards after two saves', async ({ page }) => {
  const path = await newWorkflow(page, 'Verwerfen')
  await publishFrom(page)
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await addNote(page, 'Erste')
  await saveDraft(page)
  const stale = await secondTab(page, path)
  await addNote(page, 'Zweite')
  await saveDraft(page)
  const newer = { notes: ['Zweite', 'Erste'], publishedVersion: 1, draftVersion: 2, mode: 'draft' }

  for (let click = 0; click < 2; click++) {
    await discard(stale)
    expect(await stored(page, path)).toEqual(newer)
  }
  await expect(conflict(stale).first()).toBeVisible()

  await discard(page)
  await expect(conflict(page)).toHaveCount(0)
  expect(await stored(page, path)).toEqual({ notes: [], publishedVersion: 1, draftVersion: null, mode: 'draft' })
})

async function resetInEditor(page: Page) {
  await page.getByRole('button', { name: 'Mehr' }).click()
  await page.getByRole('menuitem', { name: 'Auf Standard zurücksetzen' }).click()
  await expect(page.getByRole('alertdialog')).not.toContainText('anderen Tab')
  const done = answered(page, 'POST')
  await page.getByRole('alertdialog').getByRole('button', { name: 'Zurücksetzen' }).click()
  await done
}

async function resetInList(page: Page, name: string) {
  await page.getByRole('button', { name: `Aktionen für ${name}` }).click()
  await page.getByRole('menuitem', { name: 'Auf Standard zurücksetzen' }).click()
  await expect(page.getByRole('alertdialog')).not.toContainText('anderen Tab')
  const done = answered(page, 'POST')
  await page.getByRole('alertdialog').getByRole('button', { name: 'Zurücksetzen' }).click()
  await done
}

async function draftFromOtherTab(page: Page, path: string, text: string): Promise<Page> {
  const other = await secondTab(page, path)
  await other.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await addNote(other, text)
  await saveDraft(other)
  return other
}

test('resetting in the editor is refused twice over a newer draft', async ({ page }) => {
  const path = await openSeeded(page, 'Vorbereitung')
  await draftFromOtherTab(page, path, 'Aus Tab 2')
  const newer = await stored(page, path)

  for (let click = 0; click < 2; click++) {
    await resetInEditor(page)
    expect(await stored(page, path)).toEqual(newer)
  }
  await expect(conflict(page).first()).toBeVisible()
  expect(newer.notes).toContain('Aus Tab 2')
})

test('resetting in the editor after two saves without a reload writes the standard', async ({ page }) => {
  const path = await openSeeded(page, 'Hochzeitstag')
  const standard = (await stored(page, path)).notes
  await page.getByRole('button', { name: 'Neue Version bearbeiten' }).click()
  await addNote(page, 'Eins')
  await saveDraft(page)
  await addNote(page, 'Zwei')
  await saveDraft(page)

  await resetInEditor(page)

  await expect(conflict(page)).toHaveCount(0)
  expect(await stored(page, path)).toMatchObject({ notes: standard, publishedVersion: 1, draftVersion: 2 })
})

test('resetting in the list is refused twice over a draft saved after the list loaded', async ({ page }) => {
  const path = await openSeeded(page, 'Nach dem Shooting')
  await page.goto('/workflows')
  await draftFromOtherTab(page, path, 'Aus Tab 2')
  const newer = await stored(page, path)

  for (let click = 0; click < 2; click++) {
    await resetInList(page, 'Nach dem Shooting')
    expect(await stored(page, path)).toEqual(newer)
  }
  await expect(conflict(page).first()).toBeVisible()
})

test('resetting in the list writes the standard when the list is current', async ({ page }) => {
  const path = await openSeeded(page, 'Gutscheine')
  await page.goto('/workflows')

  await resetInList(page, 'Gutscheine')

  await expect(conflict(page)).toHaveCount(0)
  expect(await stored(page, path)).toMatchObject({ publishedVersion: 1, draftVersion: 2 })
})

async function takeOver(page: Page) {
  const dialog = page.getByRole('dialog', { name: 'Was ist neu in Zahlungen?' })
  if (!(await dialog.isVisible())) await page.getByRole('button', { name: 'Änderungen ansehen' }).click()
  await expect(dialog).not.toContainText('anderen Tab')
  const done = answered(page, 'POST')
  await dialog.getByRole('button', { name: 'Übernehmen' }).click()
  await done
}

test('taking over a newer standard checks the base in editor and list, undo puts the version before live again', async ({ page }) => {
  const path = await openSeeded(page, 'Zahlungen')
  const other = await draftFromOtherTab(page, path, 'Aus Tab 2')
  const withDraft = { publishedVersion: 1, draftVersion: 2 }

  for (let click = 0; click < 2; click++) {
    await takeOver(page)
    expect(await stored(page, path)).toMatchObject(withDraft)
  }
  await expect(conflict(page).first()).toBeVisible()
  await page.keyboard.press('Escape')

  await page.goto('/workflows')
  await addNote(other, 'Noch eins')
  await saveDraft(other)
  for (let click = 0; click < 2; click++) {
    await takeOver(page)
    expect(await stored(page, path)).toMatchObject(withDraft)
  }
  await expect(conflict(page).first()).toBeVisible()
  expect((await stored(page, path)).notes).toEqual(expect.arrayContaining(['Aus Tab 2', 'Noch eins']))

  await discard(other)
  await expect(conflict(other)).toHaveCount(0)
  expect(await stored(page, path)).toMatchObject({ publishedVersion: 1, draftVersion: null })

  await page.goto('/workflows')
  await takeOver(page)
  expect(await stored(page, path)).toMatchObject({ publishedVersion: 2, draftVersion: null })
  const undone = answered(page, 'POST')
  await toastButton(page, 'Rückgängig').click()
  await undone
  expect(await stored(page, path)).toMatchObject({ publishedVersion: 3, draftVersion: null })

  await page.goto(path)
  await takeOver(page)
  expect(await stored(page, path)).toMatchObject({ publishedVersion: 4, draftVersion: null })
  const again = answered(page, 'POST')
  await toastButton(page, 'Rückgängig').click()
  await again
  expect(await stored(page, path)).toMatchObject({ publishedVersion: 5, draftVersion: null })
  await expect(conflict(page)).toHaveCount(0)
})

/** Lets a tab's save reach the server but holds its answer until released, so another save lands in between. */
async function holdSave(page: Page) {
  let release!: () => void
  const released = new Promise<void>((resolve) => (release = resolve))
  let processed!: () => void
  const reached = new Promise<void>((resolve) => (processed = resolve))
  await page.route('**/entwurf', async (route) => {
    if (route.request().method() !== 'PUT') return route.fallback()
    const response = await route.fetch({ maxRedirects: 0 })
    processed()
    await released
    await route.fulfill({ response })
  }, { times: 1 })
  return { reached, release }
}

test('a tab takes only its own save as its base when another tab of the session saves the same workflow in between', async ({ page }) => {
  const path = await newWorkflow(page, 'Gleiche Sitzung')
  await addNote(page, 'A')
  const held = await holdSave(page)
  const saved = saveAnswered(page)
  await page.getByRole('button', { name: 'Als Entwurf speichern' }).click()
  await held.reached

  const other = await secondTab(page, path)
  await addNote(other, 'B')
  const otherHeld = await holdSave(other)
  const otherSaved = saveAnswered(other)
  await other.getByRole('button', { name: 'Als Entwurf speichern' }).click()
  await otherHeld.reached
  held.release()
  await saved
  otherHeld.release()
  await otherSaved

  await addNote(page, 'A2')
  await saveDraft(page)
  expect((await stored(page, path)).notes).toEqual(['B', 'A'])
  await expect(conflict(page).first()).toBeVisible()
})

test('a save of another workflow in between leaves each tab its own base', async ({ page }) => {
  const y = await newWorkflow(page, 'Workflow Y')
  const tabX = await page.context().newPage()
  await tabX.setViewportSize({ width: 1600, height: 900 })
  await tabX.goto('/workflows')
  await tabX.getByRole('button', { name: 'Neuer Workflow' }).click()
  await tabX.getByLabel('Name').fill('Workflow X')
  await tabX.getByRole('button', { name: 'Anlegen' }).click()
  await expect(tabX.getByRole('heading', { level: 1, name: 'Workflow X' })).toBeVisible()
  const x = new URL(tabX.url()).pathname
  await addNote(tabX, 'X1')
  await addNote(page, 'Y1')

  const heldX = await holdSave(tabX)
  const savedX = saveAnswered(tabX)
  await tabX.getByRole('button', { name: 'Als Entwurf speichern' }).click()
  await heldX.reached
  const heldY = await holdSave(page)
  const savedY = saveAnswered(page)
  await page.getByRole('button', { name: 'Als Entwurf speichern' }).click()
  await heldY.reached
  heldX.release()
  await savedX
  heldY.release()
  await savedY

  await addNote(tabX, 'X2')
  await saveDraft(tabX)
  await addNote(page, 'Y2')
  await saveDraft(page)

  await expect(conflict(tabX)).toHaveCount(0)
  await expect(conflict(page)).toHaveCount(0)
  expect((await stored(page, x)).notes).toEqual(['X2', 'X1'])
  expect((await stored(page, y)).notes).toEqual(['Y2', 'Y1'])
})
