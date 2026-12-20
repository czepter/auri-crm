import { readdirSync, readFileSync } from 'node:fs'
import { expect, it } from 'vitest'
import { ACTIONS, type ActionKind } from './registry'
import { validate } from './validate'

// The seed graphs every studio starts from: resources/workflows, read by App\Automation\Support\WorkflowTemplates.
const dir = new URL('../../../workflows/', import.meta.url)
const studio = { channels: ['mail'] as const, projectTypes: ['wedding', 'portrait', 'other'] }

interface Template {
  key: string
  name: string
  version: number
  graph: { nodes: { id: string; type: string; params: Record<string, unknown> }[] }
  formal: Record<string, Record<string, string>>
}

const templates: Template[] = readdirSync(dir)
  .filter((file) => file.endsWith('.json'))
  .map((file) => JSON.parse(readFileSync(new URL(file, dir), 'utf8')))

it('ships one seed per key', () => {
  expect(templates.length).toBe(17)
  expect(new Set(templates.map((t) => t.key)).size).toBe(templates.length)
})

it.each(templates.map((t) => [t.key, t]))('%s validates in both registers', (_, template) => {
  expect(validate(template.graph, studio)).toEqual([])

  const formal = structuredClone(template.graph)
  for (const [nodeId, fields] of Object.entries(template.formal)) {
    const node = formal.nodes.find((n) => n.id === nodeId)
    expect(node?.type, nodeId).toBe('action')
    const textFields: readonly string[] = ACTIONS[node!.params.kind as ActionKind].textFields
    for (const [field, text] of Object.entries(fields)) {
      expect(textFields, `${nodeId}.${field}`).toContain(field)
      node!.params[field] = text
    }
  }
  expect(validate(formal, studio)).toEqual([])
})

it('addresses customers formally wherever a template writes to them', () => {
  for (const template of templates) {
    for (const node of template.graph.nodes) {
      if (node.params.kind === 'message') expect(template.formal[node.id]?.body, `${template.key}: ${node.id}`).toBeDefined()
    }
  }
})
