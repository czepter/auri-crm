import { readdirSync, readFileSync } from 'node:fs'
import { expect, it } from 'vitest'
import { validate } from './validate'

// Graphs in the shape they were once published in. A registry change that rejects one breaks running workflows.
const dir = new URL('../../../../tests/Fixtures/workflow-graphs/', import.meta.url)
const studio = { channels: ['mail', 'telegram'] as const, projectTypes: ['Hochzeit', 'Paar', 'Familie'] }

it('still accepts every graph shape ever published', () => {
  const files = readdirSync(dir).filter((file) => file.endsWith('.json'))
  expect(files.length).toBeGreaterThan(0)
  for (const file of files) {
    const graphs: Record<string, unknown> = JSON.parse(readFileSync(new URL(file, dir), 'utf8'))
    for (const [name, graph] of Object.entries(graphs)) {
      expect(validate(graph, studio), `${file}: ${name}`).toEqual([])
    }
  }
})
