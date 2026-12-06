import { readdirSync, readFileSync } from 'node:fs'
import { join, relative } from 'node:path'
import { expect, it } from 'vitest'

const root = join(__dirname, '../../../..')
const roots = ['apps/studio/resources/js', 'apps/studio/resources/css', 'apps/studio/resources/views', 'apps/studio/resources/mail', 'apps/gallery/src']
const skip = (path: string) => /node_modules|\.test\.ts$|\.d\.ts$|\/locales\/|\/fonts\.css$|\.stories\.|__stories__|views\/vendor\/mail\//.test(path)

const walk = (dir: string): string[] =>
  readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const path = join(dir, entry.name)
    if (entry.isDirectory()) return walk(path)
    return /\.(vue|ts|css|php|astro|html)$/.test(entry.name) && !skip(path) ? [path] : []
  })

const SPACE = new Set([0, 4, 8, 16, 24, 32, 48])
const FONT = new Set([12, 16, 24, 32, 48])
const spaceOk = (px: number, padding: boolean) => SPACE.has(px) || (padding && px === 12)
const CSS_PROP = String.raw`(?<![\w-])(padding|margin|gap|row-gap|column-gap)(?:-(?:top|right|bottom|left|inline|block)(?:-(?:start|end))?)?`

// One scale: spacing 4/8/16/24/32/48 (12 only as padding), font sizes 12/16/24/32/48,
// line heights multiples of 4, weights 400/600, tracking 0 or -0.02em.
// A line may opt out with `scale-ok: <reason>` on it or the line above.
const check = (text: string): string[] => {
  const out: string[] = []
  for (const [all, prop, value] of text.matchAll(/(?<![A-Za-z0-9_])-?(p[xytblrse]?|m[xytblrse]?|gap(?:-[xy])?|space-[xy])-(\d+(?:\.\d+)?|\[[^\]\s]+\])/g)) {
    const padding = prop!.startsWith('p')
    if (value!.startsWith('[')) {
      const inner = value!.slice(1, -1)
      if (/^var\(--[\w-]+\)$|env\(|^\d+v[hw]$|^inherit$/.test(inner)) continue
      const px = /^(-?\d+(?:\.\d+)?)px$/.exec(inner)
      if (!px || !spaceOk(Math.abs(Number(px[1])), padding)) out.push(all)
    } else if (!spaceOk(Number(value) * 4, padding)) out.push(all)
  }
  for (const m of text.matchAll(/(?<![\w-])text-(?:\[\s*(?:clamp|min|max|calc)?\(?[\d.]+(?:px|rem|em)[^\]]*\]|(?:xs|sm|base|lg|xl|[2-9]xl|ui)(?![\w-]))/g)) out.push(m[0])
  for (const m of text.matchAll(/(?<![\w-])(?:leading-(?:\[|\d|none|tight|snug|normal|relaxed|loose)|tracking-|font-(?:thin|extralight|light|medium|bold|extrabold|black)(?![\w-]))[^\s"'`>]*/g)) out.push(m[0])

  const decl = (name: string) => [...text.matchAll(new RegExp(`${name}\\s*:\\s*([^;}"'\`]+)`, 'g'))]
  for (const m of text.matchAll(new RegExp(`${CSS_PROP}\\s*:\\s*([^;}"'\`]+)`, 'g'))) {
    const padding = m[1] === 'padding'
    for (const n of m[2]!.matchAll(/(-?\d*\.?\d+)(px|rem|em)\b/g)) {
      const px = Math.abs(Number(n[1])) * (n[2] === 'px' ? 1 : 16)
      if (n[2] === 'em' || !spaceOk(px, padding)) out.push(m[0].trim())
    }
  }
  for (const m of decl('(?<![\\w-])font-size')) {
    const px = /^(\d*\.?\d+)px\b/.exec(m[1]!.trim())
    if (px ? !FONT.has(Number(px[1])) : !/^(var\(|inherit|100%|initial)/.test(m[1]!.trim())) out.push(m[0].trim())
  }
  for (const m of decl('(?<![\\w-])line-height')) {
    const v = m[1]!.trim()
    const px = /^(\d*\.?\d+)px$/.exec(v)
    if (px ? Number(px[1]) % 4 !== 0 : !/^(var\(|inherit|100%|0\b)/.test(v)) out.push(m[0].trim())
  }
  for (const m of decl('(?<![\\w-])letter-spacing')) {
    if (!/^(0|normal|inherit|var\(|-0?\.02em)\s*(!important)?$/.test(m[1]!.trim())) out.push(m[0].trim())
  }
  for (const m of decl('(?<![\\w-])font-weight')) {
    if (!/^(400|600|normal|inherit|var\()/.test(m[1]!.trim())) out.push(m[0].trim())
  }
  for (const m of text.matchAll(/(?<![\w-])font\s*:\s*(?:italic\s+)?(\w+)\s+([^\s/;]+)\/([^\s;]+)/g)) {
    const [, weight, size, lh] = m
    const sizePx = /^(\d*\.?\d+)px$/.exec(size!)
    const lhPx = /^(\d*\.?\d+)px$/.exec(lh!)
    if (!/^(400|600|normal)$/.test(weight!) || (sizePx ? !FONT.has(Number(sizePx[1])) : !size!.startsWith('var(')) || (lhPx ? Number(lhPx[1]) % 4 !== 0 : !lh!.startsWith('var('))) out.push(m[0])
  }
  for (const m of text.matchAll(/(?<![\w-])font\s*:[^;]*clamp\(/g)) out.push(m[0])
  for (const m of text.matchAll(/(?<![\w-])(fontSize|lineHeight|padding[A-Z]\w*|margin[A-Z]\w*)\s*:\s*['"`]?-?\d*\.?\d+(?:px|rem)/g)) out.push(m[0])
  return out
}

const blank = (c: string) => c.replace(/[^\n]/g, ' ')

it('keeps spacing, type and line height on the scale', () => {
  const found = roots.flatMap((dir) => walk(join(root, dir))).flatMap((path) => {
    const source = readFileSync(path, 'utf8')
    const original = source.split('\n')
    const lines = source.replace(/\/\*[\s\S]*?\*\//g, blank).split('\n')
    return lines.flatMap((text, i) =>
      /scale-ok:/.test(original[i]!) || /scale-ok:/.test(original[i - 1] ?? '') ? [] : check(text).map((hit) => `${relative(root, path)}:${i + 1}: ${hit}`),
    )
  })
  expect(found, `${found.length} off the scale\n${found.slice(0, 200).join('\n')}`).toEqual([])
})
