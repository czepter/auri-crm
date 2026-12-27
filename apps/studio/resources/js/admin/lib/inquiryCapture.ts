export type Step = 1 | 2 | 3

const DATE_FIELDS = ['project_name', 'type', 'type_other', 'date', 'call_time', 'end_time', 'venue_name', 'venue_city', 'fields']
const INQUIRY_FIELDS = ['inquiry_text', 'source', 'source_other', 'captured_via', 'captured_via_other', 'captured_at']

/** The step a server error key belongs to; `people.0.name` and `fields.guests` by their root. */
export function stepOf(field: string): Step {
  const root = field.split('.')[0]

  if (INQUIRY_FIELDS.includes(root)) return 3
  if (DATE_FIELDS.includes(root)) return 2

  return 1
}

export function firstStepWithError(errors: Record<string, string>): Step | null {
  const steps = Object.keys(errors).map(stepOf)

  return steps.length ? (Math.min(...steps) as Step) : null
}

// ShootCalendar moves an end at or before the start to the following day.
export function endsNextDay(start: string, end: string): boolean {
  return start !== '' && end !== '' && end <= start
}

