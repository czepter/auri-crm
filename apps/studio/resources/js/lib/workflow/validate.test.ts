import { describe, expect, it } from 'vitest'
import { workflowGraphJsonSchema } from './graph'
import { ACTIONS } from './registry'
import { TEMPLATES } from './templates.fixture'
import { ERROR_CODES, hasEmptyNumber, validate, type ErrorCode, type StudioContext } from './validate'

const studio: StudioContext = { channels: ['mail', 'telegram'], projectTypes: ['Hochzeit', 'Paar', 'Familie'] }

type Raw = { schema_version: number; nodes: any[] }

function base(): Raw {
  return {
    schema_version: 1,
    nodes: [
      { id: 't', type: 'trigger', params: { kind: 'event', event: 'inquiry_received', filters: [{ condition: 'project_type', values: ['Hochzeit'] }] }, next: 'm' },
      { id: 'm', type: 'action', params: { kind: 'message', channel: 'mail', subject: 'Termin {Wunschtermin}', body: 'Hallo {Vorname}', stop_on_reply: true }, next: 'w' },
      { id: 'w', type: 'wait', params: { kind: 'event', event: 'customer_replied', timeout: { amount: 4, unit: 'days' } }, on_event: 'e1', on_timeout: 'b' },
      { id: 'e1', type: 'end', params: {} },
      { id: 'b', type: 'branch', params: { match: 'all', rules: [{ condition: 'appointment_past', is: false }] }, then: 'n', else: 'e2' },
      { id: 'n', type: 'action', params: { kind: 'notify_team', text: 'Offen: {Fall-Link}' }, next: 'e3' },
      { id: 'e2', type: 'end', params: {} },
      { id: 'e3', type: 'end', params: {} },
    ],
  }
}

const node = (g: Raw, id: string) => g.nodes.find((n) => n.id === id)

const cases: [ErrorCode, (g: Raw) => void, StudioContext?][] = [
  ['invalid_shape', (g) => (g.schema_version = 2)],
  ['field_required', (g) => (node(g, 'm').params.subject = ' ')],
  ['action_unknown', (g) => (node(g, 'm').params.kind = 'fax')],
  ['condition_unknown', (g) => (node(g, 'b').params.rules[0].condition = 'moon_phase')],
  ['duplicate_id', (g) => g.nodes.push({ id: 'e3', type: 'end', params: {} })],
  ['trigger_missing', (g) => g.nodes.shift()],
  ['trigger_multiple', (g) => g.nodes.push({ ...node(g, 't'), id: 't2' })],
  ['edge_target_unknown', (g) => (node(g, 'n').next = 'nirgends')],
  ['edge_unexpected', (g) => (node(g, 'w').next = 'e3')],
  ['cycle', (g) => (node(g, 'n').next = 'm')],
  ['unreachable', (g) => g.nodes.push({ id: 'lose', type: 'end', params: {} })],
  ['path_not_ending', (g) => delete node(g, 'n').next],
  ['placeholder_unknown', (g) => (node(g, 'm').params.body = 'Hallo {Lieblingsfarbe}')],
  ['placeholder_not_allowed', (g) => (node(g, 'n').params.text = 'Neu: {Vorname}')],
  ['condition_value_unknown', (g) => (node(g, 't').params.filters[0].values = ['Tiere'])],
  ['wait_limit_missing', (g) => delete node(g, 'w').params.timeout],
  ['wait_too_long', (g) => (node(g, 'w').params.timeout = { amount: 13, unit: 'months' })],
  ['channel_unavailable', () => {}, { ...studio, channels: ['mail'] }],
]

