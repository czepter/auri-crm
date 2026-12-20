// @vitest-environment happy-dom
import { computed, createApp, h } from 'vue'
import { expect, it, vi } from 'vitest'
import type { WorkflowGraph } from '@/lib/workflow/graph'
import WorkflowTree from './WorkflowTree.vue'
import { editorKey, type EditorContext } from './context'

vi.mock('./WorkflowCard.vue', () => ({ default: { props: ['node'], setup: (props: { node: { id: string } }) => () => h('article', { 'data-node-id': props.node.id }) } }))
vi.mock('./EdgeConnector.vue', () => ({ default: { render: () => h('i') } }))

const note = (id: string, next: string) => ({ id, type: 'action', params: { kind: 'note', text: id }, next })
const graph = {
  schema_version: 1,
  nodes: [
    { id: 'start', type: 'trigger', params: { kind: 'event', event: 'inquiry_received', filters: [] }, next: 'b' },
    { id: 'b', type: 'branch', params: { match: 'all', rules: [] }, then: 'x', else: 'join' },
    note('x', 'c'),
    { id: 'c', type: 'branch', params: { match: 'all', rules: [] }, then: 'y', else: 'z' },
    note('y', 'join'),
    note('z', 'join'),
    note('join', 'ende'),
    { id: 'ende', type: 'end', params: {} },
  ],
} as WorkflowGraph

it.each([true, false])('renders a step several branches lead to once (editable: %s)', (editable) => {
  const root = document.createElement('div')
  const app = createApp({ render: () => h('ol', [h(WorkflowTree, { nodeId: 'start' })]) })
  app.config.globalProperties.$t = (key: string) => key
  app.provide(editorKey, { graph: computed(() => graph), editable: computed(() => editable), openEdgeError: () => undefined } as unknown as EditorContext)
  app.mount(root)

  const ids = [...root.querySelectorAll('[data-node-id]')].map((card) => card.getAttribute('data-node-id'))
  expect(ids).toEqual(['start', 'b', 'x', 'c', 'y', 'z', 'join', 'ende'])
  expect(root.textContent).not.toContain('workflowEditor.openEdge')
})
