import { z } from 'zod'
import { actionParamsSchema, branchParamsSchema, triggerParamsSchema, waitParamsSchema } from './registry'

const nodeId = z.string().min(1)
const label = z.string().optional()

export const nodeSchema = z.discriminatedUnion('type', [
  z.strictObject({ id: nodeId, type: z.literal('trigger'), label, params: triggerParamsSchema, next: nodeId.optional() }),
  z.strictObject({ id: nodeId, type: z.literal('action'), label, params: actionParamsSchema, next: nodeId.optional() }),
  z.strictObject({
    id: nodeId,
    type: z.literal('wait'),
    label,
    params: waitParamsSchema,
    next: nodeId.optional(),
    on_event: nodeId.optional(),
    on_timeout: nodeId.optional(),
  }),
  z.strictObject({
    id: nodeId,
    type: z.literal('branch'),
    label,
    params: branchParamsSchema,
    then: nodeId.optional(),
    else: nodeId.optional(),
  }),
  // AURIC-199: the requested date against the studio's calendar, one exit per answer.
  z.strictObject({
    id: nodeId,
    type: z.literal('calendar'),
    label,
    params: z.strictObject({ short_notice_days: z.int().min(1).max(365).optional() }),
    free: nodeId.optional(),
    booked: nodeId.optional(),
    short_notice: nodeId.optional(),
  }),
  z.strictObject({ id: nodeId, type: z.literal('end'), label, params: z.strictObject({}) }),
])

export const workflowGraphSchema = z.strictObject({
  schema_version: z.literal(1),
  nodes: z.array(nodeSchema).min(1),
})

export type WorkflowNode = z.infer<typeof nodeSchema>
export type WorkflowGraph = z.infer<typeof workflowGraphSchema>
export type EdgeName = 'next' | 'then' | 'else' | 'on_event' | 'on_timeout' | 'free' | 'booked' | 'short_notice'

export function expectedEdges(node: WorkflowNode): EdgeName[] {
  switch (node.type) {
    case 'end':
      return []
    case 'branch':
      return ['then', 'else']
    case 'calendar':
      return ['free', 'booked', 'short_notice']
    case 'wait':
      return node.params.kind === 'event' ? ['on_event', 'on_timeout'] : ['next']
    default:
      return ['next']
  }
}

export function workflowGraphJsonSchema() {
  return z.toJSONSchema(workflowGraphSchema)
}
