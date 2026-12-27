import { z } from 'zod'

const required = z.string().trim().min(1)

export const CUSTOMER_PLACEHOLDERS = [
  'Vorname',
  'Nachname',
  'Projekttyp',
  'Wunschtermin',
  'Shooting-Datum',
  'Betrag',
  'Fälligkeit',
  'Angebot-Link',
  'Portal-Link',
  'Galerie-Link',
  'Galerie-Bild',
  'Gutschein-Code',
  'Gutschein-Wert',
  'Gutschein läuft ab',
  'Projekt',
  'Angebot gültig bis',
  'Galerie',
  'Galerie läuft ab',
  'Kontoinhaber',
  'IBAN',
  'Fragebogen-Link',
  'Abmelde-Link',
  'Widerspruchshinweis',
  'Studio',
  'Signatur',
] as const

// Telegram messages carry no customer content (AURIC-145): no name, no text, only a link.
export const TEAM_PLACEHOLDERS = ['Fall-Link', 'Projekt', 'Projekttyp', 'Studio'] as const

export const PLACEHOLDERS = [...CUSTOMER_PLACEHOLDERS, 'Fall-Link'] as const
export type Placeholder = (typeof PLACEHOLDERS)[number]

export const CHANNELS = ['mail', 'whatsapp', 'telegram'] as const
export type Channel = (typeof CHANNELS)[number]

export const TRIGGER_EVENTS = [
  'inquiry_received',
  'quote_sent',
  'quote_accepted',
  'case_booked',
  'installment_created',
  'payment_received',
  'questionnaire_submitted',
  'shoot_scheduled',
  'shoot_status_changed',
  'shoot_completed',
  'gallery_published',
  'album_ordered',
  'message_received',
  'task_completed',
  'campaign_created',
  'voucher_issued',
] as const

export const WAIT_EVENTS = [
  'customer_replied',
  'studio_replied',
  'task_completed',
  'quote_accepted',
  'payment_received',
  'questionnaire_submitted',
  'shoot_status_changed',
] as const

export const ANCHORS = [
  'inquiry_captured',
  'quote_valid_until',
  'installment_due',
  'questionnaire_due',
  'shoot_date',
  'delivered',
  'gallery_expiry',
  'recurring_date',
  'campaign_date',
  'voucher_expiry',
] as const

export const YEARLY_ANCHORS = ['wedding_date', 'birth_date', 'shoot_date'] as const

export const SIMPLE_CONDITIONS = [
  'customer_replied',
  'appointment_exists',
  'appointment_past',
  'quote_accepted',
  'payment_open',
  'questionnaire_open',
  'gallery_published',
  'wish_date_known',
  'calendar_free',
  'calendar_conflict',
  'short_notice',
  'care_mail_allowed',
  'sales_opt_in',
  'review_marked',
  'first_occurrence',
  'voucher_open',
] as const

export const conditionSchema = z.discriminatedUnion('condition', [
  z.strictObject({ condition: z.enum(SIMPLE_CONDITIONS), is: z.boolean() }),
  z.strictObject({ condition: z.literal('project_type'), values: z.array(required).min(1) }),
  z.strictObject({ condition: z.literal('contact_within_days'), days: z.int().min(1).max(365), is: z.boolean() }),
])
export type Condition = z.infer<typeof conditionSchema>

export const WAIT_UNITS = ['hours', 'days', 'weeks', 'months'] as const
export type WaitUnit = (typeof WAIT_UNITS)[number]

export const MAX_WAIT: Record<WaitUnit, number> = { hours: 24 * 365, days: 365, weeks: 52, months: 12 }

const span = z.strictObject({ amount: z.int().min(1), unit: z.enum(WAIT_UNITS) })
const clockTime = z.string().regex(/^([01]\d|2[0-3]):[0-5]\d$/)

export const triggerParamsSchema = z.discriminatedUnion('kind', [
  z.strictObject({ kind: z.literal('event'), event: z.enum(TRIGGER_EVENTS), filters: z.array(conditionSchema) }),
  z.strictObject({ kind: z.literal('yearly'), anchor: z.enum(YEARLY_ANCHORS), filters: z.array(conditionSchema) }),
  z.strictObject({ kind: z.literal('schedule'), every: z.enum(['quarter', 'year']) }),
])

