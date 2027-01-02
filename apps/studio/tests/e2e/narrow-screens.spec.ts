import { expect, test } from '@playwright/test'
import { arrive } from './helpers'

for (const width of [375, 320]) {
  test(`does not scroll sideways at ${width} px`, async ({ page }) => {
    await arrive(page)
    await page.setViewportSize({ width, height: 720 })

    const overflowing: Record<string, string[]> = {}
    for (const path of ['/einstellungen/protokoll', '/vorlagen', '/angebote']) {
      await page.goto(path)
      await page.waitForLoadState('networkidle')
      const found = await page.evaluate(() => {
        const limit = document.documentElement.clientWidth
        const wide = document.documentElement.scrollWidth > limit
        return !wide ? [] : [...document.querySelectorAll<HTMLElement>('body *')]
          .filter((el) => !el.closest('.overflow-x-auto, .toaster'))
          .filter((el) => el.getBoundingClientRect().right > limit + 0.5 && el.parentElement!.getBoundingClientRect().right <= limit + 0.5)
          .slice(0, 5)
          .map((el) => `${el.tagName}.${el.className} right=${Math.round(el.getBoundingClientRect().right)}`)
      })
      if (found.length) overflowing[path] = found
    }

    expect(overflowing).toEqual({})
  })
}
