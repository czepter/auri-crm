import { expect, it } from 'vitest'
import { endsNextDay, firstStepWithError, stepOf } from './inquiryCapture'

it('sends a server error to the step its field stands on', () => {
  expect(stepOf('people.1.email')).toBe(1)
  expect(stepOf('fields.guests')).toBe(2)
  expect(stepOf('captured_at')).toBe(3)
  expect(firstStepWithError({ captured_at: 'x', end_time: 'x' })).toBe(2)
  expect(firstStepWithError({})).toBeNull()
})

it('ends on the following day when the end is not after the start, as ShootCalendar counts it', () => {
  expect(endsNextDay('22:00', '02:00')).toBe(true)
  expect(endsNextDay('14:00', '14:00')).toBe(true)
  expect(endsNextDay('14:00', '18:00')).toBe(false)
  expect(endsNextDay('', '02:00')).toBe(false)
})