export const waitParamsSchema = z.discriminatedUnion('kind', [
  z.strictObject({ kind: z.literal('duration'), ...span.shape, time: clockTime.optional() }),
  z.strictObject({
    kind: z.literal('relative_date'),
    amount: z.int().min(0),
    unit: z.enum(['days', 'weeks', 'months']),
    direction: z.enum(['before', 'after']),
    anchor: z.enum(ANCHORS),
    time: clockTime.optional(),
  }),
  z.strictObject({ kind: z.literal('event'), event: z.enum(WAIT_EVENTS), timeout: span.optional() }),
])

export const branchParamsSchema = z.strictObject({
  match: z.enum(['all', 'any']),
  rules: z.array(conditionSchema).min(1),
})

interface ActionDefinition<S extends z.ZodObject> {
  params: S
  placeholders: readonly Placeholder[]
  textFields: readonly (keyof z.infer<S> & string)[]
  channel?: (params: z.infer<S>) => Channel
  missing?: (params: z.infer<S>) => string[]
}

const off = z.boolean().optional()

const action = <S extends z.ZodObject>(definition: ActionDefinition<S>) => definition

export const ACTIONS = {
  message: action({
    params: z.strictObject({
      kind: z.literal('message'),
      off,
      channel: z.enum(['mail', 'whatsapp']),
      subject: z.string().optional(),
      body: required,
      stop_on_reply: z.boolean(),
      ai: z.boolean().optional(),
      // AURIC-149: a selling message never goes out without the contact's opt-in.
      sales: z.boolean().optional(),
    }),
    placeholders: CUSTOMER_PLACEHOLDERS,
    textFields: ['subject', 'body'],
    channel: (params) => params.channel,
    missing: (params) => (params.channel === 'mail' && !params.subject?.trim() ? ['subject'] : []),
  }),
  manual_send: action({
    params: z.strictObject({
      kind: z.literal('manual_send'),
      off,
      channel: z.enum(['whatsapp', 'sms', 'instagram']),
      body: required,
    }),
    placeholders: CUSTOMER_PLACEHOLDERS,
    textFields: ['body'],
  }),
  task: action({
    params: z.strictObject({
      kind: z.literal('task'),
      off,
      title: required,
      due_in_days: z.int().min(0).max(365),
      assignee: z.string().optional(),
      // AURIC-147: blocked until the task this run made before it is done.
      waits_on_previous: z.boolean().optional(),
    }),
    placeholders: PLACEHOLDERS,
    textFields: ['title'],
  }),
  note: action({
    params: z.strictObject({ kind: z.literal('note'), off, text: required }),
    placeholders: PLACEHOLDERS,
    textFields: ['text'],
  }),
  set_status: action({
    params: z.strictObject({ kind: z.literal('set_status'), off, stage: required }),
    placeholders: [],
    textFields: [],
  }),
  notify_team: action({
    params: z.strictObject({ kind: z.literal('notify_team'), off, text: required }),
    placeholders: TEAM_PLACEHOLDERS,
    textFields: ['text'],
    channel: () => 'telegram',
  }),
  release_questionnaire: action({
    params: z.strictObject({ kind: z.literal('release_questionnaire'), off }),
    placeholders: [],
    textFields: [],
  }),
}

export type ActionKind = keyof typeof ACTIONS
export type ActionParams = { [K in ActionKind]: z.infer<(typeof ACTIONS)[K]['params']> }[ActionKind]

const actionSchemas = Object.values(ACTIONS).map((a) => a.params) as unknown as [
  (typeof ACTIONS)[ActionKind]['params'],
  ...(typeof ACTIONS)[ActionKind]['params'][],
]

export const actionParamsSchema = z.discriminatedUnion('kind', actionSchemas)

export type StepOutcome = 'sent' | 'draft' | 'skipped' | 'stopped' | 'failed'

export interface RunStep {
  studioId: string
  caseId: string | null
  runId: string
  nodeId: string
  effectKey: string
}

export type ActionHandler<K extends ActionKind> = (
  params: Extract<ActionParams, { kind: K }>,
  step: RunStep,
) => Promise<{ outcome: StepOutcome; reason?: string }>
