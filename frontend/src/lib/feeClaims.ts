/** Money typed in a fee or claim, turned into the minor units the API keeps. */

/** How many decimals a currency's amounts have: 2 for most, 0 for yen. */
export function minorDigits(currency: string): number {
  try {
    return new Intl.NumberFormat('en', { style: 'currency', currency }).resolvedOptions().maximumFractionDigits ?? 2
  } catch {
    return 2
  }
}

/** "40.50" in CAD → 4050. Null when it is not a positive amount. */
export function toMinorUnits(value: string, currency: string): number | null {
  const parsed = Number(value.trim().replace(',', '.'))
  if (value.trim() === '' || !Number.isFinite(parsed) || parsed <= 0) return null
  return Math.round(parsed * 10 ** minorDigits(currency))
}
