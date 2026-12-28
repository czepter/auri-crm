import { describe, expect, it } from 'vitest'
import {
  basisPointsToPercent,
  centsToEuros,
  eurosToCents,
  formatDiscount,
  formatPercent,
  isInvalidEuro,
  parseDiscount,
  percentToBasisPoints,
  validCents,
} from './money'

describe('eurosToCents', () => {
  it('returns null for empty input', () => {
    expect(eurosToCents('')).toBeNull()
    expect(eurosToCents('   ')).toBeNull()
  })

  it.each([
    ['0', 0],
    ['1500', 150_000],
    ['1500,5', 150_050],
    ['1500.50', 150_050],
    ['1.50', 150],
    ['0,50', 50],
    ['19.99', 1999],
    ['1.500', 150_000],
    ['1.500,00', 150_000],
    ['1.500,50', 150_050],
    ['1.500,5', 150_050],
    ['1.234.567,89', 123_456_789],
    ['  1.500,00  ', 150_000],
  ])('parses valid positive amount %s to %i cents', (input, expected) => {
    expect(eurosToCents(input)).toBe(expected)
    expect(isInvalidEuro(input)).toBe(false)
    expect(validCents(input)).toBe(expected)
  })

  it.each([
    ['-1500', -150_000],
    ['-1.500', -150_000],
    ['-1.500,50', -150_050],
    ['-50,5', -5_050],
    ['-0', 0],
    ['-0,00', 0],
  ])('parses negative deduction %s to %i cents', (input, expected) => {
    expect(eurosToCents(input)).toBe(expected)
    expect(Object.is(eurosToCents(input), -0)).toBe(false)
  })

  it.each([
    '1.50.0',
    'abc',
    '1,500',
    '1.500.00',
    '1,234,56',
    '12,345',
    '1.2345',
    '0.500',
    '1500.000',
    '12abc',
    ',50',
    '1500,',
    '-',
    '--5',
    '1.500.50',
    '1,500.00',
    '1 500',
    '999999999999',
  ])('rejects invalid or ambiguous input %s as NaN', (input) => {
    expect(Number.isNaN(eurosToCents(input))).toBe(true)
    expect(isInvalidEuro(input)).toBe(true)
    expect(validCents(input)).toBe(0)
  })

  it('round-trips through centsToEuros', () => {
    expect(eurosToCents(centsToEuros(150_050))).toBe(150_050)
    expect(eurosToCents(centsToEuros(-25_000))).toBe(-25_000)
  })
})

describe('percentToBasisPoints', () => {
  it('parses valid percentages with dot or comma', () => {
    expect(percentToBasisPoints('')).toBeNull()
    expect(percentToBasisPoints('19')).toBe(1900)
    expect(percentToBasisPoints('19,00')).toBe(1900)
    expect(percentToBasisPoints('12,5')).toBe(1250)
    expect(percentToBasisPoints('12.50')).toBe(1250)
    expect(percentToBasisPoints('0')).toBe(0)
  })

  it.each(['12abc', '12,345', '-5', '%', '.5', '1.500', '19,'])('rejects invalid percentage %s as NaN', (input) => {
    expect(Number.isNaN(percentToBasisPoints(input))).toBe(true)
  })
})

describe('parseDiscount', () => {
  it('reads a trailing percent sign as a percentage in basis points', () => {
    expect(parseDiscount('10%')).toEqual({ type: 'percentage', value: 1000 })
    expect(parseDiscount('10 %')).toEqual({ type: 'percentage', value: 1000 })
    expect(parseDiscount('10,5%')).toEqual({ type: 'percentage', value: 1050 })
  })

  it('reads everything else as an amount in cents', () => {
    expect(parseDiscount('50')).toEqual({ type: 'amount', value: 5000 })
    expect(parseDiscount('50,00')).toEqual({ type: 'amount', value: 5000 })
    expect(parseDiscount('1.500')).toEqual({ type: 'amount', value: 150_000 })
    expect(parseDiscount('1.500,50')).toEqual({ type: 'amount', value: 150_050 })
  })

  it('reads an empty cell as no discount', () => {
    expect(parseDiscount('')).toEqual({ type: '', value: null })
    expect(parseDiscount('   ')).toEqual({ type: '', value: null })
  })

  it.each(['abc', '%', '1,500', '-50', '-10%', '12abc%'])('marks invalid discount %s as NaN instead of dropping it', (input) => {
    expect(Number.isNaN(parseDiscount(input).value)).toBe(true)
  })
})

describe('formatDiscount', () => {
  it('round-trips through parseDiscount', () => {
    expect(parseDiscount(formatDiscount('percentage', 1000))).toEqual({ type: 'percentage', value: 1000 })
    expect(parseDiscount(formatDiscount('amount', 5000))).toEqual({ type: 'amount', value: 5000 })
  })

  it('renders no discount as an empty cell', () => {
    expect(formatDiscount(null, null)).toBe('')
    expect(formatDiscount('percentage', null)).toBe('')
  })
})

describe('formatPercent', () => {
  it('drops trailing zeros and uses a decimal comma', () => {
    expect(formatPercent(1900)).toBe('19')
    expect(formatPercent(1250)).toBe('12,5')
  })
})

describe('basisPointsToPercent', () => {
  it('writes the German decimal comma and reads it back', () => {
    expect(basisPointsToPercent(1900)).toBe('19,00')
    expect(percentToBasisPoints(basisPointsToPercent(3050))).toBe(3050)
  })
})
