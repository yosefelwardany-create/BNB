import { colorFor, swatchName, useUnitColors } from '@/api/unitColors'

/**
 * The small dot that marks a row with its room's colour (or its property's),
 * so "the dark green room" is found at a glance. Nothing when neither has one.
 */
export function UnitColorDot({
  propertyId,
  listingId,
  size = 10,
  className,
}: {
  propertyId?: string | null
  listingId?: string | null
  size?: number
  className?: string
}) {
  const colors = useUnitColors()
  const color = colorFor(colors, propertyId, listingId)

  if (color === null) return null

  const name = swatchName(color)

  return (
    <span
      className={['unit-color-dot', className].filter(Boolean).join(' ')}
      style={{ background: color, width: size, height: size }}
      role="img"
      aria-label={name ? `${name} colour` : 'Colour'}
      title={name ?? color}
      data-color={color}
    />
  )
}