describe('validate', () => {
  it('accepts a valid graph', () => {
    expect(validate(base(), studio)).toEqual([])
  })

  it('accepts a switched-off action and only a boolean', () => {
    const g = base()
    node(g, 'm').params.off = true
    expect(validate(g, studio)).toEqual([])
    node(g, 'm').params.off = 'ja'
    expect(validate(g, studio).map((e) => e.code)).toEqual(['invalid_shape'])
  })

  it('lets branches merge', () => {
    const graph = base()
    node(graph, 'b').else = 'n'
    graph.nodes = graph.nodes.filter((n) => n.id !== 'e2')
    expect(validate(graph, studio)).toEqual([])
  })

  it('has a case for every error code', () => {
    expect(cases.map(([code]) => code).sort()).toEqual([...ERROR_CODES].sort())
  })

  it.each(cases)('reports %s', (code, mutate, context = studio) => {
    const graph = base()
    mutate(graph)
    expect(validate(graph, context).map((e) => e.code)).toContain(code)
  })

  it('names the node and field of a missing required field', () => {
    const graph = base()
    node(graph, 'n').params.text = ''
    expect(validate(graph, studio)).toEqual([
      { nodeId: 'n', code: 'field_required', field: 'params.text', message: 'Pflichtfeld „text“ fehlt.' },
    ])
  })

  it('accepts templates 1 to 14', () => {
    expect(Object.keys(TEMPLATES)).toHaveLength(14)
    for (const [name, graph] of Object.entries(TEMPLATES)) {
      expect(validate(graph, studio), name).toEqual([])
    }
  })
})

it('exports the JSON Schema for MCP and editor', async () => {
  await expect(JSON.stringify(workflowGraphJsonSchema(), null, 2) + '\n').toMatchFileSnapshot(
    '../../../../../../packages/contracts/workflow-graph.schema.json',
  )
})

it('exports schema and placeholders for the api surface', async () => {
  const contract = {
    graph: workflowGraphJsonSchema(),
    placeholders: Object.fromEntries(Object.entries(ACTIONS).map(([kind, action]) => [kind, action.placeholders])),
  }
  await expect(JSON.stringify(contract, null, 2) + '\n').toMatchFileSnapshot('../../../workflow/contract.json')
})

it('reports schema errors in German, on the node they belong to', () => {
  const graph = {
    schema_version: 1,
    nodes: [
      { id: 'start', type: 'trigger', params: { kind: 'event', event: 'inquiry_received', filters: [] }, next: 'ende' },
      { id: 'ende', type: 'end', params: [] },
    ],
  }

  expect(validate(graph, { channels: ['mail'], projectTypes: [] })).toEqual([
    { nodeId: 'ende', code: 'invalid_shape', field: 'params', message: 'Ungültige Angabe in „params“.' },
  ])
})

it('asks for a number when a wait amount is invalid', () => {
  const graph = {
    schema_version: 1,
    nodes: [
      { id: 'start', type: 'trigger', params: { kind: 'event', event: 'inquiry_received', filters: [] }, next: 'warten' },
      { id: 'warten', type: 'wait', params: { kind: 'duration', amount: 0, unit: 'days' }, next: 'ende' },
      { id: 'ende', type: 'end', params: {} },
    ],
  }

  expect(validate(graph, { channels: ['mail'], projectTypes: [] }).map((e) => e.message)).toEqual(['Bitte eine Anzahl eingeben.'])

  delete (graph.nodes[1].params as { amount?: number }).amount
  expect(validate(graph, { channels: ['mail'], projectTypes: [] }).map((e) => e.message)).toEqual(['Bitte eine Anzahl eingeben.'])
})

it('keeps an emptied wait amount empty, reports it and blocks saving', () => {
  const graph = {
    schema_version: 1,
    nodes: [
      { id: 'start', type: 'trigger', params: { kind: 'event', event: 'inquiry_received', filters: [] }, next: 'warten' },
      { id: 'warten', type: 'wait', params: { kind: 'duration', amount: null, unit: 'days' }, next: 'ende' },
      { id: 'ende', type: 'end', params: {} },
    ],
  }
  const errors = validate(graph, { channels: ['mail'], projectTypes: [] })

  expect(errors.map((e) => e.message)).toEqual(['Bitte eine Anzahl eingeben.'])
  expect(hasEmptyNumber(graph, errors)).toBe(true)

  graph.nodes[1].params.amount = 2 as never
  expect(hasEmptyNumber(graph, validate(graph, { channels: ['mail'], projectTypes: [] }))).toBe(false)
})
