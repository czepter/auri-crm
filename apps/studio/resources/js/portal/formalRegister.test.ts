import { expect, it } from 'vitest'
import de from '@/locales/de.json'

type Messages = { [key: string]: string | Messages }

function flatten(node: Messages, base: Messages = {}, path = ''): [string, string][] {
  return Object.entries(node).flatMap(([key, value]) => {
    const override = base[key]
    if (typeof value !== 'string') return flatten(value, (override ?? {}) as Messages, `${path}${key}.`)

    return [[`${path}${key}`, typeof override === 'string' ? override : value] as [string, string]]
  })
}

const informal = /(?<![\p{L}])([Dd]u|[Dd]ich|[Dd]ir|[Dd]ein\p{L}*|ihr|[Ee]uch|[Ee]uer|[Ee]ure\p{L}*|[Bb]itte (gib|bestätige|wähle|prüfe|lade))(?![\p{L}])/u

it('says nothing informal to the clients of a studio that writes "Sie"', () => {
  // Keys ending in .du and .ihr are picked by address and never reach a formal studio.
  const shown = flatten(de.portal as unknown as Messages, de.portalFormal as unknown as Messages)
    .filter(([key]) => !/\.(du|ihr)$/.test(key))

  expect(shown.filter(([, text]) => informal.test(text))).toEqual([])
})

it('has a formal sentence wherever the address picks the key', () => {
  const keys = flatten(de.portal as unknown as Messages).map(([key]) => key)

  expect(keys.filter((key) => key.endsWith('.du')).filter((key) => !keys.includes(key.replace(/du$/, 'sie')))).toEqual([])
})
