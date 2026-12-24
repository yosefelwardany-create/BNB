import {
  MARK_ANTENNA,
  MARK_BODY,
  MARK_EARS,
  MARK_EYES,
  MARK_VIEWBOX,
  WORDMARK,
  WORDMARK_VIEWBOX,
} from '@/components/brandArt'

/**
 * The Habitat mark: a house that is also a robot, the guest agent that lives
 * in every property (the logo pack, docs/brand/).
 *
 * It is alive: now and then it blinks, and its antenna sends out a signal.
 * Both stand still on Calm motion and for anybody who asked for less motion
 * (future/brand.css). Its colours follow where it sits: cream and lime on the
 * dark dock and panels, ink and olive on a light page.
 */
export function BrandMark({ size = 32 }: { size?: number }) {
  return (
    <span className="brand-mark" aria-hidden="true">
      <svg width={size} height={size} viewBox={MARK_VIEWBOX}>
        <path className="brand-mark__body" fillRule="evenodd" d={MARK_BODY} />
        <path className="brand-mark__ears" d={MARK_EARS} />
        <path className="brand-mark__antenna" d={MARK_ANTENNA} />
        <path className="brand-mark__eyes" d={MARK_EYES} />
      </svg>
    </span>
  )
}

/** "habitat", as the logo draws it, in the colour of the text around it. */
export function BrandWordmark({ height = 20 }: { height?: number }) {
  return (
    <svg
      className="brand-wordmark"
      width={Math.round((height * 290) / 67)}
      height={height}
      viewBox={WORDMARK_VIEWBOX}
      aria-hidden="true"
    >
      <path fill="currentColor" d={WORDMARK} />
    </svg>
  )
}

/** The mark and the name together, read out once as "Habitat". */
export function BrandLockup({ mark = 32, word = 20 }: { mark?: number; word?: number }) {
  return (
    <span className="brand-lockup">
      <BrandMark size={mark} />
      <BrandWordmark height={word} />
      <span className="sr-only">Habitat</span>
    </span>
  )
}
