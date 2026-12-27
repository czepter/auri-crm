import type { z } from 'zod'
import { ACTIONS, type ActionKind } from './registry'

export interface FieldSpec {
  name: string
  type: 'text' | 'textarea' | 'number' | 'switch' | 'select'
  picker: boolean
  optional: boolean
  options?: readonly string[]
  min?: number
  max?: number
}

// The channel toggle is its own control; an assignee has no list to pick from yet.
const SKIPPED = new Set(['message.channel', 'task.assignee'])
const ONE_LINE = new Set(['subject', 'title'])
const BOUND = 1e9

/** The form of an action, read off its zod shape so a new action needs no new component. */
export function fieldsOf(kind: ActionKind, params: Record<string, unknown>): FieldSpec[] {
  const definition = ACTIONS[kind]
  const shape = (definition.params as z.ZodObject).shape as Record<string, z.ZodType>

  return Object.entries(shape).flatMap(([name, schema]): FieldSpec[] => {
    if (name === 'kind' || name === 'off' || SKIPPED.has(`${kind}.${name}`) || (name === 'subject' && params.channel !== 'mail')) return []

    const optional = schema._zod.def.type === 'optional'
    const inner = (optional ? (schema._zod.def as unknown as { innerType: z.ZodType }).innerType : schema) as z.ZodType
    const picker = (definition.textFields as readonly string[]).includes(name)
    const base = { name, picker, optional }

    switch (inner._zod.def.type) {
      case 'string':
        return [{ ...base, type: ONE_LINE.has(name) ? 'text' : 'textarea' }]
      case 'boolean':
        return [{ ...base, type: 'switch' }]
      case 'number': {
        const { minValue, maxValue } = inner as z.ZodNumber
        return [{ ...base, type: 'number', min: Math.abs(minValue ?? Infinity) < BOUND ? minValue! : undefined, max: Math.abs(maxValue ?? Infinity) < BOUND ? maxValue! : undefined }]
      }
      case 'enum':
        return [{ ...base, type: 'select', options: (inner as z.ZodEnum).options as readonly string[] }]
      default:
        return []
    }
  })
}
