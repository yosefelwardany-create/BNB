/**
 * A status chip.
 *
 * The colour comes from the server rather than a lookup table here, so a
 * status means the same thing and looks the same everywhere it appears.
 */
export function Chip({ label, colour = 'slate' }: { label: string; colour?: string }) {
  // `wine` is a dark red for Airbnb's label, kept apart from the bright red
  // (`rose`) that only urgent things wear.
  const known = ['emerald', 'amber', 'rose', 'sky', 'slate', 'zinc', 'indigo', 'orange', 'wine']
  const safe = known.includes(colour) ? colour : 'slate'

  return <span className={`chip chip--${safe}`}>{label}</span>
}
