import { expect, it } from 'vitest'
import { isGreen } from '@/lib/isGreen'

/** Home shows no green: an agent given a green face or a green property gets another colour there. */
it.each([
  ['#22c55e', true],
  ['#84cc16', true],
  ['#c9d64b', true],
  ['#14b8a6', true],
  ['#f4b928', false],
  ['#4c7dff', false],
  ['#06b6d4', false],
  ['#64748b', false],
  ['#808080', false],
])('%s is green: %s', (colour, green) => {
  expect(isGreen(colour)).toBe(green)
})
