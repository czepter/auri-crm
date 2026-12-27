import { describe, expect, it } from 'vitest'
import { dayMonth, dayWithWeekday, daysUntil, isoDate, longDate, monthDate, monthLabel, relativeDate, shiftDate, shortDate, studioTime, weekFrom, dayHeading } from './dates'

describe('shiftDate', () => {
  it('adds weeks as days', () => {
    expect(shiftDate(new Date(2026, 7, 16), { weeks: 2 })).toBe('2026-08-30')
  })

  it('adds months on the calendar, not in 30-day steps', () => {
    expect(shiftDate(new Date(2026, 7, 16), { months: 3 })).toBe('2026-11-16')
  })

  it('keeps the local day just before midnight, where toISOString() would roll back', () => {
    expect(shiftDate(new Date(2026, 7, 16, 23, 30), { weeks: 1 })).toBe('2026-08-23')
  })

  it('leaves the date alone without a span', () => {
    expect(shiftDate(new Date(2026, 7, 16), {})).toBe(isoDate(new Date(2026, 7, 16)))
  })
})

describe('daysUntil', () => {
  it('counts whole days from today', () => {
    expect(daysUntil('2026-08-30', new Date(2026, 7, 16, 23, 30))).toBe(14)
  })

  it('goes negative for a date that has passed', () => {
    expect(daysUntil('2026-08-10', new Date(2026, 7, 16))).toBe(-6)
  })

  it('is NaN while the field is empty or half typed', () => {
    expect(daysUntil('')).toBeNaN()
    expect(daysUntil('2026-08-')).toBeNaN()
  })
})

describe('relativeDate', () => {
  const today = new Date(2026, 7, 16)

  it('speaks in days close by', () => {
    expect(relativeDate('2026-08-21', 'de', today)).toBe('in 5 Tagen')
  })

  it('switches to weeks, then to months', () => {
    expect(relativeDate('2026-08-30', 'de', today)).toBe('in 2 Wochen')
    expect(relativeDate('2026-11-16', 'de', today)).toBe('in 3 Monaten')
  })

  it('says nothing about an unparsable date', () => {
    expect(relativeDate('', 'de', today)).toBe('')
  })
})

describe('dayWithWeekday', () => {
  it('reads weekday, day, month and year', () => {
    expect(dayWithWeekday('2026-06-14')).toBe('So., 14.06.2026')
  })

  it('carries the placeholder the screen asked for when there is no date', () => {
    expect(dayWithWeekday(null)).toBe('—')
    expect(dayWithWeekday(null, null)).toBeNull()
    expect(dayWithWeekday(undefined, '')).toBe('')
  })
})

describe('monthDate', () => {
  it('schreibt Tag, Monat und Jahr aus', () => {
    expect(monthDate('2026-09-08')).toBe('8. Sept. 2026')
  })

  it('bleibt leer ohne Datum', () => {
    expect(monthDate(null)).toBe('')
  })
})

describe('weekFrom', () => {
  it('runs seven days across a month end and the October clock change', () => {
    expect(weekFrom('2026-10-28')).toEqual(['2026-10-28', '2026-10-29', '2026-10-30', '2026-10-31', '2026-11-01', '2026-11-02', '2026-11-03'])
    expect(weekFrom('2026-10-24')[1]).toBe('2026-10-25')
    expect(weekFrom('2026-10-24')[2]).toBe('2026-10-26')
  })
})

describe('display formats', () => {
  it('pads day and month', () => {
    expect(shortDate('2026-07-05')).toBe('05.07.2026')
    expect(shortDate(new Date(2026, 6, 5))).toBe('05.07.2026')
  })

  it('leaves the year off unless asked', () => {
    expect(dayMonth('2026-07-05')).toBe('05.07.')
    expect(dayMonth('2026-07-05', true)).toBe('05.07.2026')
  })

  it('names the weekday and the month', () => {
    expect(longDate('2026-06-14')).toBe('Sonntag, 14. Juni 2026')
    expect(monthLabel(new Date(2026, 5, 1), true)).toBe('Juni 2026')
  })
})

describe('studioTime', () => {
  it('reads the instant on the studio clock with its zone across a clock change', () => {
    expect(studioTime('2026-10-24T07:00:00Z', 'Europe/Berlin')).toBe('24.10.2026, 09:00 MESZ')
    expect(studioTime('2026-10-25T08:00:00Z', 'Europe/Berlin')).toBe('25.10.2026, 09:00 MEZ')
    expect(studioTime('2026-10-25T08:00:00Z', 'Europe/Berlin', false)).toBe('25.10., 09:00 MEZ')
  })
})

describe('dayHeading', () => {
  it('names today and yesterday, dates everything older', () => {
    expect(dayHeading('2026-12-23', '2026-12-23')).toBe('Heute')
    expect(dayHeading('2026-12-22', '2026-12-23')).toBe('Gestern')
    expect(dayHeading('2026-12-20', '2026-12-23')).toBe('So., 20.12.2026')
    expect(dayHeading('2026-12-31', '2027-01-01')).toBe('Gestern')
  })
})
