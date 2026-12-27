import { describe, expect, it } from 'vitest'
import de from '@/locales/de.json'
import { fieldsOf } from './fields'
import { ACTIONS, type ActionKind } from './registry'

const names = (kind: ActionKind, params: Record<string, unknown> = {}) => fieldsOf(kind, params).map((f) => f.name)

describe('fieldsOf', () => {
  it('reads the form off the schema', () => {
    expect(fieldsOf('task', {})).toEqual([
      { name: 'title', type: 'text', picker: true, optional: false },
      { name: 'due_in_days', type: 'number', picker: false, optional: false, min: 0, max: 365 },
      { name: 'waits_on_previous', type: 'switch', picker: false, optional: true },
    ])
    expect(fieldsOf('manual_send', {})[0]).toMatchObject({ name: 'channel', type: 'select', options: ['whatsapp', 'sms', 'instagram'] })
    expect(names('release_questionnaire')).toEqual([])
  })

  it('shows the subject for mail only and leaves the channel to its toggle', () => {
    expect(names('message', { channel: 'mail' })).toEqual(['subject', 'body', 'stop_on_reply', 'ai', 'sales'])
    expect(names('message', { channel: 'whatsapp' })).toEqual(['body', 'stop_on_reply', 'ai', 'sales'])
    expect(fieldsOf('message', { channel: 'mail' }).at(-1)).toMatchObject({ type: 'switch' })
  })

  it('leaves the step switch to its own control', () => {
    expect(names('task')).not.toContain('off')
  })

  it('has a German label for every field it offers', () => {
    const fields = de.workflowEditor.fields as Record<string, Record<string, string>>
    const missing = (Object.keys(ACTIONS) as ActionKind[]).flatMap((kind) =>
      ['mail', 'whatsapp'].flatMap((channel) => fieldsOf(kind, { channel }).filter((f) => !fields[kind]?.[f.name]).map((f) => `${kind}.${f.name}`)),
    )
    expect(missing).toEqual([])
  })
})
